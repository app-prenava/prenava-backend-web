<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\PaymentGatewaySetting;
use App\Models\ShopOrder;
use App\Models\ShopOrderPayment;
use App\Models\Wallet;
use App\Services\Payments\PaymentGatewayManager;
use App\Support\AuthToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AdminPaymentGatewayController extends Controller
{
    protected PaymentGatewayManager $gatewayManager;

    public function __construct(PaymentGatewayManager $gatewayManager)
    {
        $this->gatewayManager = $gatewayManager;
    }

    private function ensureSeededDefaults(): void
    {
        $hasAnyActive = PaymentGatewaySetting::where('is_active', true)->exists();

        PaymentGatewaySetting::firstOrCreate(
            ['provider' => PaymentGatewaySetting::PROVIDER_MIDTRANS],
            [
                'is_active'        => false,
                'environment'      => (string) config('services.midtrans.env', 'sandbox'),
                'merchant_id'      => (string) config('services.midtrans.merchant_id', ''),
                'client_key'       => (string) config('services.midtrans.client_key', ''),
                'enabled_channels' => ['qris', 'gopay', 'bca_va', 'bni_va', 'bri_va', 'echannel', 'permata_va'],
                'platform_fee'     => 1500.00,
            ]
        );

        PaymentGatewaySetting::firstOrCreate(
            ['provider' => PaymentGatewaySetting::PROVIDER_DUITKU],
            [
                'is_active'        => ! $hasAnyActive,
                'environment'      => (string) config('services.duitku.env', 'sandbox'),
                'merchant_id'      => (string) config('services.duitku.merchant_code', ''),
                'enabled_channels' => ['SP', 'NQ'],
                'platform_fee'     => 1500.00,
            ]
        );
    }

    /**
     * GET /api/admin/payment-gateways
     */
    public function index(Request $request): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['admin']);
        $this->ensureSeededDefaults();

        $settings = PaymentGatewaySetting::orderBy('provider')->get()
            ->map(fn (PaymentGatewaySetting $s) => $s->toSafeAdminArray())
            ->values();

        return response()->json([
            'status'       => 'success',
            'data'         => $settings,
            'webhook_urls' => [
                'midtrans' => url('/api/v1/webhooks/midtrans'),
                'duitku'   => url('/api/v1/payment/duitku/callback'),
            ],
        ]);
    }

    /**
     * PUT /api/admin/payment-gateways/{provider}
     */
    public function update(Request $request, string $provider): JsonResponse
    {
        [$adminId] = AuthToken::assertRoleFresh($request, ['admin']);
        $provider = strtolower(trim($provider));

        if (! in_array($provider, [PaymentGatewaySetting::PROVIDER_MIDTRANS, PaymentGatewaySetting::PROVIDER_DUITKU], true)) {
            return response()->json(['status' => 'error', 'message' => 'Provider tidak dikenal.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'environment'      => 'required|string|in:sandbox,production',
            'merchant_id'      => 'nullable|string|max:100',
            'client_key'       => 'nullable|string|max:255',
            'server_key'       => 'nullable|string|max:500',
            'enabled_channels' => 'nullable|array',
            'platform_fee'     => 'nullable|numeric|min:0|max:100000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $this->ensureSeededDefaults();
        $setting = PaymentGatewaySetting::where('provider', $provider)->firstOrFail();

        $setting->environment = $request->input('environment');
        if ($request->has('merchant_id')) {
            $setting->merchant_id = $request->input('merchant_id');
        }
        if ($request->has('client_key')) {
            $setting->client_key = $request->input('client_key');
        }
        if ($request->filled('server_key')) {
            $setting->setPlainServerKey((string) $request->input('server_key'));
        }
        if ($request->has('enabled_channels')) {
            $setting->enabled_channels = $request->input('enabled_channels', []);
        }
        if ($request->filled('platform_fee')) {
            $setting->platform_fee = (float) $request->input('platform_fee');
        }
        $setting->updated_by = $adminId;
        $setting->save();

        // Audit log tanpa mencatat key rahasia
        try {
            ActivityLog::create([
                'user_id'     => $adminId,
                'action'      => 'update_payment_gateway',
                'description' => "Admin memperbarui konfigurasi payment gateway {$provider} ({$setting->environment}), platform_fee={$setting->platform_fee}.",
            ]);
        } catch (\Throwable $e) {
            // Non-blocking audit log
        }

        return response()->json([
            'status'  => 'success',
            'message' => "Pengaturan payment gateway {$provider} berhasil disimpan.",
            'data'    => $setting->toSafeAdminArray(),
        ]);
    }

    /**
     * POST /api/admin/payment-gateways/{provider}/activate
     */
    public function activate(Request $request, string $provider): JsonResponse
    {
        [$adminId] = AuthToken::assertRoleFresh($request, ['admin']);
        $provider = strtolower(trim($provider));

        if (! in_array($provider, [PaymentGatewaySetting::PROVIDER_MIDTRANS, PaymentGatewaySetting::PROVIDER_DUITKU], true)) {
            return response()->json(['status' => 'error', 'message' => 'Provider tidak dikenal.'], 404);
        }

        $this->ensureSeededDefaults();

        DB::transaction(function () use ($provider, $adminId) {
            PaymentGatewaySetting::query()->update(['is_active' => false]);
            PaymentGatewaySetting::where('provider', $provider)->update([
                'is_active'  => true,
                'updated_by' => $adminId,
            ]);
        });

        try {
            ActivityLog::create([
                'user_id'     => $adminId,
                'action'      => 'activate_payment_gateway',
                'description' => "Admin mengaktifkan payment gateway default: {$provider}.",
            ]);
        } catch (\Throwable $e) {
            // Non-blocking
        }

        $active = PaymentGatewaySetting::where('provider', $provider)->firstOrFail();

        return response()->json([
            'status'  => 'success',
            'message' => strtoupper($provider) . ' sekarang aktif sebagai payment gateway utama.',
            'data'    => $active->toSafeAdminArray(),
        ]);
    }

    /**
     * POST /api/admin/payment-gateways/{provider}/test
     */
    public function testConnection(Request $request, string $provider): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['admin']);
        $provider = strtolower(trim($provider));

        if (! in_array($provider, [PaymentGatewaySetting::PROVIDER_MIDTRANS, PaymentGatewaySetting::PROVIDER_DUITKU], true)) {
            return response()->json(['status' => 'error', 'message' => 'Provider tidak dikenal.'], 404);
        }

        $driver = $this->gatewayManager->driver($provider);
        $result = $driver->testConnection();

        return response()->json([
            'status'  => ! empty($result['success']) ? 'success' : 'error',
            'message' => $result['message'] ?? 'Hasil uji koneksi.',
            'data'    => $result,
        ], ! empty($result['success']) ? 200 : 400);
    }

    /**
     * GET /api/admin/payments
     * Monitoring transaksi pembayaran lintas gateway
     */
    public function listPayments(Request $request): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['admin']);

        $query = ShopOrderPayment::with(['order.buyer:user_id,name', 'order.seller:user_id,name'])
            ->orderByDesc('id');

        if ($request->filled('payment_gateway')) {
            $query->where('payment_gateway', strtoupper(trim((string) $request->query('payment_gateway'))));
        }
        if ($request->filled('status')) {
            $query->where('status', strtoupper(trim((string) $request->query('status'))));
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->query('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->query('date_to'));
        }

        $payments = $query->paginate(20);

        return response()->json([
            'status' => 'success',
            'data'   => $payments,
        ]);
    }

    /**
     * POST /api/admin/payments/{paymentId}/sync
     * Sinkronisasi status pembayaran manual ke server Midtrans/Duitku
     */
    public function syncPaymentStatus(Request $request, int $paymentId): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['admin']);

        $payment = ShopOrderPayment::with('order.items.product')->find($paymentId);
        if (! $payment) {
            return response()->json(['status' => 'error', 'message' => 'Data pembayaran tidak ditemukan.'], 404);
        }

        $provider = strtolower((string) ($payment->payment_gateway ?: 'duitku'));
        $driver = $this->gatewayManager->driver($provider);
        $res = $driver->checkTransactionStatus($payment->merchant_order_id);

        if (empty($res['success'])) {
            return response()->json([
                'status'  => 'error',
                'message' => $res['message'] ?? 'Gagal mengecek status ke server payment gateway.',
            ], 400);
        }

        $newStatus = (string) ($res['status'] ?? ShopOrderPayment::STATUS_PENDING);

        DB::transaction(function () use ($payment, $newStatus, $res) {
            $lockedPayment = ShopOrderPayment::where('id', $payment->id)->lockForUpdate()->first();
            if (! $lockedPayment || $lockedPayment->status === ShopOrderPayment::STATUS_SUCCESS) {
                return;
            }

            $lockedPayment->raw_response = array_merge((array) $lockedPayment->raw_response, [
                'manual_sync' => $res['raw_response'] ?? [],
            ]);

            $order = ShopOrder::with('items.product')
                ->where('id', $lockedPayment->order_id)
                ->lockForUpdate()
                ->first();

            if ($newStatus === ShopOrderPayment::STATUS_SUCCESS) {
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
                    $sellerWallet->holdEscrow((float) $order->total_products_amount);
                }
            } elseif (in_array($newStatus, [ShopOrderPayment::STATUS_EXPIRED, ShopOrderPayment::STATUS_FAILED], true)) {
                $lockedPayment->status = $newStatus;
                $lockedPayment->save();

                if ($order && $order->status === ShopOrder::STATUS_PENDING_PAYMENT) {
                    $order->status = $newStatus === ShopOrderPayment::STATUS_EXPIRED
                        ? ShopOrder::STATUS_EXPIRED
                        : ShopOrder::STATUS_CANCELLED;
                    $order->save();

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
        });

        $payment->refresh();

        return response()->json([
            'status'  => 'success',
            'message' => 'Status pembayaran berhasil disinkronkan: ' . $payment->status,
            'data'    => $payment,
        ]);
    }
}
