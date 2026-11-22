<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\ShopProduct;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopOrderPayment;
use App\Models\Wallet;
use App\Models\User;
use App\Services\DuitkuService;
use App\Services\ShopOrderStockService;
use App\Support\AuthToken;
use Exception;

class ShopOrderController extends Controller
{
    protected DuitkuService $duitkuService;

    public function __construct(DuitkuService $duitkuService)
    {
        $this->duitkuService = $duitkuService;
    }

    /**
     * POST /api/v1/shop/orders/checkout
     * Checkout produk perlengkapan ibu hamil (C2C) dengan pembayaran QRIS Duitku
     */
    public function checkout(Request $request): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $validator = Validator::make($request->all(), [
            'product_id'      => 'required|integer|exists:shop,product_id',
            'quantity'        => 'required|integer|min:1|max:10',
            'shipping_method' => 'nullable|string|in:COD_PMB,COD_POSYANDU',
            'pickup_location' => 'nullable|string|max:255',
            'notes'           => 'nullable|string|max:1000',
            'payment_method'  => 'nullable|string|in:NQ,SP',
        ], [
            'product_id.required' => 'Produk wajib dipilih.',
            'product_id.exists'   => 'Produk tidak ditemukan.',
            'quantity.min'        => 'Jumlah minimal pembelian adalah 1.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $productId      = (int) $request->input('product_id');
        $quantity       = (int) $request->input('quantity', 1);
        $shippingMethod = $request->input('shipping_method', 'COD_PMB');
        $pickupLocation = $request->input('pickup_location', 'PMB / Posyandu Terdekat');
        $notes          = $request->input('notes');
        $paymentMethod  = $request->input('payment_method', 'SP');

        // 1. Anti-Hoarding Check: Maksimal 2 pesanan PENDING_PAYMENT yang masih aktif
        $activePendingCount = ShopOrder::where('buyer_id', $uid)
            ->where('status', ShopOrder::STATUS_PENDING_PAYMENT)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->count();

        if ($activePendingCount >= 2) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Anda memiliki 2 pesanan yang belum diselesaikan. Harap selesaikan pembayaran atau batalkan pesanan sebelumnya terlebih dahulu.',
            ], 400);
        }

        // 2. On-demand lazy release: lepaskan pesanan kedaluwarsa untuk produk ini jika ada
        ShopOrderStockService::releaseExpiredOrders($productId);

        $buyer = User::find($uid);
        if (!$buyer) {
            return response()->json(['status' => 'error', 'message' => 'Pengguna pembeli tidak ditemukan.'], 404);
        }

        // Verifikasi Tingkat 2 (Opsi A: Wajib Terverifikasi Akun Google untuk Transaksi C2C)
        if (!$buyer->isGoogleVerified()) {
            return response()->json([
                'status'                       => 'error',
                'message'                      => 'Untuk keamanan komunitas ibu hamil, Anda harus menautkan akun dengan Google terlebih dahulu sebelum dapat melakukan transaksi pembelian.',
                'requires_google_verification' => true,
            ], 403);
        }

        // 3. Pessimistic Lock & Atomic Stock Check di dalam Transaksi Database
        try {
            DB::beginTransaction();

            $product = ShopProduct::where('product_id', $productId)->lockForUpdate()->first();
            if (!$product) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Produk tidak ditemukan.'], 404);
            }

            // Cek anti fraud: tidak boleh membeli produk milik sendiri
            if ((int)$product->user_id === (int)$uid) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Anda tidak dapat membeli produk yang Anda pasang sendiri.'], 400);
            }

            if ($product->status !== 'ACTIVE' || (int)$product->stock <= 0) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Maaf, produk ini sedang tidak tersedia atau sudah habis terjual.'], 400);
            }

            if ((int)$product->stock < $quantity) {
                DB::rollBack();
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Stok produk tidak mencukupi (tersisa ' . $product->stock . ' unit). Sebagian stok mungkin sedang dalam proses pembayaran oleh pembeli lain.',
                ], 400);
            }

            // 4. Kalkulasi biaya
            $price = (float) $product->price;
            $totalProductsAmount = $price * $quantity;
            $platformFee = 1500.00;
            $totalAmount = $totalProductsAmount + $platformFee;

            $orderNumber = ShopOrder::generateOrderNumber();
            $handshakePin = ShopOrder::generateHandshakePin();

            // 5. Potong stok langsung untuk reservasi
            $product->decrement('stock', $quantity);
            if ((int)$product->stock <= 0) {
                $product->update(['status' => 'SOLD_OUT']);
            }

            // 6. Request invoice QRIS ke Duitku
            $buyerPhone = $buyer->userProfile->phone ?? '081234567890';
            $duitkuRes = $this->duitkuService->createInvoice(
                merchantOrderId: $orderNumber,
                paymentAmount: (int) $totalAmount,
                productDetails: $product->product_name . ' (' . $quantity . ' pcs)',
                customerName: $buyer->name ?? 'Bunda Prenava',
                customerEmail: $buyer->email ?? 'support@prenava.id',
                customerPhone: $buyerPhone,
                paymentMethod: $paymentMethod
            );

            if (!$duitkuRes['success']) {
                DB::rollBack();
                return response()->json([
                    'status'  => 'error',
                    'message' => $duitkuRes['message'] ?? 'Gagal membuat tagihan pembayaran.',
                ], 400);
            }

            $order = ShopOrder::create([
                'order_number'          => $orderNumber,
                'buyer_id'              => $uid,
                'seller_id'             => $product->user_id,
                'total_products_amount' => $totalProductsAmount,
                'platform_fee'          => $platformFee,
                'total_amount'          => $totalAmount,
                'shipping_method'       => $shippingMethod,
                'pickup_location'       => $pickupLocation,
                'handshake_pin'         => $handshakePin,
                'notes'                 => $notes,
                'status'                => ShopOrder::STATUS_PENDING_PAYMENT,
                'expires_at'            => now()->addMinutes(15),
            ]);

            $orderItem = ShopOrderItem::create([
                'order_id'     => $order->id,
                'product_id'   => $product->product_id,
                'product_name' => $product->product_name,
                'price'        => $price,
                'quantity'     => $quantity,
                'subtotal'     => $totalProductsAmount,
            ]);

            $payment = ShopOrderPayment::create([
                'order_id'          => $order->id,
                'merchant_order_id' => $orderNumber,
                'payment_gateway'   => 'DUITKU',
                'payment_method'    => $paymentMethod,
                'payment_reference' => $duitkuRes['reference'] ?? null,
                'qr_string'         => $duitkuRes['qr_string'] ?? null,
                'payment_url'       => $duitkuRes['payment_url'] ?? null,
                'va_number'         => $duitkuRes['va_number'] ?? null,
                'amount'            => $totalAmount,
                'status'            => ShopOrderPayment::STATUS_PENDING,
                'raw_response'      => $duitkuRes['raw_response'] ?? null,
            ]);

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Pesanan berhasil dibuat. Silakan lakukan pembayaran via QRIS.',
                'data'    => [
                    'order_id'              => $order->id,
                    'order_number'          => $order->order_number,
                    'total_products_amount' => $order->total_products_amount,
                    'platform_fee'          => $order->platform_fee,
                    'total_amount'          => $order->total_amount,
                    'shipping_method'       => $order->shipping_method,
                    'pickup_location'       => $order->pickup_location,
                    'handshake_pin'         => $order->handshake_pin,
                    'status'                => $order->status,
                    'expires_at'            => $order->expires_at ? $order->expires_at->toIso8601String() : null,
                    'payment'               => [
                        'merchant_order_id' => $payment->merchant_order_id,
                        'payment_method'    => $payment->payment_method,
                        'qr_string'         => $payment->qr_string,
                        'payment_url'       => $payment->payment_url,
                        'amount'            => $payment->amount,
                        'status'            => $payment->status,
                    ],
                    'product' => [
                        'id'    => $product->product_id,
                        'name'  => $product->product_name,
                        'photo' => $product->photo,
                        'qty'   => $quantity,
                    ],
                ],
            ], 201);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Terjadi kesalahan sistem saat menyimpan pesanan: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/v1/shop/orders/buyer
     * Daftar pesanan yang dibeli oleh user yang login
     */
    public function getBuyerOrders(Request $request): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $orders = ShopOrder::with(['items.product', 'payment', 'seller:user_id,name'])
            ->where('buyer_id', $uid)
            ->orderByDesc('id')
            ->paginate(15);

        return response()->json([
            'status' => 'success',
            'data'   => $orders,
        ]);
    }

    /**
     * GET /api/v1/shop/orders/seller
     * Daftar pesanan barang yang dijual oleh user yang login
     * PENTING: PIN Handshake disembunyikan agar seller tidak bisa input PIN sebelum serah terima!
     */
    public function getSellerOrders(Request $request): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $orders = ShopOrder::with(['items.product', 'payment', 'buyer:user_id,name'])
            ->where('seller_id', $uid)
            ->orderByDesc('id')
            ->paginate(15);

        // Sembunyikan PIN handshake dari response seller
        $orders->getCollection()->transform(function ($order) {
            $order->makeHidden(['handshake_pin']);
            return $order;
        });

        return response()->json([
            'status' => 'success',
            'data'   => $orders,
        ]);
    }

    /**
     * GET /api/v1/shop/orders/{id}
     * Rincian pesanan spesifik
     */
    public function getOrderDetail(Request $request, $id): JsonResponse
    {
        [$uid, $role] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $order = ShopOrder::with(['items.product', 'payment', 'buyer:user_id,name', 'seller:user_id,name'])
            ->where('id', $id)
            ->orWhere('order_number', $id)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        // Pastikan hanya buyer, seller, atau admin yang dapat melihat
        if ((int)$order->buyer_id !== (int)$uid && (int)$order->seller_id !== (int)$uid && $role !== 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Akses ditolak.'], 403);
        }

        // Jika yang melihat adalah seller dan order belum selesai, sembunyikan PIN
        if ((int)$order->seller_id === (int)$uid && $order->status !== ShopOrder::STATUS_COMPLETED && $role !== 'admin') {
            $order->makeHidden(['handshake_pin']);
        }

        return response()->json([
            'status' => 'success',
            'data'   => $order,
        ]);
    }

    /**
     * POST /api/v1/shop/orders/{id}/verify-handshake
     * Penjual memverifikasi PIN 4 digit yang ditunjukkan pembeli saat COD di PMB/Posyandu.
     * Setelah valid, pesanan COMPLETED dan dana escrow otomatis berpindah ke saldo aktif penjual.
     */
    public function verifyHandshakePin(Request $request, $id): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $validator = Validator::make($request->all(), [
            'pin' => 'required|string|size:4',
        ], [
            'pin.required' => 'PIN serah terima 4 digit wajib diisi.',
            'pin.size'     => 'PIN serah terima harus terdiri dari 4 digit.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $pinInput = trim((string) $request->input('pin'));

        $order = ShopOrder::where('id', $id)
            ->orWhere('order_number', $id)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        // Hanya penjual yang berhak memverifikasi PIN saat serah terima
        if ((int)$order->seller_id !== (int)$uid) {
            return response()->json(['status' => 'error', 'message' => 'Hanya penjual barang yang dapat memverifikasi PIN serah terima.'], 403);
        }

        if ($order->status === ShopOrder::STATUS_COMPLETED) {
            return response()->json(['status' => 'error', 'message' => 'Pesanan ini sudah selesai diverifikasi sebelumnya.'], 400);
        }

        if ($order->status !== ShopOrder::STATUS_READY_FOR_PICKUP && $order->status !== ShopOrder::STATUS_PAID) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Pesanan belum dapat diverifikasi karena status pesanan saat ini: ' . $order->status . '. Pembeli harus menyelesaikan pembayaran terlebih dahulu.',
            ], 400);
        }

        // Cek kecocokan PIN Handshake
        if ((string)$order->handshake_pin !== $pinInput) {
            return response()->json([
                'status'  => 'error',
                'message' => 'PIN Serah Terima salah. Silakan minta pembeli membuka aplikasi Prenava untuk melihat PIN 4 digit yang benar.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            // 1. Update status order menjadi COMPLETED
            $order->status = ShopOrder::STATUS_COMPLETED;
            $order->handshake_verified_at = now();
            $order->save();

            // 2. Rilis dana dari saldo pending ke saldo aktif di wallet penjual
            $sellerWallet = Wallet::firstOrCreate(
                ['user_id' => $order->seller_id],
                [
                    'wallet_ad'         => 0,
                    'wallet_dinkes'     => 0,
                    'balance_available' => 0,
                    'balance_pending'   => 0,
                ]
            );

            $payoutAmount = (float) $order->total_products_amount;
            $sellerWallet->releaseEscrow($payoutAmount);

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Serah terima barang berhasil diverifikasi. Dana penjualan Rp ' . number_format($payoutAmount, 0, ',', '.') . ' telah masuk ke saldo aktif Anda dan siap ditarik.',
                'data'    => [
                    'order_id'          => $order->id,
                    'order_number'      => $order->order_number,
                    'status'            => $order->status,
                    'released_amount'   => $payoutAmount,
                    'balance_available' => (float) $sellerWallet->balance_available,
                ],
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal menyelesaikan serah terima: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/v1/shop/orders/{id}/cancel
     * Pembeli membatalkan pesanan jika belum dibayar (PENDING_PAYMENT)
     */
    public function cancelOrder(Request $request, $id): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $order = ShopOrder::with('items.product')
            ->where('id', $id)
            ->orWhere('order_number', $id)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        if ((int)$order->buyer_id !== (int)$uid) {
            return response()->json(['status' => 'error', 'message' => 'Anda tidak memiliki hak membatalkan pesanan ini.'], 403);
        }

        if ($order->status !== ShopOrder::STATUS_PENDING_PAYMENT) {
            return response()->json(['status' => 'error', 'message' => 'Pesanan dengan status ' . $order->status . ' tidak dapat dibatalkan secara langsung.'], 400);
        }

        try {
            DB::beginTransaction();

            $order->status = ShopOrder::STATUS_CANCELLED;
            $order->save();

            // Kembalikan stok produk
            foreach ($order->items as $item) {
                if ($item->product) {
                    $item->product->increment('stock', $item->quantity);
                    if ($item->product->status === 'SOLD_OUT') {
                        $item->product->update(['status' => 'ACTIVE']);
                    }
                }
            }

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Pesanan berhasil dibatalkan dan stok produk telah dikembalikan.',
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal membatalkan pesanan: ' . $e->getMessage(),
            ], 500);
        }
    }
}
