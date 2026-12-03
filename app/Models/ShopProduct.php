<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShopProduct extends Model
{
    use HasFactory;

    protected $table = 'shop';
    protected $primaryKey = 'product_id';

    protected $fillable = [
        'user_id',
        'product_name',
        'category',
        'description',
        'price',
        'stock',
        'weight_gram',
        'origin_postal_code',
        'origin_area_id',
        'shipping_methods',
        'status',
        'photo',
        'url',
        'average_rating',
        'rating_count',
    ];

    protected $casts = [
        'price'          => 'decimal:2',
        'stock'          => 'integer',
        'weight_gram'    => 'integer',
        'average_rating' => 'decimal:2',
        'rating_count'   => 'integer',
    ];

    public const STATUS_ACTIVE   = 'ACTIVE';
    public const STATUS_SOLD_OUT = 'SOLD_OUT';
    public const STATUS_INACTIVE = 'INACTIVE';

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && (int)$this->stock > 0;
    }

    public function isSoldOut(): bool
    {
        return $this->status === self::STATUS_SOLD_OUT || (int)$this->stock <= 0;
    }

    /**
     * Parse price safely whether stored as numeric ("200000", "200000.00")
     * or Indonesian thousand-formatted string ("200.000", "1.250.000").
     */
    public function getNumericPrice(): float
    {
        $raw = trim((string) $this->getRawOriginal('price'));
        if ($raw === '') {
            return (float) $this->price;
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $raw)) {
            return (float) str_replace('.', '', $raw);
        }
        return (float) preg_replace('/[^0-9.]/', '', $raw);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ShopReview::class, 'product_id', 'product_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class, 'product_id', 'product_id');
    }
}
