<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGatewayInterface;
use App\Models\PaymentGatewaySetting;
use App\Models\ShopOrderPayment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MidtransGatewayService implements PaymentGatewayInterface
{
    protected string $environment;
    protected string $merchantId;
    protected string $clientKey;
    protected string $serverKey;
    protected array $enabledChannels;

    public function __construct(?PaymentGatewaySetting $setting = null)
    {
        $this->environment = $setting?->environment ?: (string) config('services.midtrans.env', 'sandbox');
        $this->merchantId = $setting?->merchant_id ?: (string) config('services.midtrans.merchant_id', '');
        $this->clientKey = $setting?->client_key ?: (string) config('services.midtrans.client_key', '');
        $this->serverKey = $setting?->getDecryptedServerKey() ?: (string) config('services.midtrans.server_key', '');
        $this->enabledChannels = ! empty($setting?->enabled_channels)
            ? $setting->enabled_channels
            : ['qris', 'gopay', 'bca_va', 'bni_va', 'bri_va', 'echannel', 'permata_va'];
    }

    public function getProviderName(): string
    {
        return PaymentGatewaySetting::PROVIDER_MIDTRANS;
    }

    public function getSnapBaseUrl(): string
    {
        return $this->environment === PaymentGatewaySetting::ENV_PRODUCTION
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }

    public function getCoreApiBaseUrl(): string
    {
        return $this->environment === PaymentGatewaySetting::ENV_PRODUCTION
            ? 'https://api.midtrans.com/v2'
            : 'https://api.sandbox.midtrans.com/v2';
    }

    public function createTransaction(array $params): array
    {
        $orderNumber = (string) $params['order_number'];
        $grossAmount = (int) round((float) $params['amount']);
        $customerName = (string) ($params['customer_name'] ?? 'Bunda Prenava');
        $customerEmail = (string) ($params['customer_email'] ?? 'support@prenava.id');
        $customerPhone = (string) ($params['customer_phone'] ?? '081234567890');
        $itemDetails = $params['item_details'] ?? [
            [
                'id'       => $orderNumber,
                'price'    => $grossAmount,
                'quantity' => 1,
                'name'     => substr((string) ($params['product_details'] ?? 'Pesanan Prenava'), 0, 50),
            ],
        ];

        if (empty($this->serverKey)) {
            return [
                'success' => false,
                'message' => 'Server Key Midtrans belum dikonfigurasi. Mohon atur pada Portal Admin > Pengaturan Payment Gateway.',
            ];
        }

        $payload = [
            'transaction_details' => [
                'order_id'     => $orderNumber,
                'gross_amount' => $grossAmount,
            ],
            'item_details'     => $itemDetails,
            'customer_details' => [
                'first_name' => $customerName,
                'email'      => $customerEmail,
                'phone'      => $customerPhone,
            ],
            'enabled_payments' => $this->enabledChannels,
            'expiry'           => [
                'unit'     => 'minutes',
                'duration' => 15,
            ],
        ];

        try {
            $response = Http::withBasicAuth($this->serverKey, '')
                ->withHeaders([
                    'Accept'       => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->timeout(15)
                ->post($this->getSnapBaseUrl(), $payload);

            if ($response->successful()) {
                $data = $response->json();
                $snapToken = $data['token'] ?? null;
                $redirectUrl = $data['redirect_url'] ?? null;

                return [
                    'success'           => true,
                    'payment_gateway'   => 'MIDTRANS',
                    'payment_method'    => 'SNAP',
                    'payment_reference' => $snapToken,
                    'snap_token'        => $snapToken,
                    'qr_string'         => null,
                    'payment_url'       => $redirectUrl,
                    'va_number'         => null,
                    'raw_response'      => $data,
                    'message'           => 'Tagihan Midtrans Snap berhasil dibuat.',
                ];
            }

            Log::error('Midtrans Snap createTransaction failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            $errMessages = $response->json('error_messages');
            $errText = is_array($errMessages) ? implode('; ', $errMessages) : ($response->json('status_message') ?? 'Gagal membuat transaksi Midtrans.');

            return [
                'success' => false,
                'message' => $errText,
            ];
        } catch (\Throwable $e) {
            Log::error('Midtrans createTransaction exception: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Koneksi ke Midtrans gagal: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Validasi signature SHA-512 resmi Midtrans:
     * SHA512(order_id + status_code + gross_amount + ServerKey)
     */
    public function verifyWebhookSignature(array $payload): bool
    {
        if (empty($this->serverKey)) {
            return false;
        }

        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signatureKey = (string) ($payload['signature_key'] ?? '');

        if ($orderId === '' || $statusCode === '' || $grossAmount === '' || $signatureKey === '') {
            return false;
        }

        $expected = hash('sha512', $orderId . $statusCode . $grossAmount . $this->serverKey);

        return hash_equals($expected, $signatureKey);
    }

    public function parseWebhookStatus(array $payload): string
    {
        $txStatus = strtolower((string) ($payload['transaction_status'] ?? ''));
        $fraudStatus = strtolower((string) ($payload['fraud_status'] ?? 'accept'));

        if ($txStatus === 'settlement') {
            return ShopOrderPayment::STATUS_SUCCESS;
        }

        if ($txStatus === 'capture') {
            return $fraudStatus === 'accept'
                ? ShopOrderPayment::STATUS_SUCCESS
                : ShopOrderPayment::STATUS_PENDING;
        }

        if ($txStatus === 'expire') {
            return ShopOrderPayment::STATUS_EXPIRED;
        }

        if (in_array($txStatus, ['cancel', 'deny', 'failure'], true)) {
            return ShopOrderPayment::STATUS_FAILED;
        }

        return ShopOrderPayment::STATUS_PENDING;
    }

    public function checkTransactionStatus(string $orderNumber): array
    {
        if (empty($this->serverKey)) {
            return [
                'success' => false,
                'message' => 'Server Key Midtrans belum diatur.',
            ];
        }

        try {
            $response = Http::withBasicAuth($this->serverKey, '')
                ->withHeaders(['Accept' => 'application/json'])
                ->timeout(12)
                ->get("{$this->getCoreApiBaseUrl()}/{$orderNumber}/status");

            $data = $response->json() ?? [];
            $mapped = $this->parseWebhookStatus($data);

            return [
                'success'      => $response->successful(),
                'status'       => $mapped,
                'raw_response' => $data,
                'message'      => $data['status_message'] ?? 'Status transaksi diperiksa.',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Gagal mengecek status ke Midtrans: ' . $e->getMessage(),
            ];
        }
    }

    public function testConnection(): array
    {
        if (empty($this->serverKey)) {
            return [
                'success' => false,
                'message' => 'Server Key Midtrans belum diisi.',
            ];
        }

        try {
            // Query status of a probe order ID: 404 from Midtrans means auth succeeded; 401 means bad Server Key
            $response = Http::withBasicAuth($this->serverKey, '')
                ->withHeaders(['Accept' => 'application/json'])
                ->timeout(10)
                ->get("{$this->getCoreApiBaseUrl()}/PRENAVA-CONN-CHECK/status");

            if ($response->status() === 401) {
                return [
                    'success' => false,
                    'message' => 'Autentikasi gagal (HTTP 401). Periksa kembali Server Key dan Environment Midtrans Anda.',
                ];
            }

            if ($response->status() === 404 || $response->successful()) {
                return [
                    'success'     => true,
                    'environment' => $this->environment,
                    'message'     => "Koneksi ke server Midtrans ({$this->environment}) berhasil diverifikasi.",
                ];
            }

            return [
                'success' => false,
                'message' => 'Respons tidak terduga dari Midtrans (HTTP ' . $response->status() . ').',
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Tidak dapat menjangkau server Midtrans: ' . $e->getMessage(),
            ];
        }
    }
}
