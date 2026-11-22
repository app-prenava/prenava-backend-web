<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletWithdrawal extends Model
{
    use HasFactory;

    protected $table = 'wallet_withdrawals';

    protected $fillable = [
        'user_id',
        'wallet_id',
        'withdrawal_number',
        'amount',
        'fee',
        'net_amount',
        'payout_channel',
        'account_number',
        'account_name',
        'proof_attachment',
        'admin_notes',
        'status',
        'processed_at',
    ];

    protected $casts = [
        'amount'       => 'decimal:2',
        'fee'          => 'decimal:2',
        'net_amount'   => 'decimal:2',
        'processed_at' => 'datetime',
    ];

    public const STATUS_PENDING   = 'PENDING';
    public const STATUS_PROCESSED = 'PROCESSED';
    public const STATUS_REJECTED  = 'REJECTED';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_id', 'wallets_id');
    }

    /**
     * Generate unique withdrawal number: WDR-YYYYMMDD-XXXX
     */
    public static function generateWithdrawalNumber(): string
    {
        return 'WDR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    }
}
