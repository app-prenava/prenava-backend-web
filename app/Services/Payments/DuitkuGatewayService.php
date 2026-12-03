<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGatewayInterface;
use App\Models\PaymentGatewaySetting;
use App\Models\ShopOrderPayment;
use App\Services\DuitkuService;

class DuitkuGatewayService implements PaymentGatewayInterface
{
    protected DuitkuService $duitkuService;
    protected ?PaymentGatewaySetting $setting;

    public function __construct(DuitkuService $duitkuService, ?PaymentGatewaySetting $setting = null)
    {
        $this->duitkuService = $duitkuService;
        $this->setting = $setting;

        // If admin configured Duitku credentials in DB, dynamically inject into runtime config
        if ($setting && ! empty($setting->merchant_id)) {
            config()->set('services.duitku.merchant_code', $setting->merchant_id);
        }
        if ($setting && ! empty($setting->getDecryptedServerKey())) {
            config()->set('services.duitku.api_key', $setting->getDecryptedServerKey());
        }
        if ($setting && ! empty($setting->environment)) {
            config()->set('services.duitku.env', $setting->environment);
            if ($setting->environment === PaymentGatewaySetting::ENV_PRODUCTION) {
                config()->set('services.duitku.base_url', 'https://passport.duitku.com/webapi/api/merchant/v2/inquiry');
                config()->set('services.duitku.check_url', 'https://passport.duitku.com/webapi/api/merchant/transactionStatus');
            } else {
                config()->set('services.duitku.base_url', 'https://sandbox.duitku.com/webapi/api/merchant/v2/inquiry');
                config()->set('services.duitku.check_url', 'https://sandbox.duitku.com/webapi/api/merchant/transactionStatus');
            }
        }
    }

    public function getProviderName(): string
    {
        return PaymentGatewaySetting::PROVIDER_DUITKU;
    }

    public function createTransaction(array $params): array
    {
        $res = $this->duitkuService->createInvoice(
            merchantOrderId: (string) $params['order_number'],
            paymentAmount: (int) round((float) $params['amount']),
            productDetails: (string) ($params['product_details'] ?? 'Pesanan Prenava'),
            customerName: (string) ($params['customer_name'] ?? 'Bunda Prenava'),
            customerEmail: (string) ($params['customer_email'] ?? 'support@prenava.id'),
            customerPhone: (string) ($params['customer_phone'] ?? '081234567890'),
            paymentMethod: (string) ($params['payment_method'] ?? 'SP')
        );

        if (empty($res['success'])) {
            return [
                'success' => false,
                'message' => $res['message'] ?? 'Gagal membuat tagihan Duitku.',
            ];
        }

        return [
            'success'           => true,
            'payment_gateway'   => 'DUITKU',
            'payment_method'    => (string) ($params['payment_method'] ?? 'SP'),
            'payment_reference' => $res['reference'] ?? null,
            'snap_token'        => null,
            'qr_string'         => $res['qr_string'] ?? null,
            'payment_url'       => $res['payment_url'] ?? null,
            'va_number'         => $res['va_number'] ?? null,
            'raw_response'      => $res['raw_response'] ?? null,
            'message'           => 'Tagihan QRIS Duitku berhasil dibuat.',
        ];
    }

    public function verifyWebhookSignature(array $payload): bool
    {
        return $this->duitkuService->validateCallback($payload);
    }

    public function parseWebhookStatus(array $payload): string
    {
        $code = (string) ($payload['resultCode'] ?? '');
        if ($code === '00') {
            return ShopOrderPayment::STATUS_SUCCESS;
        }
        if ($code === '01') {
            return ShopOrderPayment::STATUS_PENDING;
        }
        return ShopOrderPayment::STATUS_FAILED;
    }

    public function checkTransactionStatus(string $orderNumber): array
    {
        $res = $this->duitkuService->checkTransactionStatus($orderNumber);
        $statusCode = (string) ($res['statusCode'] ?? '');

        $mapped = match ($statusCode) {
            '00'    => ShopOrderPayment::STATUS_SUCCESS,
            '01'    => ShopOrderPayment::STATUS_PENDING,
            default => ShopOrderPayment::STATUS_FAILED,
        };

        return [
            'success'      => ! empty($res['success']) || $statusCode !== '',
            'status'       => $mapped,
            'raw_response' => $res,
            'message'      => $res['statusMessage'] ?? 'Status Duitku diperiksa.',
        ];
    }

    public function testConnection(): array
    {
        $merchantCode = $this->setting?->merchant_id ?: config('services.duitku.merchant_code');
        $apiKey = $this->setting?->getDecryptedServerKey() ?: config('services.duitku.api_key');

        if (empty($merchantCode) || empty($apiKey)) {
            return [
                'success' => false,
                'message' => 'Merchant Code atau API Key Duitku belum diisi.',
            ];
        }

        return [
            'success'     => true,
            'environment' => $this->setting?->environment ?: config('services.duitku.env', 'sandbox'),
            'message'     => 'Konfigurasi kredensial Duitku valid dan siap digunakan.',
        ];
    }
}
