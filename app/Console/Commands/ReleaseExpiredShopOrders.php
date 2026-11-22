<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\ShopOrderStockService;

class ReleaseExpiredShopOrders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shop:release-expired-orders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Batalkan pesanan belanja maternal yang melewati batas waktu pembayaran 15 menit dan kembalikan stoknya ke produk.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Memulai pengecekan pesanan belanja maternal yang kedaluwarsa...');

        $released = ShopOrderStockService::releaseExpiredOrders();

        if ($released > 0) {
            $this->info("Berhasil membatalkan {$released} pesanan kedaluwarsa dan mengembalikan stok barang.");
        } else {
            $this->line('Tidak ada pesanan kedaluwarsa yang ditemukan.');
        }

        return Command::SUCCESS;
    }
}
