<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Wallet extends Model
{
    use HasFactory;

    protected $table = 'wallets';
    protected $primaryKey = 'wallets_id';

    protected $fillable = [
        'user_id',
        'wallet_ad',
        'wallet_dinkes',
        'balance_available',
        'balance_pending',
    ];

    protected $casts = [
        'wallet_ad'         => 'decimal:2',
        'wallet_dinkes'     => 'decimal:2',
        'balance_available' => 'decimal:2',
        'balance_pending'   => 'decimal:2',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'wallets_id', 'wallets_id');
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(WalletWithdrawal::class, 'wallet_id', 'wallets_id');
    }

    /**
     * Credit Dinkes wallet (reward kepatuhan maternal)
     */
    public function creditDinkes(float $amount, string $status = 'success'): WalletTransaction
    {
        $this->wallet_dinkes += $amount;
        $this->save();

        return $this->transactions()->create([
            'sof'        => 'dinkes',
            'amount'     => $amount,
            'trx_action' => 'kredit',
            'status'     => $status,
        ]);
    }

    /**
     * Debit Dinkes wallet (penukaran diskon / voucher klinik bidan)
     */
    public function debitDinkes(float $amount, string $status = 'success'): ?WalletTransaction
    {
        if ($this->wallet_dinkes < $amount) {
            return null;
        }

        $this->wallet_dinkes -= $amount;
        $this->save();

        return $this->transactions()->create([
            'sof'        => 'dinkes',
            'amount'     => $amount,
            'trx_action' => 'debit',
            'status'     => $status,
        ]);
    }

    /**
     * Credit Ad wallet
     */
    public function creditAd(float $amount, string $status = 'success'): WalletTransaction
    {
        $this->wallet_ad += $amount;
        $this->save();

        return $this->transactions()->create([
            'sof'        => 'ad',
            'amount'     => $amount,
            'trx_action' => 'kredit',
            'status'     => $status,
        ]);
    }

    /**
     * Tahan dana ke escrow (balance_pending) saat pembeli berhasil bayar via QRIS Duitku
     */
    public function holdEscrow(float $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal hold escrow harus lebih besar dari 0.');
        }

        $this->balance_pending = (float)$this->balance_pending + $amount;
        $this->save();
    }

    /**
     * Rilis dana dari escrow (balance_pending) ke saldo aktif (balance_available)
     * saat verifikasi PIN Handshake COD selesai di PMB/Posyandu.
     */
    public function releaseEscrow(float $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal rilis escrow harus lebih besar dari 0.');
        }

        $pending = (float)$this->balance_pending;
        if ($pending < $amount) {
            // Toleransi floating point jika selisih sangat kecil (< 0.01)
            if (($pending + 0.01) >= $amount) {
                $amount = $pending;
            } else {
                throw new InvalidArgumentException('Saldo pending tidak mencukupi untuk dirilis.');
            }
        }

        $this->balance_pending = max(0, $pending - $amount);
        $this->balance_available = (float)$this->balance_available + $amount;
        $this->save();

        $this->transactions()->create([
            'sof'        => 'escrow_release',
            'amount'     => $amount,
            'trx_action' => 'kredit',
            'status'     => 'success',
        ]);
    }

    /**
     * Batalkan escrow dan kurangi saldo pending (misal order kedaluwarsa atau dibatalkan)
     */
    public function refundEscrow(float $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal refund escrow harus lebih besar dari 0.');
        }

        $pending = (float)$this->balance_pending;
        $this->balance_pending = max(0, $pending - $amount);
        $this->save();
    }

    /**
     * Ajukan penarikan dana (debit dari balance_available)
     */
    public function requestWithdrawal(float $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal penarikan harus lebih besar dari 0.');
        }

        $available = (float)$this->balance_available;
        if ($available < $amount) {
            throw new InvalidArgumentException('Saldo aktif tidak mencukupi untuk penarikan.');
        }

        $this->balance_available = $available - $amount;
        $this->save();

        $this->transactions()->create([
            'sof'        => 'withdrawal',
            'amount'     => $amount,
            'trx_action' => 'debit',
            'status'     => 'pending',
        ]);
    }

    /**
     * Kembalikan dana penarikan ke balance_available jika penolakan oleh admin
     */
    public function refundWithdrawal(float $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal refund penarikan harus lebih besar dari 0.');
        }

        $this->balance_available = (float)$this->balance_available + $amount;
        $this->save();

        $this->transactions()->create([
            'sof'        => 'withdrawal_refund',
            'amount'     => $amount,
            'trx_action' => 'kredit',
            'status'     => 'success',
        ]);
    }
}
