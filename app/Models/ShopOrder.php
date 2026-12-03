<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ShopOrder extends Model
{
    use HasFactory;

    protected $table = 'shop_orders';

    protected $fillable = [
        'order_number',
        'buyer_id',
        'seller_id',
        'total_products_amount',
        'platform_fee',
        'shipping_cost',
        'total_amount',
        'shipping_method',
        'courier_code',
        'courier_service',
        'biteship_order_id',
        'tracking_number',
        'shipping_status',
        'shipping_history',
        'pickup_location',
        'recipient_name',
        'recipient_phone',
        'destination_address',
        'destination_postal_code',
        'handshake_pin',
        'handshake_verified_at',
        'shipped_at',
        'delivered_at',
        'notes',
        'status',
        'expires_at',
    ];

    protected $casts = [
        'total_products_amount' => 'decimal:2',
        'platform_fee'          => 'decimal:2',
        'shipping_cost'         => 'decimal:2',
        'total_amount'          => 'decimal:2',
        'shipping_history'      => 'array',
        'handshake_verified_at' => 'datetime',
        'shipped_at'            => 'datetime',
        'delivered_at'          => 'datetime',
        'expires_at'            => 'datetime',
    ];

    public const STATUS_PENDING_PAYMENT  = 'PENDING_PAYMENT';
    public const STATUS_PAID             = 'PAID';
    public const STATUS_READY_FOR_PICKUP = 'READY_FOR_PICKUP';
    public const STATUS_SHIPPED          = 'SHIPPED';
    public const STATUS_DELIVERED        = 'DELIVERED';
    public const STATUS_COMPLETED        = 'COMPLETED';
    public const STATUS_CANCELLED        = 'CANCELLED';
    public const STATUS_EXPIRED          = 'EXPIRED';

    public const SHIPPING_COD_PMB          = 'COD_PMB';
    public const SHIPPING_COD_POSYANDU     = 'COD_POSYANDU';
    public const SHIPPING_NATIONAL_COURIER = 'NATIONAL_COURIER';

    public function isNationalCourier(): bool
    {
        return $this->shipping_method === self::SHIPPING_NATIONAL_COURIER;
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED || 
            ($this->status === self::STATUS_PENDING_PAYMENT && $this->expires_at && $this->expires_at->isPast());
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id', 'user_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id', 'user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class, 'order_id');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(ShopOrderPayment::class, 'order_id');
    }

    /**
     * Generate unique order number: ORD-YYYYMMDD-XXXX
     */
    public static function generateOrderNumber(): string
    {
        return 'ORD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    }

    /**
     * Generate 4-digit PIN for COD Handshake meetup
     */
    public static function generateHandshakePin(): string
    {
        return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }
}
