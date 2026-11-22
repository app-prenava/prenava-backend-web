<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class DuitkuService
{
    protected string $merchantCode;
    protected string $apiKey;
    protected string $baseUrl;
    protected string $checkUrl;
    protected string $callbackUrl;
    protected string $returnUrl;
    protected int $expiryPeriod;
    protected string $env;

    public function __construct()
    {
        $this->merchantCode = (string) config('services.duitku.merchant_code', env('DUITKU_MERCHANT_CODE', ''));
        $this->apiKey       = (string) config('services.duitku.api_key', env('DUITKU_API_KEY', ''));
        $this->baseUrl      = (string) config('services.duitku.base_url', 'https://sandbox.duitku.com/webapi/api/merchant/v2/inquiry');
        $this->checkUrl     = (string) config('services.duitku.check_url', 'https://sandbox.duitku.com/webapi/api/merchant/transactionStatus');
        $this->callbackUrl  = (string) config('services.duitku.callback_url', 'https://prenavabe.cloud/api/v1/payment/duitku/callback');
        $this->returnUrl    = (string) config('services.duitku.return_url', 'https://prenava.id');
        $this->expiryPeriod = (int) config('services.duitku.expiry_period', 60);
        $this->env          = (string) config('services.duitku.env', 'sandbox');
    }

    /**
     * Hitung signature MD5 untuk pembuatan transaksi (Inquiry)
     * Format: MD5(merchantCode + merchantOrderId + paymentAmount + apiKey)
     */
    public function generateInquirySignature(string $merchantOrderId, int $paymentAmount): string
    {
        return md5($this->merchantCode . $merchantOrderId . $paymentAmount . $this->apiKey);
    }

    /**
     * Hitung signature MD5 untuk pengecekan status transaksi
     * Format: MD5(merchantCode + merchantOrderId + apiKey)
     */
    public function generateCheckStatusSignature(string $merchantOrderId): string
    {
        return md5($this->merchantCode . $merchantOrderId . $this->apiKey);
    }

    /**
     * Verifikasi signature callback dari Duitku
     * Format: MD5(merchantCode + amount + merchantOrderId + apiKey)
     */
    public function validateCallback(array $payload): bool
    {
        $merchantCode    = (string) ($payload['merchantCode'] ?? '');
        $amount          = (string) ($payload['amount'] ?? '');
        $merchantOrderId = (string) ($payload['merchantOrderId'] ?? '');
        $signature       = (string) ($payload['signature'] ?? '');
        $resultCode      = (string) ($payload['resultCode'] ?? '');

        if (empty($signature) || empty($merchantOrderId) || empty($amount)) {
            Log::warning('Duitku callback missing essential parameters', $payload);
            return false;
        }

        // Pastikan merchant code cocok jika diset
        if (!empty($this->merchantCode) && $merchantCode !== $this->merchantCode) {
            Log::warning('Duitku callback merchant code mismatch', [
                'expected' => $this->merchantCode,
                'received' => $merchantCode,
            ]);
            return false;
        }

        $expectedSignature = md5($merchantCode . $amount . $merchantOrderId . $this->apiKey);

        if (!hash_equals(strtolower($expectedSignature), strtolower($signature))) {
            Log::warning('Duitku callback signature mismatch', [
                'expected' => $expectedSignature,
                'received' => $signature,
            ]);
            return false;
        }

        // resultCode 00 menandakan transaksi sukses
        return $resultCode === '00';
    }

    /**
     * Buat invoice transaksi Duitku QRIS
     *
     * @param string $merchantOrderId Nomor unik order internal (misal: ORD-20261122-ABCD)
     * @param int $paymentAmount Nominal total pembayaran (integer rupiah)
     * @param string $productDetails Rincian produk
     * @param string $customerName Nama pembeli
     * @param string $customerEmail Email pembeli
     * @param string $customerPhone Nomor HP pembeli
     * @param string $paymentMethod Kode metode bayar ('SP' = ShopeePay QRIS, 'NQ' = Nobu QRIS)
     * @return array
     */
    public function createInvoice(
        string $merchantOrderId,
        int $paymentAmount,
        string $productDetails,
        string $customerName = 'Pelanggan Prenava',
        string $customerEmail = 'support@prenava.id',
        string $customerPhone = '081234567890',
        string $paymentMethod = 'SP'
    ): array {
        $signature = $this->generateInquirySignature($merchantOrderId, $paymentAmount);

        $payload = [
            'merchantCode'     => $this->merchantCode,
            'paymentAmount'    => $paymentAmount,
            'paymentMethod'    => $paymentMethod,
            'merchantOrderId'  => $merchantOrderId,
            'productDetails'   => $productDetails,
            'email'            => $customerEmail,
            'phoneNumber'      => $customerPhone,
            'additionalParam'  => '',
            'merchantUserInfo' => $customerName,
            'customerVaName'   => $customerName,
            'callbackUrl'      => $this->callbackUrl,
            'returnUrl'        => $this->returnUrl,
            'signature'        => $signature,
            'expiryPeriod'     => $this->expiryPeriod,
        ];

        try {
            $response = Http::timeout(15)
                ->asJson()
                ->post($this->baseUrl, $payload);

            if ($response->successful()) {
                $data = $response->json();
                $statusCode = (string) ($data['statusCode'] ?? '');

                if ($statusCode === '00') {
                    return [
                        'success'           => true,
                        'reference'         => $data['reference'] ?? null,
                        'payment_url'       => $data['paymentUrl'] ?? null,
                        'va_number'         => $data['vaNumber'] ?? null,
                        'qr_string'         => $data['qrString'] ?? null,
                        'amount'            => $data['amount'] ?? $paymentAmount,
                        'raw_response'      => $data,
                    ];
                }

                Log::error('Duitku API returned non-success code', [
                    'code' => $statusCode,
                    'message' => $data['statusMessage'] ?? '',
                    'payload' => $payload,
                ]);

                return [
                    'success'      => false,
                    'message'      => $data['statusMessage'] ?? 'Pembayaran gagal diinisiasi ke Duitku.',
                    'raw_response' => $data,
                ];
            }

            Log::error('Duitku HTTP request failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

        } catch (Exception $e) {
            Log::error('Duitku createInvoice exception: ' . $e->getMessage(), [
                'order_id' => $merchantOrderId,
            ]);
        }

        // Fallback untuk sandbox simulasi lokal jika jaringan eksternal sandbox Duitku sedang timeout
        if ($this->env === 'sandbox') {
            Log::info('Generating mock Duitku QRIS response for sandbox offline environment');
            $mockQr = '00020101021226590014ID.LINKAJA.WWW01189360091100212623320215DS38370' . $merchantOrderId . '520454115303360540' . $paymentAmount . '5802ID5914PRENAVA STORE6007BANDUNG6304ABCD';
            $mockUrl = 'https://sandbox.duitku.com/simulator?merchantOrderId=' . urlencode($merchantOrderId);

            return [
                'success'           => true,
                'reference'         => 'SANDBOX-REF-' . strtoupper(bin2hex(random_bytes(4))),
                'payment_url'       => $mockUrl,
                'va_number'         => null,
                'qr_string'         => $mockQr,
                'amount'            => $paymentAmount,
                'raw_response'      => [
                    'mock' => true,
                    'message' => 'Simulated sandbox QRIS response',
                ],
            ];
        }

        return [
            'success' => false,
            'message' => 'Layanan payment gateway sedang tidak dapat dihubungi.',
        ];
    }

    /**
     * Cek status transaksi ke gateway Duitku
     */
    public function checkTransactionStatus(string $merchantOrderId): array
    {
        $signature = $this->generateCheckStatusSignature($merchantOrderId);

        $payload = [
            'merchantCode'    => $this->merchantCode,
            'merchantOrderId' => $merchantOrderId,
            'signature'       => $signature,
        ];

        try {
            $response = Http::timeout(10)
                ->asJson()
                ->post($this->checkUrl, $payload);

            if ($response->successful()) {
                $data = $response->json();
                $statusCode = (string) ($data['statusCode'] ?? '');

                return [
                    'success'      => true,
                    'is_paid'      => ($statusCode === '00'),
                    'status_code'  => $statusCode,
                    'message'      => $data['statusMessage'] ?? '',
                    'amount'       => $data['amount'] ?? null,
                    'raw_response' => $data,
                ];
            }
        } catch (Exception $e) {
            Log::error('Duitku checkTransactionStatus exception: ' . $e->getMessage());
        }

        return [
            'success' => false,
            'is_paid' => false,
            'message' => 'Gagal mengecek status transaksi ke Duitku.',
        ];
    }
}
