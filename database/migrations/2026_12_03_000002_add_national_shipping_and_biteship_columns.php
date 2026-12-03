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
        if (Schema::hasTable('shop')) {
            Schema::table('shop', function (Blueprint $table) {
                if (! Schema::hasColumn('shop', 'weight_gram')) {
                    $table->unsignedInteger('weight_gram')->default(500)->after('stock');
                }
                if (! Schema::hasColumn('shop', 'origin_postal_code')) {
                    $table->string('origin_postal_code', 10)->nullable()->after('weight_gram');
                }
                if (! Schema::hasColumn('shop', 'origin_area_id')) {
                    $table->string('origin_area_id', 100)->nullable()->after('origin_postal_code');
                }
            });
        }

        if (Schema::hasTable('user_profile')) {
            Schema::table('user_profile', function (Blueprint $table) {
                if (! Schema::hasColumn('user_profile', 'postal_code')) {
                    $table->string('postal_code', 10)->nullable();
                }
                if (! Schema::hasColumn('user_profile', 'biteship_area_id')) {
                    $table->string('biteship_area_id', 100)->nullable();
                }
            });
        }

        if (Schema::hasTable('shop_orders')) {
            Schema::table('shop_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('shop_orders', 'shipping_cost')) {
                    $table->decimal('shipping_cost', 12, 2)->default(0)->after('platform_fee');
                }
                if (! Schema::hasColumn('shop_orders', 'courier_code')) {
                    $table->string('courier_code', 30)->nullable()->after('shipping_method');
                }
                if (! Schema::hasColumn('shop_orders', 'courier_service')) {
                    $table->string('courier_service', 50)->nullable()->after('courier_code');
                }
                if (! Schema::hasColumn('shop_orders', 'biteship_order_id')) {
                    $table->string('biteship_order_id', 100)->nullable()->index('idx_shop_orders_biteship_id')->after('courier_service');
                }
                if (! Schema::hasColumn('shop_orders', 'tracking_number')) {
                    $table->string('tracking_number', 100)->nullable()->index('idx_shop_orders_tracking')->after('biteship_order_id');
                }
                if (! Schema::hasColumn('shop_orders', 'shipping_status')) {
                    $table->string('shipping_status', 40)->nullable()->after('tracking_number');
                }
                if (! Schema::hasColumn('shop_orders', 'shipping_history')) {
                    $table->json('shipping_history')->nullable()->after('shipping_status');
                }
                if (! Schema::hasColumn('shop_orders', 'recipient_name')) {
                    $table->string('recipient_name', 120)->nullable()->after('pickup_location');
                }
                if (! Schema::hasColumn('shop_orders', 'recipient_phone')) {
                    $table->string('recipient_phone', 25)->nullable()->after('recipient_name');
                }
                if (! Schema::hasColumn('shop_orders', 'destination_address')) {
                    $table->text('destination_address')->nullable()->after('recipient_phone');
                }
                if (! Schema::hasColumn('shop_orders', 'destination_postal_code')) {
                    $table->string('destination_postal_code', 10)->nullable()->after('destination_address');
                }
                if (! Schema::hasColumn('shop_orders', 'shipped_at')) {
                    $table->timestamp('shipped_at')->nullable()->after('handshake_verified_at');
                }
                if (! Schema::hasColumn('shop_orders', 'delivered_at')) {
                    $table->timestamp('delivered_at')->nullable()->after('shipped_at');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('shop_orders')) {
            Schema::table('shop_orders', function (Blueprint $table) {
                $cols = [
                    'shipping_cost', 'courier_code', 'courier_service',
                    'biteship_order_id', 'tracking_number', 'shipping_status',
                    'shipping_history', 'recipient_name', 'recipient_phone',
                    'destination_address', 'destination_postal_code',
                    'shipped_at', 'delivered_at',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('shop_orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('user_profile')) {
            Schema::table('user_profile', function (Blueprint $table) {
                foreach (['postal_code', 'biteship_area_id'] as $col) {
                    if (Schema::hasColumn('user_profile', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('shop')) {
            Schema::table('shop', function (Blueprint $table) {
                foreach (['weight_gram', 'origin_postal_code', 'origin_area_id'] as $col) {
                    if (Schema::hasColumn('shop', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
