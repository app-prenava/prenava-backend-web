<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGatewayInterface;
use App\Models\PaymentGatewaySetting;
use App\Services\DuitkuService;
use Illuminate\Support\Facades\Schema;

class PaymentGatewayManager
{
    protected DuitkuService $duitkuService;

    public function __construct(DuitkuService $duitkuService)
    {
        $this->duitkuService = $duitkuService;
    }

    public function getActiveSetting(): ?PaymentGatewaySetting
    {
        if (! Schema::hasTable('payment_gateway_settings')) {
            return null;
        }

        return PaymentGatewaySetting::where('is_active', true)->first();
    }

    public function getActivePlatformFee(): float
    {
        $active = $this->getActiveSetting();
        if ($active && $active->platform_fee !== null) {
            return (float) $active->platform_fee;
        }

        return 1500.00;
    }

    public function getActiveDriver(): PaymentGatewayInterface
    {
        $active = $this->getActiveSetting();
        if ($active) {
            return $this->driver($active->provider, $active);
        }

        // Default fallback to Duitku so existing environments and tests remain 100% compatible
        return $this->driver(PaymentGatewaySetting::PROVIDER_DUITKU);
    }

    public function driver(string $provider, ?PaymentGatewaySetting $setting = null): PaymentGatewayInterface
    {
        $normalized = strtolower(trim($provider));

        if ($setting === null && Schema::hasTable('payment_gateway_settings')) {
            $setting = PaymentGatewaySetting::where('provider', $normalized)->first();
        }

        return match ($normalized) {
            PaymentGatewaySetting::PROVIDER_MIDTRANS => new MidtransGatewayService($setting),
            default => new DuitkuGatewayService($this->duitkuService, $setting),
        };
    }
}
