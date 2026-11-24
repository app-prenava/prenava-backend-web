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
        Schema::table('shop', function (Blueprint $table) {
            // Make URL nullable since internal C2C shop does not require external links
            $table->string('url', 2048)->nullable()->change();

            // High-traffic performance indexes for high scale O(log N) searches
            $table->index(['category', 'product_id'], 'idx_shop_category_product');
            $table->index(['status', 'stock', 'product_id'], 'idx_shop_status_stock');
            $table->index('created_at', 'idx_shop_created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shop', function (Blueprint $table) {
            $table->dropIndex('idx_shop_category_product');
            $table->dropIndex('idx_shop_status_stock');
            $table->dropIndex('idx_shop_created_at');
            $table->string('url', 2048)->nullable(false)->change();
        });
    }
};
