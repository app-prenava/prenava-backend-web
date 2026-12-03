<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Models\User;
use App\Support\AuthToken;
use App\Helpers\ShopLog;

class ShopController extends Controller
{
    private const STORAGE_PREFIX = 'storage/';
    private const MSG_PHOTO_INVALID = 'File harus berupa foto';
    private const MSG_PRODUCT_NOT_FOUND = 'Produk tidak ditemukan.';

    protected function formatPrice(string $price): string
    {
        $clean = preg_replace('/\D/', '', $price);
        if ($clean === '') {
            return '0';
        }
        return number_format((int)$clean, 0, ',', '.');
    }

    public function getAll(Request $request)
    {
        AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin', 'bidan', 'dinkes']);

        $data = (int) $request->query('data', 30);
        $page = (int) $request->query('page', 1);

        if ($data < 1) {
            $data = 1;
        }
        if ($data > 100) {
            $data = 100;
        }
        if ($page < 1) {
            $page = 1;
        }

        $baseQuery = DB::table('shop')
            ->where(function ($q) {
                $q->where('shop.status', '!=', 'SOLD_OUT')
                  ->orWhereNull('shop.status');
            })
            ->where(function ($q) {
                $q->where('shop.stock', '>', 0)
                  ->orWhereNull('shop.stock');
            });

        if ($request->filled('category')) {
            $baseQuery->where('shop.category', $request->query('category'));
        }

        if ($request->filled('search')) {
            $search = '%' . $request->query('search') . '%';
            $baseQuery->where('shop.product_name', 'like', $search);
        }

        $total = (clone $baseQuery)->count();

        $result = $baseQuery
            ->leftJoin('users', 'shop.user_id', '=', 'users.user_id')
            ->select(
                'shop.product_id',
                'shop.user_id',
                'shop.product_name',
                'shop.category',
                'shop.description',
                'shop.price',
                'shop.stock',
                'shop.shipping_methods',
                'shop.status',
                'shop.photo',
                'shop.url',
                'shop.average_rating',
                'shop.rating_count',
                'shop.created_at',
                'shop.updated_at',
                'users.name as seller_name',
                'users.email as seller_email'
            )
            ->orderByDesc('shop.product_id')
            ->offset(($page - 1) * $data)
            ->limit($data)
            ->get()
            ->map(function ($item) {
                if (!empty($item->photo)) {
                    $item->photo = (str_starts_with($item->photo, 'http://') || str_starts_with($item->photo, 'https://'))
                        ? $item->photo
                        : url(self::STORAGE_PREFIX . ltrim($item->photo, '/'));
                }
                return $item;
            });

        return response()->json([
            'current_page' => $page,
            'per_page'     => $data,
            'total'        => $total,
            'last_page'    => (int) ceil($total / $data),
            'from'         => ($page - 1) * $data + 1,
            'to'           => ($page - 1) * $data + count($result),
            'data'         => $result
        ]);
    }

    public function getByUser(Request $request)
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $data = (int) $request->query('data', 30);
        $page = (int) $request->query('page', 1);

        if ($data < 1) {
            $data = 1;
        }
        if ($data > 100) {
            $data = 100;
        }
        if ($page < 1) {
            $page = 1;
        }

        $query = DB::table('shop')
            ->where('user_id', $uid)
            ->orderByDesc('product_id');

        $total = $query->count();
        $result = $query
            ->offset(($page - 1) * $data)
            ->limit($data)
            ->get()
            ->map(function ($item) {
                if (!empty($item->photo)) {
                    $item->photo = (str_starts_with($item->photo, 'http://') || str_starts_with($item->photo, 'https://'))
                        ? $item->photo
                        : url(self::STORAGE_PREFIX . ltrim($item->photo, '/'));
                }
                return $item;
            });

        return response()->json([
            'current_page' => $page,
            'per_page'     => $data,
            'total'        => $total,
            'last_page'    => (int) ceil($total / $data),
            'from'         => ($page - 1) * $data + 1,
            'to'           => ($page - 1) * $data + count($result),
            'data'         => $result,
        ]);
    }


    public function create(Request $request): JsonResponse
    {
        [$uid, $role] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        // Verifikasi Tingkat 2 (Opsi A: Wajib Terverifikasi Akun Google untuk Transaksi C2C)
        $user = User::find($uid);
        if (!$user || !$user->isGoogleVerified()) {
            return response()->json([
                'status'                       => 'error',
                'message'                      => 'Untuk keamanan komunitas ibu hamil, Anda harus menautkan akun dengan Google terlebih dahulu sebelum dapat menjual barang.',
                'requires_google_verification' => true,
            ], 403);
        }

        $messages = [
            'photo.image' => self::MSG_PHOTO_INVALID,
            'photo.mimes' => self::MSG_PHOTO_INVALID,
            'photo.max'   => 'Ukuran file melebihi batas upload, pastikan file dibawah 1MB',
            'url.url'     => 'Data URL belum benar, input dengan format lengkap',
        ];

        $v = Validator::make($request->all(), [
            'product_name'       => ['required', 'string', 'max:255'],
            'price'              => ['required', 'string', 'max:50'],
            'category'           => ['nullable', 'string', 'max:50'],
            'description'        => ['nullable', 'string'],
            'url'                => ['nullable', 'string', 'max:2048'],
            'photo'              => ['nullable'],
            'stock'              => ['nullable', 'integer', 'min:1'],
            'weight_gram'        => ['nullable', 'integer', 'min:50', 'max:50000'],
            'shipping_methods'   => ['nullable', 'string', 'max:100'],
            'origin_postal_code' => ['nullable', 'string', 'max:10'],
            'origin_area_id'     => ['nullable', 'string', 'max:100'],
        ], $messages);

        if ($v->fails()) {
            return response()->json(['status' => 'error', 'errors' => $v->errors()], 422);
        }

        $path = null;
        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('shop', 'public');
        } elseif ($request->filled('photo_url')) {
            $path = $request->input('photo_url');
        } elseif ($request->filled('photo') && is_string($request->input('photo'))) {
            $path = $request->input('photo');
        }

        $priceFormatted = $this->formatPrice($request->price);
        $stock = $request->filled('stock') ? (int) $request->stock : 1;
        $weightGram = $request->filled('weight_gram') ? (int) $request->weight_gram : 500;
        $shippingMethods = $request->filled('shipping_methods')
            ? trim((string) $request->shipping_methods)
            : 'COD_PMB,COD_POSYANDU,NATIONAL_COURIER';
        $originPostal = $request->filled('origin_postal_code')
            ? trim((string) $request->origin_postal_code)
            : ($user->userProfile?->postal_code ?? null);

        $product_id = DB::table('shop')->insertGetId([
            'user_id'            => $uid,
            'product_name'       => $request->product_name,
            'category'           => $request->category ?? 'Lainnya',
            'description'        => $request->description ?? null,
            'price'              => $priceFormatted,
            'stock'              => $stock,
            'weight_gram'        => $weightGram,
            'origin_postal_code' => $originPostal,
            'origin_area_id'     => $request->input('origin_area_id'),
            'shipping_methods'   => $shippingMethods,
            'status'             => 'ACTIVE',
            'url'                => $request->url ?? '',
            'photo'              => $path ?? 'shop/default.png',
            'average_rating'     => 0,
            'rating_count'       => 0,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        $photoUrl = $path ? (str_starts_with($path, 'http') ? $path : asset(self::STORAGE_PREFIX . $path)) : null;

        ShopLog::record('create', $uid, [
            'product_id'   => $product_id,
            'product_name' => $request->product_name,
            'category'     => $request->category ?? 'Lainnya',
            'description'  => $request->description ?? null,
            'price'        => $priceFormatted,
            'url'          => $request->url,
            'photo'        => $photoUrl,
        ], $role === 'admin');

        return response()->json([
            'status'  => 'success',
            'message' => 'Produk berhasil ditambahkan.',
            'data'    => [
                'product_id'   => $product_id,
                'product_name' => $request->product_name,
                'category'     => $request->category ?? 'Lainnya',
                'description'  => $request->description ?? null,
                'price'        => $priceFormatted,
                'url'          => $request->url,
                'photo'        => $photoUrl,
            ],
        ], 201);
    }


    public function update(Request $request, int $id): JsonResponse
    {
        [$uid, $role] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $query = DB::table('shop')->where('product_id', $id);
        if ($role !== 'admin') {
            $query->where('user_id', $uid);
        }
        $row = $query->first();

        if (! $row) {
            return response()->json(['status'=>'error','message'=>'Produk tidak ditemukan atau kamu tidak memiliki izin akses.'], 404);
        }

        $messages = [
            'photo.image' => self::MSG_PHOTO_INVALID,
            'photo.mimes' => self::MSG_PHOTO_INVALID,
            'photo.max'   => 'Ukuran file melebihi batas upload, pastikan file dibawah 1MB',
            'url.url'     => 'Data URL belum benar, input dengan format lengkap',
        ];

        $v = Validator::make($request->all(), [
            'product_name'       => ['sometimes', 'required', 'string', 'max:255'],
            'price'              => ['sometimes', 'required', 'string', 'max:50'],
            'category'           => ['sometimes', 'nullable', 'string', 'max:50'],
            'description'        => ['sometimes', 'nullable', 'string'],
            'url'                => ['sometimes', 'nullable', 'string', 'max:2048'],
            'photo'              => ['sometimes', 'nullable'],
            'stock'              => ['sometimes', 'nullable', 'integer', 'min:0'],
            'weight_gram'        => ['sometimes', 'nullable', 'integer', 'min:50', 'max:50000'],
            'shipping_methods'   => ['sometimes', 'nullable', 'string', 'max:100'],
            'origin_postal_code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'origin_area_id'     => ['sometimes', 'nullable', 'string', 'max:100'],
        ], $messages);

        if ($v->fails()) {
            return response()->json(['status' => 'error', 'errors' => $v->errors()], 422);
        }

        $update = [];
        if ($request->has('product_name')) {
            $update['product_name'] = $request->product_name;
        }
        if ($request->has('category')) {
            $update['category'] = $request->category;
        }
        if ($request->has('description')) {
            $update['description'] = $request->description;
        }
        if ($request->has('price')) {
            $update['price'] = $this->formatPrice($request->price);
        }
        if ($request->has('url')) {
            $update['url'] = $request->url;
        }
        if ($request->has('stock')) {
            $newStock = (int) $request->input('stock', 0);
            $update['stock'] = $newStock;
            $update['status'] = $newStock > 0 ? 'ACTIVE' : 'SOLD_OUT';
        }
        if ($request->has('weight_gram') && $request->filled('weight_gram')) {
            $update['weight_gram'] = (int) $request->input('weight_gram');
        }
        if ($request->has('shipping_methods') && $request->filled('shipping_methods')) {
            $update['shipping_methods'] = trim((string) $request->input('shipping_methods'));
        }
        if ($request->has('origin_postal_code')) {
            $update['origin_postal_code'] = $request->input('origin_postal_code');
        }
        if ($request->has('origin_area_id')) {
            $update['origin_area_id'] = $request->input('origin_area_id');
        }

        if ($request->hasFile('photo')) {
            $newPath = $request->file('photo')->store('shop', 'public');
            $update['photo'] = $newPath;

            if (!empty($row->photo) && !str_starts_with($row->photo, 'http') && Storage::disk('public')->exists($row->photo)) {
                Storage::disk('public')->delete($row->photo);
            }
        } elseif ($request->filled('photo_url')) {
            $update['photo'] = $request->input('photo_url');
        }

        $update['updated_at'] = now();

        DB::table('shop')->where('product_id', $id)->update($update);

        $merged = array_merge((array) $row, $update);
        $merged['photo'] = isset($update['photo'])
            ? (str_starts_with($update['photo'], 'http') ? $update['photo'] : asset(self::STORAGE_PREFIX . $update['photo']))
            : (str_starts_with($row->photo, 'http') ? $row->photo : asset(self::STORAGE_PREFIX . $row->photo));

        ShopLog::record('update', $uid, $merged, $role === 'admin');

        return response()->json([
            'status'  => 'success',
            'message' => 'Produk berhasil diperbarui.',
            'data'    => $merged,
        ], 200);
    }


    public function delete(Request $request, int $id): JsonResponse
    {
        [$uid, $role] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $row = DB::table('shop')->where('product_id', $id)->first();
        if (! $row) {
            return response()->json(['status'=>'error','message'=> self::MSG_PRODUCT_NOT_FOUND], 404);
        }

        if ($role === 'ibu_hamil' && (int) $row->user_id !== $uid) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: kamu tidak memiliki izin untuk menghapus produk ini.',
            ], 403);
        }

        if (!empty($row->photo) && Storage::disk('public')->exists($row->photo)) {
            Storage::disk('public')->delete($row->photo);
        }

        DB::table('shop')->where('product_id', $id)->delete();

        ShopLog::record(
            $role === 'admin' ? 'admin_delete' : 'delete',
            $uid,
            (array) $row,
            $role === 'admin'
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Produk berhasil dihapus.',
        ]);
    }

    public function getShopLogs(Request $request)
    {
        AuthToken::assertRoleFresh($request, 'admin');

        $data = (int) $request->query('data', 50);
        if ($data > 100) {
            $data = 100;
        }

        $page = (int) $request->query('page', 1);
        $offset = ($page - 1) * $data;

        $total = DB::table('shop_logs')->count();

        $logs = DB::table('shop_logs')
            ->orderByDesc('shop_logs_id')
            ->offset($offset)
            ->limit($data)
            ->get()
            ->map(function ($log) {
                $log->data_snapshot = $log->data_snapshot
                    ? json_decode($log->data_snapshot, true)
                    : null;

                $log->can_delete = !in_array($log->action, ['delete', 'admin_delete']);
                return $log;
            });

        return response()->json([
            'current_page' => $page,
            'per_page'     => $data,
            'total'        => $total,
            'last_page'    => ceil($total / $data),
            'from'         => $offset + 1,
            'to'           => $offset + count($logs),
            'data'         => $logs,
        ]);
    }

    public function getReviews(Request $request, int $id): JsonResponse
    {
        $product = DB::table('shop')->where('product_id', $id)->first();
        if (!$product) {
            return response()->json(['status' => 'error', 'message' => self::MSG_PRODUCT_NOT_FOUND], 404);
        }

        $reviews = DB::table('shop_reviews')
            ->leftJoin('users', 'shop_reviews.user_id', '=', 'users.user_id')
            ->where('shop_reviews.product_id', $id)
            ->select(
                'shop_reviews.id',
                'shop_reviews.user_id',
                'users.name as user_name',
                'shop_reviews.rating',
                'shop_reviews.comment',
                'shop_reviews.created_at',
                'shop_reviews.updated_at'
            )
            ->orderByDesc('shop_reviews.created_at')
            ->get();

        $avgRating = DB::table('shop_reviews')
            ->where('product_id', $id)
            ->avg('rating');

        return response()->json([
            'status' => 'success',
            'data' => [
                'product_id' => $id,
                'average_rating' => round($avgRating ?? 0, 1),
                'total_reviews' => count($reviews),
                'reviews' => $reviews,
            ],
        ]);
    }

    public function upsertReview(Request $request, int $id): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, 'ibu_hamil');

        $product = DB::table('shop')->where('product_id', $id)->first();
        if (!$product) {
            return response()->json(['status' => 'error', 'message' => self::MSG_PRODUCT_NOT_FOUND], 404);
        }

        $v = Validator::make($request->all(), [
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($v->fails()) {
            return response()->json(['status' => 'error', 'errors' => $v->errors()], 422);
        }

        $existing = DB::table('shop_reviews')
            ->where('product_id', $id)
            ->where('user_id', $uid)
            ->first();

        if ($existing) {
            DB::table('shop_reviews')
                ->where('id', $existing->id)
                ->update([
                    'rating' => $request->rating,
                    'comment' => $request->comment,
                    'updated_at' => now(),
                ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Review berhasil diperbarui.',
            ]);
        }

        $reviewId = DB::table('shop_reviews')->insertGetId([
            'product_id' => $id,
            'user_id' => $uid,
            'rating' => $request->rating,
            'comment' => $request->comment,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Review berhasil ditambahkan.',
            'data' => ['review_id' => $reviewId],
        ], 201);
    }

    public function deleteReview(Request $request, int $productId, int $reviewId): JsonResponse
    {
        [$uid, $role] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $review = DB::table('shop_reviews')
            ->where('id', $reviewId)
            ->where('product_id', $productId)
            ->first();

        if (!$review) {
            return response()->json(['status' => 'error', 'message' => 'Review tidak ditemukan.'], 404);
        }

        if ($role !== 'admin' && (int) $review->user_id !== $uid) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kamu tidak memiliki izin untuk menghapus review ini.',
            ], 403);
        }

        DB::table('shop_reviews')->where('id', $reviewId)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Review berhasil dihapus.',
        ]);
    }
}