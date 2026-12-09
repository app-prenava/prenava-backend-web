<?php

namespace Tests\Feature;

use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Helpers\JwtTestHelpers;
use Tests\TestCase;

class NationalShippingBiteshipTest extends TestCase
{
    use RefreshDatabase;
    use JwtTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'https://sandbox.duitku.com/*' => Http::response([
                'statusCode'    => '00',
                'statusMessage' => 'SUCCESS',
                'reference'     => 'D987654TEST',
                'paymentUrl'    => 'https://sandbox.duitku.com/simulator',
                'vaNumber'      => null,
                'qrString'      => '00020101021226590014ID.LINKAJA.WWW01189360091100212623320215DS38370',
                'amount'        => 220000,
            ], 200),
        ]);
    }

    private function createVerifiedIbu(string $name, string $email, string $postalCode): User
    {
        $user = User::create([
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

        UserProfile::create([
            'user_id'     => $user->user_id,
            'photo'       => '',
            'alamat'      => 'Jl. Test Alamat ' . $name,
            'no_telepon'  => '081234567890',
            'postal_code' => $postalCode,
        ]);

        return $user;
    }

    public function test_full_national_courier_lifecycle_rates_checkout_ship_webhook_and_confirm_delivery(): void
    {
        $seller = $this->createVerifiedIbu('Penjual Bandung', 'seller.bdg@example.com', '40132');
        $buyer  = $this->createVerifiedIbu('Pembeli Surabaya', 'buyer.sby@example.com', '60261');

        $sellerToken = $this->issueToken($seller);
        $buyerToken  = $this->issueToken($buyer);

        // 1. Seller creates product with weight_gram & NATIONAL_COURIER support
        $createRes = $this->withHeader('Authorization', "Bearer {$sellerToken}")
            ->postJson('/api/shop/create', [
                'product_name'       => 'Bantal Hamil U-Shape Premium',
                'price'              => '200000',
                'category'           => 'Bantal Hamil',
                'description'        => 'Bantal hamil kondisi mulus',
                'stock'              => 3,
                'weight_gram'        => 1200,
                'origin_postal_code' => '40132',
                'shipping_methods'   => 'COD_PMB,NATIONAL_COURIER',
            ]);

        $createRes->assertStatus(201);
        $productId = (int) $createRes->json('data.product_id');

        $this->assertDatabaseHas('shop', [
            'product_id'         => $productId,
            'weight_gram'        => 1200,
            'origin_postal_code' => '40132',
        ]);

        // 2. Buyer searches areas & fetches national courier rates
        $areaRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->getJson('/api/v1/shipping/areas?q=Surabaya');
        $areaRes->assertOk();
        $this->assertNotEmpty($areaRes->json('data'));

        $ratesRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->postJson('/api/v1/shipping/rates', [
                'product_id'              => $productId,
                'quantity'                => 1,
                'destination_postal_code' => '60261',
            ]);
        $ratesRes->assertOk()
            ->assertJsonPath('meta.total_weight_gram', 1200);

        $rates = $ratesRes->json('data');
        $this->assertNotEmpty($rates);
        $selectedRate = $rates[0];

        // 3. Buyer checks out with NATIONAL_COURIER -> total = product + shipping + platform_fee (1500)
        $checkoutRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id'              => $productId,
                'quantity'                => 1,
                'shipping_method'         => 'NATIONAL_COURIER',
                'courier_code'            => $selectedRate['courier_code'],
                'courier_service'         => $selectedRate['courier_service_code'],
                'shipping_cost'           => $selectedRate['price'],
                'recipient_name'          => 'Ibu Pembeli Surabaya',
                'recipient_phone'         => '081299998888',
                'destination_address'     => 'Jl. Tunjungan No. 12, Tegalsari, Surabaya',
                'destination_postal_code' => '60261',
            ]);

        $checkoutRes->assertStatus(201);
        $orderId = (int) $checkoutRes->json('data.order_id');
        $orderNumber = (string) $checkoutRes->json('data.order_number');
        $expectedTotal = 200000 + (float) $selectedRate['price'] + 1500;

        $this->assertEquals($expectedTotal, (float) $checkoutRes->json('data.total_amount'));
        $this->assertEquals('NATIONAL_COURIER', $checkoutRes->json('data.shipping_method'));
        $this->assertNull($checkoutRes->json('data.handshake_pin'));

        // 4. Simulate sandbox payment -> status becomes PAID (not READY_FOR_PICKUP) and escrow held
        $payRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->postJson("/api/v1/payment/duitku/simulate-sandbox-pay/{$orderNumber}");
        $payRes->assertOk()
            ->assertJsonPath('data.status', ShopOrder::STATUS_PAID);
        $this->assertNull($payRes->json('data.handshake_pin'));

        $sellerWallet = Wallet::where('user_id', $seller->user_id)->firstOrFail();
        $this->assertEquals(200000.0, (float) $sellerWallet->balance_pending);
        $this->assertEquals(0.0, (float) $sellerWallet->balance_available);

        // 5. Seller ships order via Biteship -> generates tracking_number & status becomes SHIPPED
        $shipRes = $this->withHeader('Authorization', "Bearer {$sellerToken}")
            ->postJson("/api/v1/shop/orders/{$orderId}/ship");
        $shipRes->assertOk()
            ->assertJsonPath('data.status', ShopOrder::STATUS_SHIPPED);

        $biteshipOrderId = (string) $shipRes->json('data.biteship_order_id');
        $trackingNumber = (string) $shipRes->json('data.tracking_number');
        $this->assertNotEmpty($biteshipOrderId);
        $this->assertNotEmpty($trackingNumber);

        // 6. Biteship webhook updates status to delivered -> order becomes DELIVERED with delivered_at
        $webhookRes = $this->postJson('/api/v1/webhooks/biteship', [
            'order_id'           => $biteshipOrderId,
            'courier_waybill_id' => $trackingNumber,
            'status'             => 'delivered',
            'note'               => 'Paket diterima oleh Ibu Pembeli',
        ]);
        $webhookRes->assertOk();

        $order = ShopOrder::findOrFail($orderId);
        $this->assertEquals(ShopOrder::STATUS_DELIVERED, $order->status);
        $this->assertNotNull($order->delivered_at);

        // 7. Buyer checks tracking (includes last_synced_at cache timestamp)
        $trackRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->getJson("/api/v1/shop/orders/{$orderId}/tracking");
        $trackRes->assertOk()
            ->assertJsonPath('data.tracking_number', $trackingNumber)
            ->assertJsonPath('data.shipping_status', 'delivered');
        $this->assertNotEmpty($trackRes->json('data.last_synced_at'));

        // 8. Buyer confirms delivery -> order COMPLETED and escrow released to balance_available
        $confirmRes = $this->withHeader('Authorization', "Bearer {$buyerToken}")
            ->postJson("/api/v1/shop/orders/{$orderId}/confirm-delivery");
        $confirmRes->assertOk()
            ->assertJsonPath('data.status', ShopOrder::STATUS_COMPLETED);

        $sellerWallet->refresh();
        $this->assertEquals(0.0, (float) $sellerWallet->balance_pending);
        $this->assertEquals(200000.0, (float) $sellerWallet->balance_available);
    }

    public function test_auto_complete_delivered_orders_releases_escrow_after_48_hours(): void
    {
        $seller = $this->createVerifiedIbu('Seller Auto', 'seller.auto@example.com', '40132');
        $buyer  = $this->createVerifiedIbu('Buyer Auto', 'buyer.auto@example.com', '60261');

        $wallet = Wallet::create([
            'user_id'           => $seller->user_id,
            'wallet_ad'         => 0,
            'wallet_dinkes'     => 0,
            'balance_available' => 0,
            'balance_pending'   => 150000,
        ]);

        $order = ShopOrder::create([
            'order_number'          => ShopOrder::generateOrderNumber(),
            'buyer_id'              => $buyer->user_id,
            'seller_id'             => $seller->user_id,
            'total_products_amount' => 150000,
            'platform_fee'          => 1500,
            'shipping_cost'         => 18000,
            'total_amount'          => 169500,
            'shipping_method'       => ShopOrder::SHIPPING_NATIONAL_COURIER,
            'courier_code'          => 'jne',
            'courier_service'       => 'reg',
            'status'                => ShopOrder::STATUS_DELIVERED,
            'delivered_at'          => now()->subHours(50),
        ]);

        $this->artisan('prenava:auto-complete-delivered-orders')
            ->assertExitCode(0);

        $order->refresh();
        $wallet->refresh();

        $this->assertEquals(ShopOrder::STATUS_COMPLETED, $order->status);
        $this->assertEquals(0.0, (float) $wallet->balance_pending);
        $this->assertEquals(150000.0, (float) $wallet->balance_available);
    }
}
