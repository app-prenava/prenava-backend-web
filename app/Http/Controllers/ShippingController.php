<?php

namespace App\Http\Controllers;

use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Services\BiteshipService;
use App\Support\AuthToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ShippingController extends Controller
{
    protected BiteshipService $biteshipService;

    public function __construct(BiteshipService $biteshipService)
    {
        $this->biteshipService = $biteshipService;
    }

    /**
     * GET /api/v1/shipping/areas?q={keyword}
     * Pencarian kecamatan / kota / kode pos nasional via Biteship Maps API
     */
    public function searchAreas(Request $request): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin', 'bidan']);

        $query = trim((string) $request->query('q', ''));
        if (strlen($query) < 3) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Masukkan minimal 3 karakter untuk mencari kecamatan atau kode pos.',
            ], 422);
        }

        $areas = $this->biteshipService->searchAreas($query);

        return response()->json([
            'status' => 'success',
            'data'   => $areas,
        ]);
    }

    /**
     * POST /api/v1/shipping/rates
     * Cek tarif ongkos kirim multi-kurir nasional berdasarkan berat produk & kode pos
     */
    public function getRates(Request $request): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $validator = Validator::make($request->all(), [
            'product_id'              => 'required|integer|exists:shop,product_id',
            'quantity'                => 'required|integer|min:1|max:10',
            'destination_postal_code' => 'required|string|min:5|max:10',
            'destination_area_id'     => 'nullable|string|max:100',
            'couriers'                => 'nullable|string|max:150',
        ], [
            'destination_postal_code.required' => 'Kode pos tujuan pengiriman wajib diisi.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $product = ShopProduct::with('user.userProfile')
            ->where('product_id', (int) $request->input('product_id'))
            ->first();

        if (! $product) {
            return response()->json(['status' => 'error', 'message' => 'Produk tidak ditemukan.'], 404);
        }

        $quantity = (int) $request->input('quantity', 1);
        $weightGram = max(50, (int) ($product->weight_gram ?: 500));
        $originPostal = $product->origin_postal_code
            ?: ($product->user?->userProfile?->postal_code ?: '40132');

        $rates = $this->biteshipService->getRates([
            'origin_postal_code'      => $originPostal,
            'origin_area_id'          => $product->origin_area_id,
            'destination_postal_code' => trim((string) $request->input('destination_postal_code')),
            'destination_area_id'     => $request->input('destination_area_id'),
            'couriers'                => $request->input('couriers'),
            'items'                   => [
                [
                    'name'        => $product->product_name,
                    'description' => 'Produk Maternal Prenava',
                    'value'       => (int) $product->getNumericPrice(),
                    'weight'      => $weightGram,
                    'quantity'    => $quantity,
                ],
            ],
        ]);

        return response()->json([
            'status' => 'success',
            'meta'   => [
                'origin_postal_code'      => (string) $originPostal,
                'destination_postal_code' => trim((string) $request->input('destination_postal_code')),
                'total_weight_gram'       => $weightGram * $quantity,
                'is_sandbox'              => ! $this->biteshipService->isLiveConfigured(),
            ],
            'data'   => $rates,
        ]);
    }

    /**
     * POST /api/v1/webhooks/biteship
     * Menerima pembaruan status pengiriman & nomor resi otomatis dari Biteship
     */
    public function handleBiteshipWebhook(Request $request): JsonResponse
    {
        $providedSecret = $request->header('X-Biteship-Secret')
            ?? $request->header('Authorization')
            ?? $request->query('secret');

        if (! $this->biteshipService->verifyWebhookSecret($providedSecret)) {
            Log::warning('Biteship webhook rejected: invalid secret');
            return response()->json(['status' => 'error', 'message' => 'Unauthorized webhook'], 403);
        }

        $payload = $request->all();
        Log::info('Biteship webhook incoming', $payload);

        $biteshipOrderId = (string) ($payload['order_id'] ?? $payload['id'] ?? '');
        $waybillId = (string) ($payload['courier_waybill_id'] ?? $payload['waybill_id'] ?? '');
        $status = strtolower(trim((string) ($payload['status'] ?? '')));

        if ($biteshipOrderId === '' && $waybillId === '') {
            // Biteship webhook installation verification ping
            return response()->json(['status' => 'ok', 'message' => 'Webhook active'], 200);
        }

        $order = ShopOrder::where(function ($q) use ($biteshipOrderId, $waybillId) {
            if ($biteshipOrderId !== '') {
                $q->where('biteship_order_id', $biteshipOrderId);
            }
            if ($waybillId !== '') {
                $q->orWhere('tracking_number', $waybillId);
            }
        })->first();

        if (! $order) {
            Log::warning('Biteship webhook: order not found', [
                'order_id'   => $biteshipOrderId,
                'waybill_id' => $waybillId,
            ]);
            return response()->json(['status' => 'ignored', 'message' => 'Order not found'], 200);
        }

        $history = is_array($order->shipping_history) ? $order->shipping_history : [];
        $history[] = [
            'status'     => $status ?: $order->shipping_status,
            'note'       => (string) ($payload['note'] ?? $payload['courier_tracking_id'] ?? ('Status kurir diperbarui: ' . $status)),
            'updated_at' => (string) ($payload['updated_at'] ?? now()->toIso8601String()),
        ];

        if ($waybillId !== '') {
            $order->tracking_number = $waybillId;
        }
        if ($status !== '') {
            $order->shipping_status = $status;
        }
        $order->shipping_history = $history;

        if ($status === 'delivered' && $order->status !== ShopOrder::STATUS_COMPLETED) {
            $order->status = ShopOrder::STATUS_DELIVERED;
            if (! $order->delivered_at) {
                $order->delivered_at = now();
            }
        } elseif (in_array($status, ['picked', 'picking_up', 'dropping_off', 'allocated', 'confirmed'], true)) {
            if ($order->status === ShopOrder::STATUS_PAID) {
                $order->status = ShopOrder::STATUS_SHIPPED;
                if (! $order->shipped_at) {
                    $order->shipped_at = now();
                }
            }
        }

        $order->save();

        return response()->json([
            'status'  => 'ok',
            'message' => 'Webhook processed',
        ], 200);
    }
}
