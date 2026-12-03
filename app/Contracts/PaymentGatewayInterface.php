<?php

namespace App\Contracts;

interface PaymentGatewayInterface
{
    public function getProviderName(): string;

    /**
     * Create payment transaction on gateway.
     * Returns standardized array:
     * [
     *   'success'           => bool,
     *   'payment_gateway'   => 'MIDTRANS'|'DUITKU',
     *   'payment_method'    => string,
     *   'payment_reference' => ?string,
     *   'snap_token'        => ?string,
     *   'qr_string'         => ?string,
     *   'payment_url'       => ?string,
     *   'va_number'         => ?string,
     *   'raw_response'      => array|null,
     *   'message'           => ?string,
     * ]
     */
    public function createTransaction(array $params): array;

    public function verifyWebhookSignature(array $payload): bool;

    /**
     * Map provider webhook payload into standardized status:
     * SUCCESS | PENDING | EXPIRED | FAILED
     */
    public function parseWebhookStatus(array $payload): string;

    /**
     * Query gateway API directly for current transaction status.
     */
    public function checkTransactionStatus(string $orderNumber): array;

    /**
     * Test whether credentials can communicate with gateway server.
     */
    public function testConnection(): array;
}
