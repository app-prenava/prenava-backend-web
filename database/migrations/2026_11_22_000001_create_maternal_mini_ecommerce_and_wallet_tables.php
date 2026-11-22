<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Tambah kolom saldo aktif dan saldo pending di tabel wallets
        Schema::table('wallets', function (Blueprint $table) {
            if (!Schema::hasColumn('wallets', 'balance_available')) {
                $table->decimal('balance_available', 15, 2)->default(0)->after('wallet_dinkes');
            }
            if (!Schema::hasColumn('wallets', 'balance_pending')) {
                $table->decimal('balance_pending', 15, 2)->default(0)->after('balance_available');
            }
        });

        // 2. Tambah kolom stok, metode pengiriman, dan status pada tabel shop
        if (Schema::hasTable('shop')) {
            Schema::table('shop', function (Blueprint $table) {
                if (!Schema::hasColumn('shop', 'stock')) {
                    $table->unsignedInteger('stock')->default(1)->after('price');
                }
                if (!Schema::hasColumn('shop', 'shipping_methods')) {
                    $table->string('shipping_methods', 100)->default('COD_PMB,COD_POSYANDU')->after('stock');
                }
                if (!Schema::hasColumn('shop', 'status')) {
                    $table->string('status', 30)->default('ACTIVE')->after('shipping_methods');
                }
            });
        }

        // 3. Buat tabel shop_orders untuk transaksi pesanan
        if (!Schema::hasTable('shop_orders')) {
            Schema::create('shop_orders', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('order_number', 64)->unique();
                $table->unsignedBigInteger('buyer_id');
                $table->unsignedBigInteger('seller_id');
                $table->decimal('total_products_amount', 15, 2);
                $table->decimal('platform_fee', 15, 2)->default(1500.00);
                $table->decimal('total_amount', 15, 2);
                $table->string('shipping_method', 50)->default('COD_PMB');
                $table->string('pickup_location', 255)->nullable();
                $table->string('handshake_pin', 4)->nullable();
                $table->timestamp('handshake_verified_at')->nullable();
                $table->text('notes')->nullable();
                $table->string('status', 40)->default('PENDING_PAYMENT');
                $table->timestamps();

                $table->foreign('buyer_id')->references('user_id')->on('users')->onDelete('cascade');
                $table->foreign('seller_id')->references('user_id')->on('users')->onDelete('cascade');

                $table->index('buyer_id');
                $table->index('seller_id');
                $table->index('status');
                $table->index('order_number');
            });
        }

        // 4. Buat tabel shop_order_items untuk rincian item pesanan
        if (!Schema::hasTable('shop_order_items')) {
            Schema::create('shop_order_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('product_id');
                $table->string('product_name', 255);
                $table->decimal('price', 15, 2);
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('subtotal', 15, 2);
                $table->timestamps();

                $table->foreign('order_id')->references('id')->on('shop_orders')->onDelete('cascade');
                $table->index('order_id');
                $table->index('product_id');
            });
        }

        // 5. Buat tabel shop_order_payments untuk gateway Duitku
        if (!Schema::hasTable('shop_order_payments')) {
            Schema::create('shop_order_payments', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('order_id');
                $table->string('merchant_order_id', 100)->unique();
                $table->string('payment_gateway', 50)->default('DUITKU');
                $table->string('payment_method', 50)->nullable();
                $table->string('payment_reference', 100)->nullable();
                $table->text('qr_string')->nullable();
                $table->text('payment_url')->nullable();
                $table->string('va_number', 100)->nullable();
                $table->decimal('amount', 15, 2);
                $table->string('status', 40)->default('PENDING');
                $table->timestamp('paid_at')->nullable();
                $table->json('raw_response')->nullable();
                $table->timestamps();

                $table->foreign('order_id')->references('id')->on('shop_orders')->onDelete('cascade');
                $table->index('order_id');
                $table->index('merchant_order_id');
                $table->index('status');
            });
        }

        // 6. Buat tabel wallet_withdrawals untuk penarikan dana ke e-wallet / bank
        if (!Schema::hasTable('wallet_withdrawals')) {
            Schema::create('wallet_withdrawals', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('wallet_id');
                $table->string('withdrawal_number', 64)->unique();
                $table->decimal('amount', 15, 2);
                $table->decimal('fee', 15, 2)->default(2500.00);
                $table->decimal('net_amount', 15, 2);
                $table->string('payout_channel', 50);
                $table->string('account_number', 100);
                $table->string('account_name', 255);
                $table->string('proof_attachment', 255)->nullable();
                $table->text('admin_notes')->nullable();
                $table->string('status', 40)->default('PENDING');
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();

                $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
                $table->foreign('wallet_id')->references('wallets_id')->on('wallets')->onDelete('cascade');

                $table->index('user_id');
                $table->index('wallet_id');
                $table->index('status');
                $table->index('withdrawal_number');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wallet_withdrawals');
        Schema::dropIfExists('shop_order_payments');
        Schema::dropIfExists('shop_order_items');
        Schema::dropIfExists('shop_orders');

        if (Schema::hasTable('shop')) {
            Schema::table('shop', function (Blueprint $table) {
                if (Schema::hasColumn('shop', 'status')) {
                    $table->dropColumn('status');
                }
                if (Schema::hasColumn('shop', 'shipping_methods')) {
                    $table->dropColumn('shipping_methods');
                }
                if (Schema::hasColumn('shop', 'stock')) {
                    $table->dropColumn('stock');
                }
            });
        }

        if (Schema::hasTable('wallets')) {
            Schema::table('wallets', function (Blueprint $table) {
                if (Schema::hasColumn('wallets', 'balance_pending')) {
                    $table->dropColumn('balance_pending');
                }
                if (Schema::hasColumn('wallets', 'balance_available')) {
                    $table->dropColumn('balance_available');
                }
            });
        }
    }
};
