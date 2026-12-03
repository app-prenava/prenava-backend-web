<?php

namespace App\Services;

use App\Models\ShopOrder;
use App\Models\ShopProduct;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BiteshipService
{
    protected string $baseUrl;
    protected string $apiKey;
    protected string $defaultCouriers;
    protected ?string $webhookSecret;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.biteship.base_url', 'https://api.biteship.com/v1'), '/');
        $this->apiKey = (string) config('services.biteship.api_key', '');
        $this->defaultCouriers = (string) config('services.biteship.default_couriers', 'jne,jnt,sicepat,anteraja,pos');
        $this->webhookSecret = config('services.biteship.webhook_secret');
    }

    public function isLiveConfigured(): bool
    {
        return ! empty($this->apiKey) && ! str_starts_with($this->apiKey, 'biteship_mock');
    }

    public function verifyWebhookSecret(?string $providedSecret): bool
    {
        if (empty($this->webhookSecret)) {
            return true;
        }
        return hash_equals((string) $this->webhookSecret, (string) $providedSecret);
    }

    /**
     * Pencarian area/kecamatan/kode pos melalui Biteship Maps API (dengan cache 24 jam)
     */
    public function searchAreas(string $query): array
    {
        $normalized = strtolower(trim($query));
        if (strlen($normalized) < 3) {
            return [];
        }

        $cacheKey = 'biteship:areas:' . md5($normalized);

        return Cache::remember($cacheKey, now()->addHours(24), function () use ($query) {
            if (! $this->isLiveConfigured()) {
                return $this->mockSearchAreas($query);
            }

            try {
                $response = Http::withHeaders([
                    'Authorization' => $this->apiKey,
                    'Accept'        => 'application/json',
                ])
                    ->timeout(10)
                    ->get("{$this->baseUrl}/maps/areas", [
                        'countries' => 'ID',
                        'input'     => $query,
                        'type'      => 'single',
                    ]);

                if ($response->successful()) {
                    $areas = $response->json('areas', []);
                    return array_map(function ($area) {
                        return [
                            'id'          => $area['id'] ?? null,
                            'name'        => $area['name'] ?? '',
                            'postal_code' => isset($area['postal_code']) ? (string) $area['postal_code'] : null,
                            'province'    => $area['administrative_division_level_1_name'] ?? null,
                            'city'        => $area['administrative_division_level_2_name'] ?? null,
                            'district'    => $area['administrative_division_level_3_name'] ?? null,
                        ];
                    }, $areas);
                }

                Log::warning('Biteship searchAreas non-200 response', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
            } catch (\Throwable $e) {
                Log::error('Biteship searchAreas error: ' . $e->getMessage());
            }

            return $this->mockSearchAreas($query);
        });
    }

    /**
     * Cek tarif ongkos kirim multi-kurir nasional (terurut dari harga termurah)
     */
    public function getRates(array $params): array
    {
        $originPostalCode = (int) ($params['origin_postal_code'] ?? 40132);
        $destinationPostalCode = (int) ($params['destination_postal_code'] ?? 10110);
        $couriers = $params['couriers'] ?? $this->defaultCouriers;
        $items = $params['items'] ?? [];

        if (! $this->isLiveConfigured()) {
            return $this->mockRates($originPostalCode, $destinationPostalCode, $items);
        }

        try {
            $payload = [
                'origin_postal_code'      => $originPostalCode,
                'destination_postal_code' => $destinationPostalCode,
                'couriers'                => $couriers,
                'items'                   => $items,
            ];

            if (! empty($params['origin_area_id'])) {
                $payload['origin_area_id'] = $params['origin_area_id'];
            }
            if (! empty($params['destination_area_id'])) {
                $payload['destination_area_id'] = $params['destination_area_id'];
            }

            $response = Http::withHeaders([
                'Authorization' => $this->apiKey,
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
            ])
                ->timeout(12)
                ->post("{$this->baseUrl}/rates/couriers", $payload);

            if ($response->successful()) {
                $pricing = $response->json('pricing', []);
                $formatted = array_map(function ($rate) {
                    return [
                        'courier_code'         => $rate['courier_code'] ?? '',
                        'courier_name'         => $rate['courier_name'] ?? strtoupper((string) ($rate['courier_code'] ?? '')),
                        'courier_service_code' => $rate['courier_service_code'] ?? '',
                        'courier_service_name' => $rate['courier_service_name'] ?? '',
                        'description'          => $rate['description'] ?? '',
                        'duration'             => $rate['duration'] ?? '2 - 4 hari',
                        'price'                => (int) ($rate['price'] ?? 0),
                    ];
                }, $pricing);

                usort($formatted, fn ($a, $b) => $a['price'] <=> $b['price']);
                return $formatted;
            }

            Log::warning('Biteship getRates non-200 response', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Biteship getRates error: ' . $e->getMessage());
        }

        return $this->mockRates($originPostalCode, $destinationPostalCode, $items);
    }

    /**
     * Membuat order pengiriman & booking pickup di Biteship untuk memperoleh nomor resi resmi
     */
    public function createOrder(ShopOrder $order, ?ShopProduct $product = null): array
    {
        $seller = $order->seller;
        $sellerProfile = $seller?->userProfile;
        $originPostal = (int) ($product?->origin_postal_code ?: $sellerProfile?->postal_code ?: 40132);
        $destPostal = (int) ($order->destination_postal_code ?: 10110);

        $items = [];
        foreach ($order->items as $item) {
            $weightGram = (int) ($item->product?->weight_gram ?? $product?->weight_gram ?? 500);
            $items[] = [
                'name'        => $item->product_name,
                'description' => 'Produk Maternal Prenava',
                'value'       => (int) $item->price,
                'weight'      => max(50, $weightGram),
                'quantity'    => (int) $item->quantity,
            ];
        }

        if (! $this->isLiveConfigured()) {
            $mockOrderId = 'BSHP-SBX-' . strtoupper(substr(md5($order->order_number . microtime()), 0, 10));
            $mockWaybill = strtoupper((string) ($order->courier_code ?: 'JNE')) . '-' . date('Ymd') . '-' . random_int(100000, 999999);

            return [
                'success'           => true,
                'biteship_order_id' => $mockOrderId,
                'tracking_number'   => $mockWaybill,
                'shipping_status'   => 'confirmed',
                'is_sandbox_mock'   => true,
                'history'           => [
                    [
                        'status'     => 'confirmed',
                        'note'       => 'Pesanan pengiriman berhasil dibuat dan menunggu penjemputan kurir (Biteship Sandbox).',
                        'updated_at' => now()->toIso8601String(),
                    ],
                ],
            ];
        }

        try {
            $payload = [
                'shipper_contact_name'        => $seller?->name ?? 'Penjual Prenava',
                'shipper_contact_phone'       => $sellerProfile?->no_telepon ?? '081234567890',
                'shipper_contact_email'       => $seller?->email ?? 'seller@prenava.id',
                'shipper_organization'        => 'Prenava Maternal Marketplace',
                'origin_contact_name'         => $seller?->name ?? 'Penjual Prenava',
                'origin_contact_phone'        => $sellerProfile?->no_telepon ?? '081234567890',
                'origin_address'              => $sellerProfile?->alamat ?? 'Alamat Penjual Prenava',
                'origin_postal_code'          => $originPostal,
                'destination_contact_name'    => $order->recipient_name ?: ($order->buyer?->name ?? 'Pembeli Prenava'),
                'destination_contact_phone'   => $order->recipient_phone ?: '081234567890',
                'destination_contact_email'   => $order->buyer?->email ?? 'buyer@prenava.id',
                'destination_address'         => $order->destination_address ?: 'Alamat Pembeli Prenava',
                'destination_postal_code'     => $destPostal,
                'courier_company'             => $order->courier_code ?: 'jne',
                'courier_type'                => $order->courier_service ?: 'reg',
                'delivery_type'               => 'now',
                'order_note'                  => $order->notes ?: ('Order ' . $order->order_number),
                'items'                       => $items,
            ];

            $response = Http::withHeaders([
                'Authorization' => $this->apiKey,
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
            ])
                ->timeout(15)
                ->post("{$this->baseUrl}/orders", $payload);

            if ($response->successful()) {
                $data = $response->json();
                $courier = $data['courier'] ?? [];

                return [
                    'success'           => true,
                    'biteship_order_id' => $data['id'] ?? null,
                    'tracking_number'   => $courier['waybill_id'] ?? ($data['id'] ?? null),
                    'shipping_status'   => $data['status'] ?? 'confirmed',
                    'is_sandbox_mock'   => false,
                    'history'           => [
                        [
                            'status'     => $data['status'] ?? 'confirmed',
                            'note'       => 'Order pengiriman diterbitkan melalui Biteship.',
                            'updated_at' => now()->toIso8601String(),
                        ],
                    ],
                ];
            }

            Log::error('Biteship createOrder failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return [
                'success' => false,
                'message' => $response->json('error') ?? 'Gagal membuat pesanan kurir pada Biteship.',
            ];
        } catch (\Throwable $e) {
            Log::error('Biteship createOrder exception: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Koneksi ke layanan kurir Biteship gagal: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Mengambil status pelacakan terkini dari Biteship (fallback jika webhook tertunda)
     */
    public function getTracking(string $biteshipOrderId): ?array
    {
        if (! $this->isLiveConfigured() || str_starts_with($biteshipOrderId, 'BSHP-SBX-')) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => $this->apiKey,
                'Accept'        => 'application/json',
            ])
                ->timeout(10)
                ->get("{$this->baseUrl}/orders/{$biteshipOrderId}");

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'shipping_status' => $data['status'] ?? null,
                    'tracking_number' => $data['courier']['waybill_id'] ?? null,
                    'history'         => $data['courier']['history'] ?? [],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('Biteship getTracking error: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Fallback data area nasional untuk mode sandbox/offline
     */
    private function mockSearchAreas(string $query): array
    {
        $catalog = [
            ['id' => 'IDNP6IDNC22IDND207IDZ40132', 'name' => 'Coblong, Kota Bandung, Jawa Barat. 40132', 'postal_code' => '40132', 'province' => 'Jawa Barat', 'city' => 'Kota Bandung', 'district' => 'Coblong'],
            ['id' => 'IDNP6IDNC22IDND215IDZ40154', 'name' => 'Sukasari, Kota Bandung, Jawa Barat. 40154', 'postal_code' => '40154', 'province' => 'Jawa Barat', 'city' => 'Kota Bandung', 'district' => 'Sukasari'],
            ['id' => 'IDNP6IDNC147IDND831IDZ10110', 'name' => 'Gambir, Jakarta Pusat, DKI Jakarta. 10110', 'postal_code' => '10110', 'province' => 'DKI Jakarta', 'city' => 'Jakarta Pusat', 'district' => 'Gambir'],
            ['id' => 'IDNP6IDNC148IDND842IDZ12190', 'name' => 'Kebayoran Baru, Jakarta Selatan, DKI Jakarta. 12190', 'postal_code' => '12190', 'province' => 'DKI Jakarta', 'city' => 'Jakarta Selatan', 'district' => 'Kebayoran Baru'],
            ['id' => 'IDNP11IDNC444IDND5230IDZ60261', 'name' => 'Tegalsari, Kota Surabaya, Jawa Timur. 60261', 'postal_code' => '60261', 'province' => 'Jawa Timur', 'city' => 'Kota Surabaya', 'district' => 'Tegalsari'],
            ['id' => 'IDNP10IDNC399IDND4651IDZ50132', 'name' => 'Semarang Tengah, Kota Semarang, Jawa Tengah. 50132', 'postal_code' => '50132', 'province' => 'Jawa Tengah', 'city' => 'Kota Semarang', 'district' => 'Semarang Tengah'],
            ['id' => 'IDNP5IDNC501IDND6120IDZ55281', 'name' => 'Depok, Sleman, DI Yogyakarta. 55281', 'postal_code' => '55281', 'province' => 'DI Yogyakarta', 'city' => 'Sleman', 'district' => 'Depok'],
            ['id' => 'IDNP2IDNC278IDND3110IDZ20111', 'name' => 'Medan Kota, Kota Medan, Sumatera Utara. 20111', 'postal_code' => '20111', 'province' => 'Sumatera Utara', 'city' => 'Kota Medan', 'district' => 'Medan Kota'],
            ['id' => 'IDNP27IDNC254IDND2910IDZ90111', 'name' => 'Ujung Pandang, Kota Makassar, Sulawesi Selatan. 90111', 'postal_code' => '90111', 'province' => 'Sulawesi Selatan', 'city' => 'Kota Makassar', 'district' => 'Ujung Pandang'],
        ];

        $q = strtolower(trim($query));
        $filtered = array_values(array_filter($catalog, fn ($a) => str_contains(strtolower($a['name']), $q)));

        return ! empty($filtered) ? $filtered : array_slice($catalog, 0, 5);
    }

    /**
     * Fallback kalkulasi ongkir realistis berdasarkan berat & perbedaan kode pos untuk sandbox/offline
     */
    private function mockRates(int $originPostal, int $destPostal, array $items): array
    {
        $totalWeightGram = 0;
        foreach ($items as $item) {
            $totalWeightGram += ((int) ($item['weight'] ?? 500)) * ((int) ($item['quantity'] ?? 1));
        }
        $kg = max(1, (int) ceil($totalWeightGram / 1000));

        $originPrefix = (int) floor($originPostal / 10000);
        $destPrefix = (int) floor($destPostal / 10000);
        $zoneMultiplier = ($originPrefix === $destPrefix) ? 1.0 : (abs($originPrefix - $destPrefix) <= 2 ? 1.6 : 2.4);

        $rates = [
            [
                'courier_code'         => 'sicepat',
                'courier_name'         => 'SiCepat',
                'courier_service_code' => 'halu',
                'courier_service_name' => 'HALU (Harga Mulai Lima Ribu)',
                'description'          => 'Ekonomi nasional',
                'duration'             => '2 - 4 hari',
                'price'                => (int) (round((10000 * $zoneMultiplier * $kg) / 1000) * 1000),
            ],
            [
                'courier_code'         => 'jne',
                'courier_name'         => 'JNE',
                'courier_service_code' => 'reg',
                'courier_service_name' => 'Layanan Reguler (REG)',
                'description'          => 'Pengiriman reguler seluruh Indonesia',
                'duration'             => '2 - 3 hari',
                'price'                => (int) (round((12000 * $zoneMultiplier * $kg) / 1000) * 1000),
            ],
            [
                'courier_code'         => 'jnt',
                'courier_name'         => 'J&T Express',
                'courier_service_code' => 'ez',
                'courier_service_name' => 'EZ Reguler',
                'description'          => 'Pengiriman reguler J&T',
                'duration'             => '2 - 3 hari',
                'price'                => (int) (round((13000 * $zoneMultiplier * $kg) / 1000) * 1000),
            ],
            [
                'courier_code'         => 'anteraja',
                'courier_name'         => 'AnterAja',
                'courier_service_code' => 'reg',
                'courier_service_name' => 'Regular',
                'description'          => 'Pengiriman standar nasional',
                'duration'             => '2 - 4 hari',
                'price'                => (int) (round((11000 * $zoneMultiplier * $kg) / 1000) * 1000),
            ],
            [
                'courier_code'         => 'jne',
                'courier_name'         => 'JNE',
                'courier_service_code' => 'yes',
                'courier_service_name' => 'Yakin Esok Sampai (YES)',
                'description'          => 'Pengiriman kilat 1 hari sampai',
                'duration'             => '1 - 1 hari',
                'price'                => (int) (round((22000 * $zoneMultiplier * $kg) / 1000) * 1000),
            ],
        ];

        usort($rates, fn ($a, $b) => $a['price'] <=> $b['price']);
        return $rates;
    }
}
