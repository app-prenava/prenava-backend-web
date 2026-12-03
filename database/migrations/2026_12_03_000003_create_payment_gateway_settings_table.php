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
        if (! Schema::hasTable('payment_gateway_settings')) {
            Schema::create('payment_gateway_settings', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 30)->unique();
                $table->boolean('is_active')->default(false);
                $table->string('environment', 20)->default('sandbox');
                $table->string('merchant_id', 100)->nullable();
                $table->string('client_key', 255)->nullable();
                $table->text('server_key_encrypted')->nullable();
                $table->json('enabled_channels')->nullable();
                $table->decimal('platform_fee', 10, 2)->default(1500.00);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('shop_order_payments') && ! Schema::hasIndex('shop_order_payments', 'idx_shop_payments_gateway_status')) {
            Schema::table('shop_order_payments', function (Blueprint $table) {
                $table->index(['payment_gateway', 'status'], 'idx_shop_payments_gateway_status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('shop_order_payments') && Schema::hasIndex('shop_order_payments', 'idx_shop_payments_gateway_status')) {
            Schema::table('shop_order_payments', function (Blueprint $table) {
                $table->dropIndex('idx_shop_payments_gateway_status');
            });
        }

        Schema::dropIfExists('payment_gateway_settings');
    }
};
