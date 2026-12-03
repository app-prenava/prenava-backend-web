<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class PaymentGatewaySetting extends Model
{
    public const PROVIDER_MIDTRANS = 'midtrans';
    public const PROVIDER_DUITKU   = 'duitku';

    public const ENV_SANDBOX    = 'sandbox';
    public const ENV_PRODUCTION = 'production';

    protected $table = 'payment_gateway_settings';

    protected $fillable = [
        'provider',
        'is_active',
        'environment',
        'merchant_id',
        'client_key',
        'server_key_encrypted',
        'enabled_channels',
        'platform_fee',
        'updated_by',
    ];

    protected $hidden = [
        'server_key_encrypted',
    ];

    protected $casts = [
        'is_active'        => 'boolean',
        'enabled_channels' => 'array',
        'platform_fee'     => 'decimal:2',
    ];

    public function setPlainServerKey(?string $plainKey): void
    {
        if ($plainKey === null || trim($plainKey) === '') {
            return;
        }
        $this->server_key_encrypted = Crypt::encryptString(trim($plainKey));
    }

    public function getDecryptedServerKey(): ?string
    {
        if (empty($this->server_key_encrypted)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->server_key_encrypted);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function getMaskedServerKey(): ?string
    {
        $plain = $this->getDecryptedServerKey();
        if (empty($plain)) {
            return null;
        }

        $len = strlen($plain);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }

        return substr($plain, 0, 6) . str_repeat('*', max(4, $len - 10)) . substr($plain, -4);
    }

    public function toSafeAdminArray(): array
    {
        return [
            'id'               => $this->id,
            'provider'         => $this->provider,
            'is_active'        => (bool) $this->is_active,
            'environment'      => $this->environment,
            'merchant_id'      => $this->merchant_id,
            'client_key'       => $this->client_key,
            'has_server_key'   => ! empty($this->server_key_encrypted),
            'server_key_masked'=> $this->getMaskedServerKey(),
            'enabled_channels' => $this->enabled_channels ?? [],
            'platform_fee'     => (float) $this->platform_fee,
            'updated_by'       => $this->updated_by,
            'updated_at'       => $this->updated_at?->toIso8601String(),
        ];
    }
}
