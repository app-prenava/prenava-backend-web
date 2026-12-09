<?php

namespace Tests\Feature;

use App\Models\PaymentGatewaySetting;
use App\Models\ShopOrder;
use App\Models\ShopOrderPayment;
use App\Models\ShopProduct;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Helpers\JwtTestHelpers;
use Tests\TestCase;

class MidtransGatewayAndAdminSettingsTest extends TestCase
{
    use RefreshDatabase;
    use JwtTestHelpers;

    private function createAdmin(): User
    {
        return User::create([
            'name'              => 'Super Admin Prenava',
            'email'             => 'admin.pg@prenava.id',
            'password'          => Hash::make('secret1234'),
            'role'              => 'admin',
            'is_active'         => true,
            'token_version'     => 1,
            'email_verified_at' => now(),
        ]);
    }

    private function createVerifiedIbu(string $name, string $email): User
    {
        return User::create([
            'name'              => $name,
            'email'             => $email,
            'password'          => Hash::make('secret1234'),
            'role'              => 'ibu_hamil',
            'category'          => 'Trimester 2',
            'is_active'         => true,
            'token_version'     => 1,
            'google_id'         => 'gid_' . md5($email),
            'auth_provider'     => 'google',
            'email_verified_at' => now(),
        ]);
    }

    public function test_admin_can_configure_encrypt_activate_and_checkout_with_midtrans(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token'        => 'snap-token-midtrans-12345',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-midtrans-12345',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/PRENAVA-CONN-CHECK/status' => Http::response([
                'status_code'    => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 404),
        ]);

        $admin = $this->createAdmin();
        $adminToken = $this->issueToken($admin);

        // 1. Admin configures Midtrans Sandbox with encrypted Server Key & custom platform_fee 2000
        $serverKey = 'SB-Mid-server-TestSecretKey987654';
        $updateRes = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson('/api/admin/payment-gateways/midtrans', [
                'environment'      => 'sandbox',
                'merchant_id'      => 'G999888777',
                'client_key'       => 'SB-Mid-client-TestClientKey',
                'server_key'       => $serverKey,
                'enabled_channels' => ['qris', 'gopay', 'bca_va'],
                'platform_fee'     => 2000,
            ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.provider', 'midtrans')
            ->assertJsonPath('data.has_server_key', true)
            ->assertJsonPath('data.platform_fee', 2000);

        // Ensure plaintext server key is NEVER returned in API response
        $this->assertStringNotContainsString($serverKey, $updateRes->getContent());

        // Ensure DB stores encrypted ciphertext, not plaintext
        $setting = PaymentGatewaySetting::where('provider', 'midtrans')->firstOrFail();
        $this->assertNotEquals($serverKey, $setting->server_key_encrypted);
        $this->assertEquals($serverKey, $setting->getDecryptedServerKey());

        // 2. Admin tests connection -> 200 OK
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson('/api/admin/payment-gateways/midtrans/test')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        // 3. Admin activates Midtrans as default gateway
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson('/api/admin/payment-gateways/midtrans/activate')
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        // 4. Buyer checks active payment gateway endpoint -> returns MIDTRANS & dynamic platform_fee (no secrets)
        $seller = $this->createVerifiedIbu('Penjual Midtrans', 'seller.mid@example.com');
        $buyer  = $this->createVerifiedIbu('Pembeli Midtrans', 'buyer.mid@example.com');
        $buyerToken = $this->issueToken($buyer);

        $activeGwRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->getJson('/api/v1/payment/active-gateway');
        $activeGwRes->assertOk()
            ->assertJsonPath('data.provider', 'MIDTRANS')
            ->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.platform_fee', 2000);
        $this->assertStringNotContainsString($serverKey, $activeGwRes->getContent());

        $product = ShopProduct::create([
            'user_id'          => $seller->user_id,
            'product_name'     => 'Korset Ibu Hamil',
            'category'         => 'Pakaian Hamil',
            'price'            => 100000,
            'stock'            => 2,
            'weight_gram'      => 400,
            'shipping_methods' => 'COD_PMB,NATIONAL_COURIER',
            'status'           => 'ACTIVE',
            'photo'            => 'shop/default.png',
        ]);

        $checkoutRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id'      => $product->product_id,
                'quantity'        => 1,
                'shipping_method' => 'COD_PMB',
            ]);

        $checkoutRes->assertStatus(201)
            ->assertJsonPath('data.platform_fee', '2000.00')
            ->assertJsonPath('data.total_amount', '102000.00')
            ->assertJsonPath('data.payment.payment_gateway', 'MIDTRANS')
            ->assertJsonPath('data.payment.snap_token', 'snap-token-midtrans-12345');

        $orderNumber = (string) $checkoutRes->json('data.order_number');

        // 5. Midtrans webhook with INVALID signature -> 403 Forbidden
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id'           => $orderNumber,
            'status_code'        => '200',
            'gross_amount'       => '102000.00',
            'transaction_status' => 'settlement',
            'signature_key'      => 'invalid-signature',
        ])->assertStatus(403);

        // 6. Midtrans webhook with VALID SHA-512 signature -> settlement holds escrow once (idempotent)
        $validSig = hash('sha512', $orderNumber . '200' . '102000.00' . $serverKey);
        $webhookPayload = [
            'order_id'           => $orderNumber,
            'status_code'        => '200',
            'gross_amount'       => '102000.00',
            'transaction_status' => 'settlement',
            'payment_type'       => 'qris',
            'transaction_id'     => 'mid-tx-001',
            'signature_key'      => $validSig,
        ];

        $this->postJson('/api/v1/webhooks/midtrans', $webhookPayload)->assertOk();
        // Send duplicate webhook -> must remain idempotent (no double escrow)
        $this->postJson('/api/v1/webhooks/midtrans', $webhookPayload)->assertOk();

        $sellerWallet = Wallet::where('user_id', $seller->user_id)->firstOrFail();
        $this->assertEquals(100000.0, (float) $sellerWallet->balance_pending);

        $order = ShopOrder::where('order_number', $orderNumber)->firstOrFail();
        $this->assertEquals(ShopOrder::STATUS_READY_FOR_PICKUP, $order->status);

        // 7. Admin lists payments -> shows MIDTRANS payment
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson('/api/admin/payments?payment_gateway=MIDTRANS')
            ->assertOk()
            ->assertJsonPath('data.data.0.merchant_order_id', $orderNumber)
            ->assertJsonPath('data.data.0.status', ShopOrderPayment::STATUS_SUCCESS);
    }

    public function test_midtrans_expire_webhook_restores_product_stock(): void
    {
        $serverKey = 'SB-Mid-server-ExpireTestKey12345';
        $setting = PaymentGatewaySetting::create([
            'provider'    => 'midtrans',
            'is_active'   => true,
            'environment' => 'sandbox',
            'merchant_id' => 'G111222333',
            'platform_fee'=> 1500,
        ]);
        $setting->setPlainServerKey($serverKey);
        $setting->save();

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token'        => 'snap-token-expire',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-expire',
            ], 201),
        ]);

        $seller = $this->createVerifiedIbu('Seller Expire', 'seller.exp@example.com');
        $buyer  = $this->createVerifiedIbu('Buyer Expire', 'buyer.exp@example.com');
        $buyerToken = $this->issueToken($buyer);

        $product = ShopProduct::create([
            'user_id'          => $seller->user_id,
            'product_name'     => 'Pompa ASI Elektrik',
            'category'         => 'Pompa ASI & Aksesoris',
            'price'            => 250000,
            'stock'            => 1,
            'weight_gram'      => 600,
            'shipping_methods' => 'COD_PMB',
            'status'           => 'ACTIVE',
            'photo'            => 'shop/default.png',
        ]);

        $checkoutRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id' => $product->product_id,
                'quantity'   => 1,
            ]);
        $checkoutRes->assertStatus(201);
        $orderNumber = (string) $checkoutRes->json('data.order_number');

        $product->refresh();
        $this->assertEquals(0, $product->stock);
        $this->assertEquals('SOLD_OUT', $product->status);

        // Fire Midtrans expire webhook
        $sig = hash('sha512', $orderNumber . '202' . '251500.00' . $serverKey);
        $this->postJson('/api/v1/webhooks/midtrans', [
            'order_id'           => $orderNumber,
            'status_code'        => '202',
            'gross_amount'       => '251500.00',
            'transaction_status' => 'expire',
            'signature_key'      => $sig,
        ])->assertOk();

        $product->refresh();
        $this->assertEquals(1, $product->stock);
        $this->assertEquals('ACTIVE', $product->status);
    }

    public function test_check_status_endpoint_supports_midtrans_and_national_courier_without_pin(): void
    {
        $serverKey = 'SB-Mid-server-CheckStatusKey999';
        $setting = PaymentGatewaySetting::create([
            'provider'     => 'midtrans',
            'is_active'    => true,
            'environment'  => 'sandbox',
            'merchant_id'  => 'G555666777',
            'platform_fee' => 2500,
        ]);
        $setting->setPlainServerKey($serverKey);
        $setting->save();

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token'        => 'snap-token-national-999',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-national-999',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code'        => '200',
                'transaction_status' => 'settlement',
                'payment_type'       => 'qris',
            ], 200),
        ]);

        $seller = $this->createVerifiedIbu('Seller Nat Mid', 'seller.natmid@example.com');
        $buyer  = $this->createVerifiedIbu('Buyer Nat Mid', 'buyer.natmid@example.com');
        $buyerToken = $this->issueToken($buyer);

        $product = ShopProduct::create([
            'user_id'            => $seller->user_id,
            'product_name'       => 'Tas Perlengkapan Bayi',
            'category'           => 'Perlengkapan Bayi',
            'price'              => 180000,
            'stock'              => 3,
            'weight_gram'        => 800,
            'origin_postal_code' => '40132',
            'shipping_methods'   => 'COD_PMB,NATIONAL_COURIER',
            'status'             => 'ACTIVE',
            'photo'              => 'shop/default.png',
        ]);

        $checkoutRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id'              => $product->product_id,
                'quantity'                => 1,
                'shipping_method'         => 'NATIONAL_COURIER',
                'courier_code'            => 'jne',
                'courier_service'         => 'reg',
                'shipping_cost'           => 18000,
                'recipient_name'          => 'Ibu Buyer',
                'recipient_phone'         => '081234567890',
                'destination_address'     => 'Jl. Merdeka No. 1, Bandung',
                'destination_postal_code' => '40111',
            ]);

        $checkoutRes->assertStatus(201)
            ->assertJsonPath('data.payment.payment_gateway', 'MIDTRANS');
        $this->assertNull($checkoutRes->json('data.handshake_pin'));

        $orderNumber = (string) $checkoutRes->json('data.order_number');

        $statusRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->getJson("/api/v1/payment/duitku/check-status/{$orderNumber}");

        $statusRes->assertOk()
            ->assertJsonPath('data.is_paid', true)
            ->assertJsonPath('data.order_status', ShopOrder::STATUS_PAID)
            ->assertJsonPath('data.payment_gateway', 'MIDTRANS');
        $this->assertNull($statusRes->json('data.handshake_pin'));

        $sellerWallet = Wallet::where('user_id', $seller->user_id)->firstOrFail();
        $this->assertEquals(180000.0, (float) $sellerWallet->balance_pending);
    }
}
