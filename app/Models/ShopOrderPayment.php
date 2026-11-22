<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopOrderPayment extends Model
{
    use HasFactory;

    protected $table = 'shop_order_payments';

    protected $fillable = [
        'order_id',
        'merchant_order_id',
        'payment_gateway',
        'payment_method',
        'payment_reference',
        'qr_string',
        'payment_url',
        'va_number',
        'amount',
        'status',
        'paid_at',
        'raw_response',
    ];

    protected $casts = [
        'amount'       => 'decimal:2',
        'paid_at'      => 'datetime',
        'raw_response' => 'array',
    ];

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_SUCCESS = 'SUCCESS';
    public const STATUS_FAILED  = 'FAILED';
    public const STATUS_EXPIRED = 'EXPIRED';

    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }
}
