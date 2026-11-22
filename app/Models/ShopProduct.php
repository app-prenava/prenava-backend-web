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
        'average_rating' => 'decimal:2',
        'rating_count'   => 'integer',
    ];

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
