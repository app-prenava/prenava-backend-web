<?php

namespace Tests\Unit;

use Tests\TestCase;
use App\Models\User;
use App\Models\Wallet;
use App\Models\ShopProduct;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopOrderPayment;
use App\Models\WalletWithdrawal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;

class MaternalShopAndWalletModelsTest extends TestCase
{
    use DatabaseTransactions;

    protected User $buyer;
    protected User $seller;
    protected Wallet $sellerWallet;

    protected function setUp(): void
    {
        parent::setUp();

        $uniq = uniqid();

        $this->seller = User::create([
            'name'              => 'Bunda Penjual ' . $uniq,
            'email'             => "seller_{$uniq}@prenava.test",
            'password'          => bcrypt('password123'),
            'role'              => 'ibu_hamil',
            'category'          => 'Trimester 2',
            'is_active'         => true,
            'email_verified_at' => now(),
        ]);

        $this->sellerWallet = Wallet::create([
            'user_id'           => $this->seller->user_id,
            'wallet_ad'         => 0,
            'wallet_dinkes'     => 0,
            'balance_available' => 0,
            'balance_pending'   => 0,
        ]);

        $this->buyer = User::create([
            'name'              => 'Bunda Pembeli ' . $uniq,
            'email'             => "buyer_{$uniq}@prenava.test",
            'password'          => bcrypt('password123'),
            'role'              => 'ibu_hamil',
            'category'          => 'Trimester 3',
            'is_active'         => true,
            'email_verified_at' => now(),
        ]);
    }

    public function test_shop_product_creation_and_relations(): void
    {
        $product = ShopProduct::create([
            'user_id'          => $this->seller->user_id,
            'product_name'     => 'Baju Hamil Katun Sejuk Preloved',
            'category'         => 'Pakaian Hamil',
            'description'      => 'Kondisi 95% bagus, bahan katun adem ukuran L',
            'price'            => 50000.00,
            'stock'            => 1,
            'shipping_methods' => 'COD_PMB,COD_POSYANDU',
            'status'           => 'ACTIVE',
            'photo'            => 'products/sample.jpg',
            'url'              => 'https://prenava.id',
            'average_rating'   => 0.00,
            'rating_count'     => 0,
        ]);

        $this->assertDatabaseHas('shop', [
            'product_id'   => $product->product_id,
            'product_name' => 'Baju Hamil Katun Sejuk Preloved',
        ]);

        $this->assertEquals(50000.00, (float)$product->price);
        $this->assertEquals($this->seller->user_id, $product->seller->user_id);
    }

    public function test_order_number_and_handshake_pin_helpers(): void
    {
        $orderNumber = ShopOrder::generateOrderNumber();
        $this->assertStringStartsWith('ORD-' . date('Ymd') . '-', $orderNumber);

        $pin = ShopOrder::generateHandshakePin();
        $this->assertEquals(4, strlen($pin));
        $this->assertMatchesRegularExpression('/^[0-9]{4}$/', $pin);

        $wdrNumber = WalletWithdrawal::generateWithdrawalNumber();
        $this->assertStringStartsWith('WDR-' . date('Ymd') . '-', $wdrNumber);
    }

    public function test_shop_order_and_payment_lifecycle(): void
    {
        $product = ShopProduct::create([
            'user_id'          => $this->seller->user_id,
            'product_name'     => 'Bantal Menyusui Cuddle Me',
            'category'         => 'Perlengkapan Ibu',
            'description'      => 'Bantal empuk untuk kenyamanan menyusui',
            'price'            => 75000.00,
            'stock'            => 1,
            'shipping_methods' => 'COD_PMB',
            'status'           => 'ACTIVE',
            'photo'            => 'products/bantal.jpg',
            'url'              => 'https://prenava.id',
        ]);

        $order = ShopOrder::create([
            'order_number'          => ShopOrder::generateOrderNumber(),
            'buyer_id'              => $this->buyer->user_id,
            'seller_id'             => $this->seller->user_id,
            'total_products_amount' => 75000.00,
            'platform_fee'          => 1500.00,
            'total_amount'          => 76500.00,
            'shipping_method'       => 'COD_PMB',
            'pickup_location'       => 'PMB Bidan Siti',
            'handshake_pin'         => ShopOrder::generateHandshakePin(),
            'status'                => ShopOrder::STATUS_PENDING_PAYMENT,
        ]);

        $item = ShopOrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $product->product_id,
            'product_name' => $product->product_name,
            'price'        => 75000.00,
            'quantity'     => 1,
            'subtotal'     => 75000.00,
        ]);

        $payment = ShopOrderPayment::create([
            'order_id'          => $order->id,
            'merchant_order_id' => $order->order_number,
            'payment_gateway'   => 'DUITKU',
            'payment_method'    => 'NQ',
            'amount'            => 76500.00,
            'status'            => ShopOrderPayment::STATUS_PENDING,
        ]);

        $this->assertDatabaseHas('shop_orders', ['id' => $order->id, 'total_amount' => '76500.00']);
        $this->assertDatabaseHas('shop_order_items', ['id' => $item->id, 'product_id' => $product->product_id]);
        $this->assertDatabaseHas('shop_order_payments', ['id' => $payment->id, 'merchant_order_id' => $order->order_number]);

        $this->assertEquals($order->id, $payment->order->id);
        $this->assertCount(1, $order->items);
    }

    public function test_wallet_escrow_and_withdrawal_logic(): void
    {
        $wallet = $this->sellerWallet;

        // 1. Initial balance
        $this->assertEquals(0, (float)$wallet->balance_pending);
        $this->assertEquals(0, (float)$wallet->balance_available);

        // 2. Buyer pays Rp 50.000 -> Hold in Escrow (balance_pending)
        $wallet->holdEscrow(50000.00);
        $wallet->refresh();
        $this->assertEquals(50000.00, (float)$wallet->balance_pending);
        $this->assertEquals(0.00, (float)$wallet->balance_available);

        // 3. Handshake PIN verified at PMB -> Release Escrow to Available Balance
        $wallet->releaseEscrow(50000.00);
        $wallet->refresh();
        $this->assertEquals(0.00, (float)$wallet->balance_pending);
        $this->assertEquals(50000.00, (float)$wallet->balance_available);

        // 4. Request withdrawal Rp 40.000 -> Available Balance becomes Rp 10.000
        $wallet->requestWithdrawal(40000.00);
        $wallet->refresh();
        $this->assertEquals(10000.00, (float)$wallet->balance_available);

        // 5. Withdrawal rejected by admin -> Refund withdrawal Rp 40.000
        $wallet->refundWithdrawal(40000.00);
        $wallet->refresh();
        $this->assertEquals(50000.00, (float)$wallet->balance_available);
    }

    public function test_wallet_insufficient_withdrawal_throws_exception(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->sellerWallet->requestWithdrawal(100000.00);
    }
}
