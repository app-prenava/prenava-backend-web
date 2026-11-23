<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\ShopProduct;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopOrderPayment;
use App\Models\WalletWithdrawal;
use Tests\Helpers\JwtTestHelpers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

class MaternalShopAndDuitkuEscrowTest extends TestCase
{
    use RefreshDatabase;
    use JwtTestHelpers;

    protected User $buyer;
    protected string $buyerToken;

    protected User $seller;
    protected string $sellerToken;

    protected User $admin;
    protected string $adminToken;

    protected ShopProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'https://sandbox.duitku.com/*' => Http::response([
                'statusCode'    => '00',
                'statusMessage' => 'SUCCESS',
                'reference'     => 'D123456TEST',
                'paymentUrl'    => 'https://sandbox.duitku.com/simulator',
                'vaNumber'      => null,
                'qrString'      => '00020101021226590014ID.LINKAJA.WWW01189360091100212623320215DS38370',
                'amount'        => 61500,
            ], 200),
        ]);

        $uniq = uniqid();

        // 1. Setup Seller (Ibu Hamil)
        $this->seller = User::create([
            'name'              => 'Bunda Siti Penjual ' . $uniq,
            'email'             => "penjual_{$uniq}@prenava.test",
            'password'          => bcrypt('password123'),
            'role'              => 'ibu_hamil',
            'category'          => 'Trimester 2',
            'is_active'         => true,
            'token_version'     => 1,
            'auth_provider'     => 'google',
            'google_id'         => 'google-seller-' . $uniq,
            'email_verified_at' => now(),
        ]);
        $this->sellerToken = $this->issueToken($this->seller);

        Wallet::create([
            'user_id'           => $this->seller->user_id,
            'wallet_ad'         => 0,
            'wallet_dinkes'     => 0,
            'balance_available' => 0,
            'balance_pending'   => 0,
        ]);

        // 2. Setup Buyer (Ibu Hamil)
        $this->buyer = User::create([
            'name'              => 'Bunda Ani Pembeli ' . $uniq,
            'email'             => "pembeli_{$uniq}@prenava.test",
            'password'          => bcrypt('password123'),
            'role'              => 'ibu_hamil',
            'category'          => 'Trimester 3',
            'is_active'         => true,
            'token_version'     => 1,
            'auth_provider'     => 'google',
            'google_id'         => 'google-buyer-' . $uniq,
            'email_verified_at' => now(),
        ]);
        $this->buyerToken = $this->issueToken($this->buyer);

        Wallet::create([
            'user_id'           => $this->buyer->user_id,
            'wallet_ad'         => 0,
            'wallet_dinkes'     => 0,
            'balance_available' => 0,
            'balance_pending'   => 0,
        ]);

        // 3. Setup Admin
        $this->admin = User::create([
            'name'              => 'Admin Prenava ' . $uniq,
            'email'             => "admin_{$uniq}@prenava.test",
            'password'          => bcrypt('password123'),
            'role'              => 'admin',
            'is_active'         => true,
            'token_version'     => 1,
            'auth_provider'     => 'google',
            'google_id'         => 'google-admin-' . $uniq,
            'email_verified_at' => now(),
        ]);
        $this->adminToken = $this->issueToken($this->admin);

        // 4. Setup Product C2C
        $this->product = ShopProduct::create([
            'user_id'          => $this->seller->user_id,
            'product_name'     => 'Korset Pasca Melahirkan Maternity',
            'category'         => 'Perlengkapan Ibu',
            'description'      => 'Kondisi mulus, baru dipakai 1 minggu.',
            'price'            => 60000.00,
            'stock'            => 2,
            'shipping_methods' => 'COD_PMB,COD_POSYANDU',
            'status'           => 'ACTIVE',
            'photo'            => 'products/korset.jpg',
            'url'              => 'https://prenava.id',
            'average_rating'   => 0.00,
            'rating_count'     => 0,
        ]);
    }

    public function test_checkout_c2c_order_calculates_platform_fee_correctly(): void
    {
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->buyerToken}",
        ])->postJson('/api/v1/shop/orders/checkout', [
            'product_id'      => $this->product->product_id,
            'quantity'        => 1,
            'shipping_method' => 'COD_PMB',
            'pickup_location' => 'PMB Bidan Lilis',
            'payment_method'  => 'NQ',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('status', 'success');

        $data = $response->json('data');
        $this->assertEquals(60000.00, (float)$data['total_products_amount']);
        $this->assertEquals(1500.00, (float)$data['platform_fee']);
        $this->assertEquals(61500.00, (float)$data['total_amount']);
        $this->assertNotNull($data['handshake_pin']);
        $this->assertEquals(ShopOrder::STATUS_PENDING_PAYMENT, $data['status']);

        // Pastikan stok berkurang dari 2 menjadi 1
        $this->product->refresh();
        $this->assertEquals(1, $this->product->stock);
    }

    public function test_cannot_buy_own_product(): void
    {
        // Seller mencoba membeli produknya sendiri
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->sellerToken}",
        ])->postJson('/api/v1/shop/orders/checkout', [
            'product_id' => $this->product->product_id,
            'quantity'   => 1,
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('status', 'error');
    }

    public function test_duitku_callback_webhook_holds_escrow_in_seller_wallet(): void
    {
        // 1. Buat pesanan awal
        $orderNumber = ShopOrder::generateOrderNumber();
        $order = ShopOrder::create([
            'order_number'          => $orderNumber,
            'buyer_id'              => $this->buyer->user_id,
            'seller_id'             => $this->seller->user_id,
            'total_products_amount' => 60000.00,
            'platform_fee'          => 1500.00,
            'total_amount'          => 61500.00,
            'shipping_method'       => 'COD_PMB',
            'handshake_pin'         => '1234',
            'status'                => ShopOrder::STATUS_PENDING_PAYMENT,
        ]);

        $payment = ShopOrderPayment::create([
            'order_id'          => $order->id,
            'merchant_order_id' => $orderNumber,
            'payment_gateway'   => 'DUITKU',
            'payment_method'    => 'NQ',
            'amount'            => 61500.00,
            'status'            => ShopOrderPayment::STATUS_PENDING,
        ]);

        // 2. Hitung valid signature MD5 Duitku callback
        $merchantCode = (string) config('services.duitku.merchant_code');
        $apiKey       = (string) config('services.duitku.api_key');
        $amount       = '61500';
        $signature    = md5($merchantCode . $amount . $orderNumber . $apiKey);

        // 3. Panggil webhook callback
        $callbackResponse = $this->postJson('/api/v1/payment/duitku/callback', [
            'merchantCode'    => $merchantCode,
            'amount'          => $amount,
            'merchantOrderId' => $orderNumber,
            'signature'       => $signature,
            'resultCode'      => '00',
            'reference'       => 'TEST-REF-999',
        ]);

        $callbackResponse->assertStatus(200);

        // 4. Verifikasi status order dan escrow wallet
        $order->refresh();
        $payment->refresh();
        $this->assertEquals(ShopOrder::STATUS_READY_FOR_PICKUP, $order->status);
        $this->assertEquals(ShopOrderPayment::STATUS_SUCCESS, $payment->status);

        $sellerWallet = Wallet::where('user_id', $this->seller->user_id)->first();
        $this->assertEquals(60000.00, (float)$sellerWallet->balance_pending);
        $this->assertEquals(0.00, (float)$sellerWallet->balance_available);
    }

    public function test_handshake_pin_verification_completes_order_and_releases_escrow(): void
    {
        // 1. Buat order dengan status READY_FOR_PICKUP dan dana tersimpan di escrow
        $orderNumber = ShopOrder::generateOrderNumber();
        $order = ShopOrder::create([
            'order_number'          => $orderNumber,
            'buyer_id'              => $this->buyer->user_id,
            'seller_id'             => $this->seller->user_id,
            'total_products_amount' => 60000.00,
            'platform_fee'          => 1500.00,
            'total_amount'          => 61500.00,
            'shipping_method'       => 'COD_PMB',
            'handshake_pin'         => '7890',
            'status'                => ShopOrder::STATUS_READY_FOR_PICKUP,
        ]);

        $sellerWallet = Wallet::where('user_id', $this->seller->user_id)->first();
        $sellerWallet->holdEscrow(60000.00);

        // 2. Seller input PIN yang salah (misal: '1111')
        $wrongResponse = $this->withHeaders([
            'Authorization' => "Bearer {$this->sellerToken}",
        ])->postJson("/api/v1/shop/orders/{$order->id}/verify-handshake", [
            'pin' => '1111',
        ]);

        $wrongResponse->assertStatus(422);

        // 3. Seller input PIN yang benar ('7890')
        $correctResponse = $this->withHeaders([
            'Authorization' => "Bearer {$this->sellerToken}",
        ])->postJson("/api/v1/shop/orders/{$order->id}/verify-handshake", [
            'pin' => '7890',
        ]);

        $correctResponse->assertStatus(200);
        $correctResponse->assertJsonPath('status', 'success');

        // 4. Verifikasi status order COMPLETED dan escrow berpindah ke balance_available
        $order->refresh();
        $sellerWallet->refresh();
        $this->assertEquals(ShopOrder::STATUS_COMPLETED, $order->status);
        $this->assertNotNull($order->handshake_verified_at);
        $this->assertEquals(0.00, (float)$sellerWallet->balance_pending);
        $this->assertEquals(60000.00, (float)$sellerWallet->balance_available);
    }

    public function test_wallet_payout_request_and_admin_processing_lifecycle(): void
    {
        // 1. Berikan saldo aktif Rp 100.000 ke seller
        $sellerWallet = Wallet::where('user_id', $this->seller->user_id)->first();
        $sellerWallet->update(['balance_available' => 100000.00]);

        // 2. Seller ajukan penarikan Rp 50.000 ke DANA
        $payoutResponse = $this->withHeaders([
            'Authorization' => "Bearer {$this->sellerToken}",
        ])->postJson('/api/v1/wallet/withdrawals/request', [
            'amount'         => 50000,
            'payout_channel' => 'DANA',
            'account_number' => '081234567890',
            'account_name'   => 'Siti Aminah',
        ]);

        $payoutResponse->assertStatus(201);
        $withdrawalId = $payoutResponse->json('data.withdrawal_id');

        // Saldo berkurang menjadi Rp 50.000
        $sellerWallet->refresh();
        $this->assertEquals(50000.00, (float)$sellerWallet->balance_available);

        // 3. Admin menyetujui penarikan (APPROVE)
        $approveResponse = $this->withHeaders([
            'Authorization' => "Bearer {$this->adminToken}",
        ])->postJson("/api/v1/admin/wallet/withdrawals/{$withdrawalId}/process", [
            'action'      => 'APPROVE',
            'admin_notes' => 'Transfer berhasil via DANA Disbursement.',
        ]);

        $approveResponse->assertStatus(200);
        $withdrawal = WalletWithdrawal::find($withdrawalId);
        $this->assertEquals(WalletWithdrawal::STATUS_PROCESSED, $withdrawal->status);

        // 4. Pengajuan kedua Rp 30.000 lalu ditolak admin (REJECT) -> Saldo kembali
        $payout2 = $this->withHeaders([
            'Authorization' => "Bearer {$this->sellerToken}",
        ])->postJson('/api/v1/wallet/withdrawals/request', [
            'amount'         => 30000,
            'payout_channel' => 'GOPAY',
            'account_number' => '081234567890',
            'account_name'   => 'Siti Aminah',
        ]);
        $payout2->assertStatus(201);
        $withdrawalId2 = $payout2->json('data.withdrawal_id');

        $sellerWallet->refresh();
        $this->assertEquals(20000.00, (float)$sellerWallet->balance_available);

        // Admin REJECT
        $rejectResponse = $this->withHeaders([
            'Authorization' => "Bearer {$this->adminToken}",
        ])->postJson("/api/v1/admin/wallet/withdrawals/{$withdrawalId2}/process", [
            'action'      => 'REJECT',
            'admin_notes' => 'Nomor e-wallet tidak terdaftar.',
        ]);
        $rejectResponse->assertStatus(200);

        // Saldo aktif seller harus kembali menjadi Rp 50.000
        $sellerWallet->refresh();
        $this->assertEquals(50000.00, (float)$sellerWallet->balance_available);
    }

    public function test_rejects_unverified_non_google_user_from_checkout(): void
    {
        $unverifiedUser = User::create([
            'name'              => 'Unverified User',
            'email'             => 'unverified_' . uniqid() . '@prenava.test',
            'password'          => bcrypt('password123'),
            'role'              => 'ibu_hamil',
            'is_active'         => true,
            'token_version'     => 1,
            'auth_provider'     => 'email',
            'google_id'         => null,
            'email_verified_at' => now(),
        ]);
        $token = $this->issueToken($unverifiedUser);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id' => $this->product->product_id,
                'quantity'   => 1,
            ]);

        $response->assertStatus(403)
            ->assertJson([
                'status'                       => 'error',
                'requires_google_verification' => true,
            ]);
    }

    public function test_multi_quantity_checkout_decrements_stock_and_transitions_to_sold_out(): void
    {
        // Setup produk multi-stok (misal: 3 kotak susu hamil)
        $multiProduct = ShopProduct::create([
            'user_id'          => $this->seller->user_id,
            'product_name'     => 'Susu Ibu Hamil Prenagen Lactamom 400g',
            'category'         => 'Nutrisi & Suplemen',
            'description'      => 'Susu bernutrisi tinggi untuk ibu hamil',
            'price'            => 45000,
            'stock'            => 3,
            'status'           => 'ACTIVE',
            'shipping_methods' => 'COD_PMB,COD_POSYANDU',
            'url'              => 'https://prenava.id/product/milk-400g',
            'photo'            => 'shop/milk.png',
        ]);

        // 1. Pembeli checkout 2 unit
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->buyerToken)
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id' => $multiProduct->product_id,
                'quantity'   => 2,
            ]);

        $response->assertStatus(201);
        $multiProduct->refresh();
        $this->assertEquals(1, $multiProduct->stock);
        $this->assertEquals('ACTIVE', $multiProduct->status);

        // 2. Pembeli checkout sisa 1 unit -> stok habis, status SOLD_OUT
        $response2 = $this->withHeader('Authorization', 'Bearer ' . $this->buyerToken)
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id' => $multiProduct->product_id,
                'quantity'   => 1,
            ]);

        $response2->assertStatus(201);
        $multiProduct->refresh();
        $this->assertEquals(0, $multiProduct->stock);
        $this->assertEquals('SOLD_OUT', $multiProduct->status);
    }

    public function test_insufficient_stock_rejects_checkout(): void
    {
        $singleProduct = ShopProduct::create([
            'user_id'          => $this->seller->user_id,
            'product_name'     => 'Bantal Hamil Single Unit',
            'category'         => 'Perlengkapan Hamil',
            'price'            => 100000,
            'stock'            => 1,
            'status'           => 'ACTIVE',
            'shipping_methods' => 'COD_PMB',
            'url'              => 'https://prenava.id/product/pillow',
            'photo'            => 'shop/pillow.png',
        ]);

        // Pembeli ingin beli 2 unit padahal stok cuma 1
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->buyerToken)
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id' => $singleProduct->product_id,
                'quantity'   => 2,
            ]);

        $response->assertStatus(400)
            ->assertJson([
                'status' => 'error',
            ]);
    }

    public function test_anti_hoarding_guard_blocks_third_unpaid_order(): void
    {
        $productA = ShopProduct::create([
            'user_id'          => $this->seller->user_id,
            'product_name'     => 'Item A',
            'price'            => 20000,
            'stock'            => 5,
            'status'           => 'ACTIVE',
            'shipping_methods' => 'COD_PMB',
            'url'              => 'https://prenava.id/product/a',
            'photo'            => 'shop/item-a.png',
        ]);

        // Buat 2 pesanan pending aktif
        $this->withHeader('Authorization', 'Bearer ' . $this->buyerToken)
            ->postJson('/api/v1/shop/orders/checkout', ['product_id' => $productA->product_id, 'quantity' => 1])
            ->assertStatus(201);

        $this->withHeader('Authorization', 'Bearer ' . $this->buyerToken)
            ->postJson('/api/v1/shop/orders/checkout', ['product_id' => $productA->product_id, 'quantity' => 1])
            ->assertStatus(201);

        // Pesanan ke-3 ditolak oleh guard anti-hoarding
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->buyerToken)
            ->postJson('/api/v1/shop/orders/checkout', ['product_id' => $productA->product_id, 'quantity' => 1]);

        $response->assertStatus(400)
            ->assertJsonFragment([
                'message' => 'Anda memiliki 2 pesanan yang belum diselesaikan. Harap selesaikan pembayaran atau batalkan pesanan sebelumnya terlebih dahulu.',
            ]);
    }

    public function test_auto_release_expired_orders_restores_stock(): void
    {
        $product = ShopProduct::create([
            'user_id'          => $this->seller->user_id,
            'product_name'     => 'Buku KIA Eksklusif',
            'price'            => 35000,
            'stock'            => 1,
            'status'           => 'ACTIVE',
            'shipping_methods' => 'COD_PMB',
            'url'              => 'https://prenava.id/product/kia',
            'photo'            => 'shop/kia.png',
        ]);

        // Checkout 1 unit -> stok menjadi 0, status SOLD_OUT
        $res = $this->withHeader('Authorization', 'Bearer ' . $this->buyerToken)
            ->postJson('/api/v1/shop/orders/checkout', [
                'product_id' => $product->product_id,
                'quantity'   => 1,
            ]);
        $res->assertStatus(201);

        $product->refresh();
        $this->assertEquals(0, $product->stock);
        $this->assertEquals('SOLD_OUT', $product->status);

        $orderId = $res->json('data.order_id');
        $order = ShopOrder::find($orderId);

        // Simulasikan waktu melewati batas 15 menit
        $order->update(['expires_at' => now()->subMinutes(1)]);

        // Jalankan artisan command release expired orders
        $this->artisan('shop:release-expired-orders')
            ->assertExitCode(0);

        // Cek pesanan menjadi EXPIRED dan stok kembali menjadi 1, status ACTIVE
        $order->refresh();
        $this->assertEquals(ShopOrder::STATUS_EXPIRED, $order->status);

        $product->refresh();
        $this->assertEquals(1, $product->stock);
        $this->assertEquals('ACTIVE', $product->status);
    }
}
