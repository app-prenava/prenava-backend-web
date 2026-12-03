<?php

namespace App\Console\Commands;

use App\Models\ShopOrder;
use App\Models\Wallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AutoCompleteDeliveredOrders extends Command
{
    protected $signature = 'prenava:auto-complete-delivered-orders {--hours=48 : Hours after delivered_at before auto-releasing escrow}';
    protected $description = 'Automatically complete DELIVERED national courier orders past 48 hours and release escrow funds to seller wallet';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours);

        $orders = ShopOrder::where('shipping_method', ShopOrder::SHIPPING_NATIONAL_COURIER)
            ->where('status', ShopOrder::STATUS_DELIVERED)
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '<=', $cutoff)
            ->get();

        $completedCount = 0;

        foreach ($orders as $order) {
            try {
                DB::beginTransaction();

                $lockedOrder = ShopOrder::where('id', $order->id)->lockForUpdate()->first();
                if (! $lockedOrder || $lockedOrder->status !== ShopOrder::STATUS_DELIVERED) {
                    DB::rollBack();
                    continue;
                }

                $lockedOrder->status = ShopOrder::STATUS_COMPLETED;
                $lockedOrder->handshake_verified_at = now();
                $lockedOrder->save();

                $sellerWallet = Wallet::firstOrCreate(
                    ['user_id' => $lockedOrder->seller_id],
                    [
                        'wallet_ad'         => 0,
                        'wallet_dinkes'     => 0,
                        'balance_available' => 0,
                        'balance_pending'   => 0,
                    ]
                );

                $payoutAmount = (float) $lockedOrder->total_products_amount;
                $sellerWallet->releaseEscrow($payoutAmount);

                DB::commit();
                $completedCount++;
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('AutoCompleteDeliveredOrders failed for order ' . $order->id . ': ' . $e->getMessage());
            }
        }

        $this->info("Auto-complete selesai: {$completedCount} pesanan diselesaikan dan dana escrow dicairkan.");
        return self::SUCCESS;
    }
}
