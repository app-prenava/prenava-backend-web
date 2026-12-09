<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\ShopOrder;
use App\Models\ShopOrderPayment;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\PaymentGatewaySetting;
use App\Services\DuitkuService;
use App\Services\Payments\PaymentGatewayManager;
use App\Support\AuthToken;
use Exception;

class DuitkuPaymentController extends Controller
{
    protected DuitkuService $duitkuService;
    protected PaymentGatewayManager $paymentGatewayManager;

    public function __construct(
        DuitkuService $duitkuService,
        PaymentGatewayManager $paymentGatewayManager
    ) {
        $this->duitkuService = $duitkuService;
        $this->paymentGatewayManager = $paymentGatewayManager;
    }

    /**
     * GET /api/v1/payment/active-gateway
     * Mengembalikan informasi non-rahasia payment gateway yang sedang aktif untuk aplikasi mobile.
     */
    public function getActiveGateway(Request $request): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $active = $this->paymentGatewayManager->getActiveSetting();
        $provider = $active?->provider ?? PaymentGatewaySetting::PROVIDER_DUITKU;
        $environment = $active?->environment ?? config('services.duitku.env', 'sandbox');
        $platformFee = $this->paymentGatewayManager->getActivePlatformFee();
        $enabledChannels = $active?->enabled_channels ?? [];

        return response()->json([
            'status' => 'success',
            'data'   => [
                'provider'         => strtoupper($provider),
                'display_name'     => $active?->display_name ?? (strtolower($provider) === 'midtrans' ? 'Midtrans' : 'Duitku'),
                'environment'      => $environment,
                'platform_fee'     => $platformFee,
                'enabled_channels' => is_array($enabledChannels) ? $enabledChannels : [],
            ],
        ]);
    }

    /**
     * POST /api/v1/payment/duitku/callback
     * Webhook publik yang dipanggil oleh server Duitku saat status pembayaran berubah.
     */
    public function handleCallback(Request $request)
    {
        Log::info('Duitku callback incoming:', $request->all());

        $payload = $request->all();

        // 1. Verifikasi tanda tangan (signature) MD5 Duitku
        $isValid = $this->duitkuService->validateCallback($payload);
        if (!$isValid) {
            Log::warning('Duitku callback rejected: Invalid signature or resultCode', $payload);
            return response()->json([
                'status'  => 'error',
                'message' => 'Bad Signature or Unsuccessful Result Code',
            ], 400);
        }

        $merchantOrderId = (string) $request->input('merchantOrderId');
        $reference       = (string) $request->input('reference', '');
        $resultCode      = (string) $request->input('resultCode', '');

        // 2. Temukan data payment di database
        $payment = ShopOrderPayment::where('merchant_order_id', $merchantOrderId)->first();
        if (!$payment) {
            Log::error('Duitku callback: Payment record not found for ' . $merchantOrderId);
            return response()->json([
                'status'  => 'error',
                'message' => 'Payment order not found',
            ], 404);
        }

        // Jika transaksi sudah berstatus SUCCESS, kembalikan respon OK langsung (idempoten)
        if ($payment->status === ShopOrderPayment::STATUS_SUCCESS) {
            return response()->json(['status' => 'OK', 'message' => 'Already processed'], 200);
        }

        // 3. Proses perubahan status jika pembayaran sukses (resultCode == '00')
        if ($resultCode === '00') {
            try {
                DB::beginTransaction();

                // Update payment record
                $payment->status            = ShopOrderPayment::STATUS_SUCCESS;
                $payment->paid_at           = now();
                $payment->payment_reference = $reference ?: $payment->payment_reference;
                $payment->raw_response      = array_merge((array)$payment->raw_response, $payload);
                $payment->save();

                // Update order record
                $order = ShopOrder::where('id', $payment->order_id)->lockForUpdate()->first();
                if ($order && $order->status === ShopOrder::STATUS_PENDING_PAYMENT) {
                    $order->status = $order->isNationalCourier()
                        ? ShopOrder::STATUS_PAID
                        : ShopOrder::STATUS_READY_FOR_PICKUP;
                    $order->save();

                    // Tahan dana produk ke saldo pending (escrow) penjual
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

                    Log::info('Duitku payment SUCCESS: Escrow held for seller', [
                        'order_number'  => $order->order_number,
                        'seller_id'     => $order->seller_id,
                        'escrow_amount' => $escrowAmount,
                    ]);
                }

                DB::commit();

                return response()->json(['status' => 'OK', 'message' => 'Callback processed successfully'], 200);

            } catch (Exception $e) {
                DB::rollBack();
                Log::error('Duitku callback DB error: ' . $e->getMessage());
                return response()->json(['status' => 'error', 'message' => 'Database transaction failed'], 500);
            }
        }

        return response()->json(['status' => 'ignored'], 200);
    }

    /**
     * GET /api/v1/payment/duitku/return
     * Landing page setelah user menyelesaikan pembayaran di payment link / simulator Duitku
     */
    public function handleReturn(Request $request)
    {
        $merchantOrderId = $request->query('merchantOrderId');
        $resultCode      = $request->query('resultCode');

        return response()->view('payment.duitku_return', [
            'merchantOrderId' => $merchantOrderId,
            'resultCode'      => $resultCode,
            'isSuccess'       => ($resultCode === '00'),
        ], 200);
    }

    /**
     * GET /api/v1/payment/duitku/check-status/{orderNumber}
     * Cek status manual dari aplikasi mobile jika webhook callback mengalami keterlambatan
     */
    public function checkStatus(Request $request, string $orderNumber): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $order = ShopOrder::with('payment')
            ->where('order_number', $orderNumber)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        // Jika status lokal masih PENDING_PAYMENT, lakukan query status langsung ke gateway yang sesuai (Midtrans / Duitku)
        if ($order->status === ShopOrder::STATUS_PENDING_PAYMENT) {
            $provider = strtolower((string) ($order->payment->payment_gateway ?? PaymentGatewaySetting::PROVIDER_DUITKU));
            $driver = $this->paymentGatewayManager->driver($provider);
            $gatewayCheck = $driver->checkTransactionStatus($orderNumber);

            $isGatewayPaid = ! empty($gatewayCheck['success'])
                && (
                    ($gatewayCheck['status'] ?? null) === ShopOrderPayment::STATUS_SUCCESS
                    || ! empty($gatewayCheck['is_paid'])
                );

            if ($isGatewayPaid) {
                try {
                    DB::beginTransaction();

                    if ($order->payment) {
                        $order->payment->update([
                            'status'       => ShopOrderPayment::STATUS_SUCCESS,
                            'paid_at'      => now(),
                            'raw_response' => array_merge((array) $order->payment->raw_response, (array) ($gatewayCheck['raw_response'] ?? [])),
                        ]);
                    }

                    $order->status = $order->isNationalCourier()
                        ? ShopOrder::STATUS_PAID
                        : ShopOrder::STATUS_READY_FOR_PICKUP;
                    $order->save();

                    // Tahan dana ke saldo escrow penjual
                    $sellerWallet = Wallet::firstOrCreate(
                        ['user_id' => $order->seller_id],
                        [
                            'wallet_ad'         => 0,
                            'wallet_dinkes'     => 0,
                            'balance_available' => 0,
                            'balance_pending'   => 0,
                        ]
                    );

                    $sellerWallet->holdEscrow((float) $order->total_products_amount);

                    DB::commit();

                } catch (Exception $e) {
                    DB::rollBack();
                    Log::error('Manual status check error: ' . $e->getMessage());
                }
            }
        }

        $order->refresh();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'order_number'    => $order->order_number,
                'order_status'    => $order->status,
                'shipping_method' => $order->shipping_method,
                'payment_gateway' => $order->payment->payment_gateway ?? 'DUITKU',
                'payment_status'  => $order->payment->status ?? 'UNKNOWN',
                'is_paid'         => in_array($order->status, [
                    ShopOrder::STATUS_PAID,
                    ShopOrder::STATUS_READY_FOR_PICKUP,
                    ShopOrder::STATUS_SHIPPED,
                    ShopOrder::STATUS_DELIVERED,
                    ShopOrder::STATUS_COMPLETED,
                ], true),
                'handshake_pin'   => (! $order->isNationalCourier() && (int) $order->buyer_id === (int) $uid) ? $order->handshake_pin : null,
            ],
        ]);
    }

    /**
     * POST /api/v1/payment/duitku/simulate-sandbox-pay/{orderNumber}
     * Endpoint bantuan khusus pengembangan & sandbox untuk memicu simulasi pembayaran sukses secara lokal
     */
    public function simulateSandboxPay(Request $request, string $orderNumber): JsonResponse
    {
        $uid = null;
        try {
            [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);
        } catch (Exception $e) {
            // Izinkan pemanggilan langsung di environment sandbox / lokal untuk memudahkan pengujian
            if (config('services.duitku.env') !== 'sandbox' && !app()->environment('local', 'testing')) {
                return response()->json(['status' => 'error', 'message' => 'Autentikasi diperlukan.'], 401);
            }
        }

        $order = ShopOrder::with('payment')
            ->where('order_number', $orderNumber)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        if ($order->status !== ShopOrder::STATUS_PENDING_PAYMENT) {
            return response()->json([
                'status'  => 'success',
                'message' => 'Pesanan ini sudah diproses pembayarannya sebelumnya.',
                'data'    => [
                    'order_number'  => $order->order_number,
                    'status'        => $order->status,
                    'handshake_pin' => (! $order->isNationalCourier() && (int) $order->buyer_id === (int) $uid) ? $order->handshake_pin : null,
                ],
            ]);
        }

        try {
            DB::beginTransaction();

            if ($order->payment) {
                $order->payment->update([
                    'status'            => ShopOrderPayment::STATUS_SUCCESS,
                    'paid_at'           => now(),
                    'payment_reference' => 'SANDBOX-SIM-' . strtoupper(bin2hex(random_bytes(4))),
                ]);
            }

            $nextStatus = $order->isNationalCourier()
                ? ShopOrder::STATUS_PAID
                : ShopOrder::STATUS_READY_FOR_PICKUP;
            $order->update(['status' => $nextStatus]);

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

            Log::info('Simulate sandbox payment SUCCESS: Escrow held for seller', [
                'order_number'  => $order->order_number,
                'seller_id'     => $order->seller_id,
                'escrow_amount' => $escrowAmount,
            ]);

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Simulasi pembayaran sandbox berhasil. Dana telah ditahan di Rekber Prenava.',
                'data'    => [
                    'order_number'  => $order->order_number,
                    'status'        => $nextStatus,
                    'handshake_pin' => (! $order->isNationalCourier() && (int) $order->buyer_id === (int) $uid) ? $order->handshake_pin : null,
                ],
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            Log::error('simulateSandboxPay error: ' . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Gagal memproses simulasi: ' . $e->getMessage()], 500);
        }
    }
}
