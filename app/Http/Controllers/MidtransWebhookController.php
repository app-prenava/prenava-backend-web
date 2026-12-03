<?php

namespace App\Http\Controllers;

use App\Models\PaymentGatewaySetting;
use App\Models\ShopOrder;
use App\Models\ShopOrderPayment;
use App\Models\Wallet;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MidtransWebhookController extends Controller
{
    protected PaymentGatewayManager $gatewayManager;

    public function __construct(PaymentGatewayManager $gatewayManager)
    {
        $this->gatewayManager = $gatewayManager;
    }

    /**
     * POST /api/v1/webhooks/midtrans
     * Webhook publik notifikasi transaksi Midtrans dengan verifikasi SHA-512 & idempotensi
     */
    public function handleNotification(Request $request): JsonResponse
    {
        $payload = $request->all();
        Log::info('Midtrans webhook incoming', [
            'order_id'           => $payload['order_id'] ?? null,
            'transaction_status' => $payload['transaction_status'] ?? null,
            'status_code'        => $payload['status_code'] ?? null,
        ]);

        $driver = $this->gatewayManager->driver(PaymentGatewaySetting::PROVIDER_MIDTRANS);

        if (! $driver->verifyWebhookSignature($payload)) {
            Log::warning('Midtrans webhook rejected: invalid SHA-512 signature', [
                'order_id' => $payload['order_id'] ?? null,
            ]);
            return response()->json([
                'status'  => 'error',
                'message' => 'Invalid signature key.',
            ], 403);
        }

        $orderNumber = (string) ($payload['order_id'] ?? '');
        $payment = ShopOrderPayment::where('merchant_order_id', $orderNumber)->first();

        if (! $payment) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Payment record not found.',
            ], 404);
        }

        $mappedStatus = $driver->parseWebhookStatus($payload);

        // Idempotency check
        if ($payment->status === ShopOrderPayment::STATUS_SUCCESS) {
            return response()->json(['status' => 'ok', 'message' => 'Already settled'], 200);
        }

        try {
            DB::beginTransaction();

            $lockedPayment = ShopOrderPayment::where('id', $payment->id)->lockForUpdate()->first();
            if (! $lockedPayment || $lockedPayment->status === ShopOrderPayment::STATUS_SUCCESS) {
                DB::commit();
                return response()->json(['status' => 'ok', 'message' => 'Already settled'], 200);
            }

            $order = ShopOrder::with('items.product')
                ->where('id', $lockedPayment->order_id)
                ->lockForUpdate()
                ->first();

            $lockedPayment->raw_response = array_merge((array) $lockedPayment->raw_response, [
                'webhook_notification' => $payload,
            ]);

            if (! empty($payload['payment_type'])) {
                $lockedPayment->payment_method = strtoupper((string) $payload['payment_type']);
            }
            if (! empty($payload['transaction_id'])) {
                $lockedPayment->payment_reference = (string) $payload['transaction_id'];
            }

            if ($mappedStatus === ShopOrderPayment::STATUS_SUCCESS) {
                $lockedPayment->status = ShopOrderPayment::STATUS_SUCCESS;
                $lockedPayment->paid_at = now();
                $lockedPayment->save();

                if ($order && $order->status === ShopOrder::STATUS_PENDING_PAYMENT) {
                    $order->status = $order->isNationalCourier()
                        ? ShopOrder::STATUS_PAID
                        : ShopOrder::STATUS_READY_FOR_PICKUP;
                    $order->save();

                    $sellerWallet = Wallet::firstOrCreate(
                        ['user_id' => $order->seller_id],
                        [
                            'wallet_ad'         => 0,
                            'wallet_dinkes'     => 0,
                            'balance_available' => 0,
                            'balance_pending'   => 0,
                        ]
                    );

                    $escrowAmount = (float) $order->total_products_amount;
                    $sellerWallet->holdEscrow($escrowAmount);
                }
            } elseif (in_array($mappedStatus, [ShopOrderPayment::STATUS_EXPIRED, ShopOrderPayment::STATUS_FAILED], true)) {
                $lockedPayment->status = $mappedStatus;
                $lockedPayment->save();

                if ($order && $order->status === ShopOrder::STATUS_PENDING_PAYMENT) {
                    $order->status = $mappedStatus === ShopOrderPayment::STATUS_EXPIRED
                        ? ShopOrder::STATUS_EXPIRED
                        : ShopOrder::STATUS_CANCELLED;
                    $order->save();

                    // Kembalikan stok produk secara atomik
                    foreach ($order->items as $item) {
                        if ($item->product) {
                            $item->product->increment('stock', $item->quantity);
                            if ($item->product->status === 'SOLD_OUT') {
                                $item->product->update(['status' => 'ACTIVE']);
                            }
                        }
                    }
                }
            } else {
                $lockedPayment->save();
            }

            DB::commit();

            return response()->json([
                'status'  => 'ok',
                'message' => 'Midtrans notification processed.',
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Midtrans webhook DB error: ' . $e->getMessage());
            return response()->json([
                'status'  => 'error',
                'message' => 'Failed processing webhook.',
            ], 500);
        }
    }
}
