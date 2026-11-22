<?php

namespace App\Services;

use App\Models\ShopOrder;
use App\Models\ShopOrderPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ShopOrderStockService
{
    /**
     * Lepaskan stok pesanan PENDING_PAYMENT yang telah melewati batas expires_at
     *
     * @param int|null $productId Jika diisi, hanya memeriksa pesanan untuk produk tertentu
     * @return int Jumlah pesanan yang berhasil dibatalkan dan stoknya dikembalikan
     */
    public static function releaseExpiredOrders(?int $productId = null): int
    {
        $query = ShopOrder::with(['items.product', 'payment'])
            ->where('status', ShopOrder::STATUS_PENDING_PAYMENT)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());

        if ($productId !== null) {
            $query->whereHas('items', function ($q) use ($productId) {
                $q->where('product_id', $productId);
            });
        }

        $expiredOrders = $query->get();
        $releasedCount = 0;

        foreach ($expiredOrders as $order) {
            try {
                DB::transaction(function () use ($order) {
                    $order->update(['status' => ShopOrder::STATUS_EXPIRED]);

                    if ($order->payment && $order->payment->status === ShopOrderPayment::STATUS_PENDING) {
                        $order->payment->update(['status' => 'EXPIRED']);
                    }

                    foreach ($order->items as $item) {
                        if ($item->product) {
                            $item->product->increment('stock', (int)$item->quantity);
                            if ($item->product->status === 'SOLD_OUT') {
                                $item->product->update(['status' => 'ACTIVE']);
                            }
                        }
                    }
                });

                $releasedCount++;
                Log::info("ShopOrderStockService: Released expired order #{$order->order_number} and restored stock.");
            } catch (\Throwable $e) {
                Log::error("ShopOrderStockService: Failed to release expired order #{$order->order_number}: " . $e->getMessage());
            }
        }

        return $releasedCount;
    }
}
