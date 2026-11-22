<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\Wallet;
use App\Models\WalletWithdrawal;
use App\Models\User;
use App\Support\AuthToken;
use Exception;

class WalletWithdrawalController extends Controller
{
    /**
     * GET /api/v1/wallet/balance
     * Ambil saldo dompet digital pengguna (saldo aktif, saldo pending escrow, ad, dinkes)
     */
    public function getWalletBalance(Request $request): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin', 'bidan', 'dinkes']);

        $wallet = Wallet::firstOrCreate(
            ['user_id' => $uid],
            [
                'wallet_ad'         => 0,
                'wallet_dinkes'     => 0,
                'balance_available' => 0,
                'balance_pending'   => 0,
            ]
        );

        $recentWithdrawals = WalletWithdrawal::where('user_id', $uid)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'wallet_id'         => $wallet->wallets_id,
                'balance_available' => (float) $wallet->balance_available,
                'balance_pending'   => (float) $wallet->balance_pending,
                'wallet_ad'         => (float) $wallet->wallet_ad,
                'wallet_dinkes'     => (float) $wallet->wallet_dinkes,
                'recent_withdrawals'=> $recentWithdrawals,
            ],
        ]);
    }

    /**
     * POST /api/v1/wallet/withdrawals/request
     * Mengajukan penarikan saldo aktif ke E-Wallet (DANA, GoPay, ShopeePay) atau Rekening Bank
     */
    public function requestPayout(Request $request): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $validator = Validator::make($request->all(), [
            'amount'         => 'required|numeric|min:10000',
            'payout_channel' => 'required|string|in:DANA,GOPAY,SHOPEEPAY,BCA,BRI,MANDIRI',
            'account_number' => 'required|string|max:100',
            'account_name'   => 'required|string|max:255',
        ], [
            'amount.min'             => 'Nominal penarikan minimal adalah Rp 10.000.',
            'payout_channel.in'      => 'Metode pencairan harus salah satu dari: DANA, GOPAY, SHOPEEPAY, BCA, BRI, MANDIRI.',
            'account_number.required'=> 'Nomor rekening atau nomor e-wallet wajib diisi.',
            'account_name.required'  => 'Nama pemilik rekening atau e-wallet wajib diisi.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // Verifikasi Tingkat 2 (Opsi A: Wajib Terverifikasi Akun Google untuk Penarikan Saldo)
        $user = User::find($uid);
        if (!$user || !$user->isGoogleVerified()) {
            return response()->json([
                'status'                       => 'error',
                'message'                      => 'Penarikan saldo dompet hanya dapat dilakukan oleh akun yang telah terverifikasi dengan Google.',
                'requires_google_verification' => true,
            ], 403);
        }

        $amount        = (float) $request->input('amount');
        $payoutChannel = strtoupper(trim((string) $request->input('payout_channel')));
        $accountNumber = trim((string) $request->input('account_number'));
        $accountName   = trim((string) $request->input('account_name'));

        $fee       = 2500.00;
        $netAmount = $amount - $fee;

        if ($netAmount <= 0) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Nominal penarikan harus lebih besar dari biaya administrasi pencairan (Rp 2.500).',
            ], 422);
        }

        $wallet = Wallet::firstOrCreate(
            ['user_id' => $uid],
            [
                'wallet_ad'         => 0,
                'wallet_dinkes'     => 0,
                'balance_available' => 0,
                'balance_pending'   => 0,
            ]
        );

        if ((float)$wallet->balance_available < $amount) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Saldo aktif Anda (Rp ' . number_format($wallet->balance_available, 0, ',', '.') . ') tidak mencukupi untuk melakukan penarikan Rp ' . number_format($amount, 0, ',', '.') . '.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            // 1. Potong saldo aktif di wallet
            $wallet->requestWithdrawal($amount);

            // 2. Buat catatan penarikan
            $withdrawal = WalletWithdrawal::create([
                'user_id'           => $uid,
                'wallet_id'         => $wallet->wallets_id,
                'withdrawal_number' => WalletWithdrawal::generateWithdrawalNumber(),
                'amount'            => $amount,
                'fee'               => $fee,
                'net_amount'        => $netAmount,
                'payout_channel'    => $payoutChannel,
                'account_number'    => $accountNumber,
                'account_name'      => $accountName,
                'status'            => WalletWithdrawal::STATUS_PENDING,
            ]);

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => 'Pengajuan penarikan dana berhasil dikirim. Dana akan ditransfer dalam 1x24 jam kerja.',
                'data'    => [
                    'withdrawal_id'     => $withdrawal->id,
                    'withdrawal_number' => $withdrawal->withdrawal_number,
                    'amount'            => $withdrawal->amount,
                    'fee'               => $withdrawal->fee,
                    'net_amount'        => $withdrawal->net_amount,
                    'payout_channel'    => $withdrawal->payout_channel,
                    'account_number'    => $withdrawal->account_number,
                    'account_name'      => $withdrawal->account_name,
                    'status'            => $withdrawal->status,
                    'remaining_balance' => (float) $wallet->balance_available,
                ],
            ], 201);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal memproses penarikan: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/v1/wallet/withdrawals
     * Riwayat penarikan dana pengguna yang login
     */
    public function getMyWithdrawals(Request $request): JsonResponse
    {
        [$uid] = AuthToken::assertRoleFresh($request, ['ibu_hamil', 'admin']);

        $withdrawals = WalletWithdrawal::where('user_id', $uid)
            ->orderByDesc('id')
            ->paginate(15);

        return response()->json([
            'status' => 'success',
            'data'   => $withdrawals,
        ]);
    }

    /**
     * GET /api/v1/admin/wallet/withdrawals
     * Admin melihat daftar seluruh pengajuan penarikan dana
     */
    public function adminListWithdrawals(Request $request): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['admin']);

        $status = $request->query('status');
        $query  = WalletWithdrawal::with('user:user_id,name,email')->orderByDesc('id');

        if (!empty($status)) {
            $query->where('status', strtoupper($status));
        }

        $withdrawals = $query->paginate(20);

        return response()->json([
            'status' => 'success',
            'data'   => $withdrawals,
        ]);
    }

    /**
     * POST /api/v1/admin/wallet/withdrawals/{id}/process
     * Admin menyetujui (APPROVE) atau menolak (REJECT) penarikan dana
     */
    public function adminProcessPayout(Request $request, $id): JsonResponse
    {
        AuthToken::assertRoleFresh($request, ['admin']);

        $validator = Validator::make($request->all(), [
            'action'           => 'required|string|in:APPROVE,REJECT',
            'admin_notes'      => 'nullable|string|max:500',
            'proof_attachment' => 'nullable|string|max:255',
        ], [
            'action.in' => 'Aksi harus berupa APPROVE atau REJECT.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $action          = strtoupper($request->input('action'));
        $adminNotes      = $request->input('admin_notes');
        $proofAttachment = $request->input('proof_attachment');

        $withdrawal = WalletWithdrawal::find($id);
        if (!$withdrawal) {
            return response()->json(['status' => 'error', 'message' => 'Data penarikan tidak ditemukan.'], 404);
        }

        if ($withdrawal->status !== WalletWithdrawal::STATUS_PENDING) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Penarikan ini sudah diproses sebelumnya dengan status: ' . $withdrawal->status . '.',
            ], 400);
        }

        try {
            DB::beginTransaction();

            if ($action === 'APPROVE') {
                $withdrawal->status           = WalletWithdrawal::STATUS_PROCESSED;
                $withdrawal->processed_at     = now();
                $withdrawal->admin_notes      = $adminNotes;
                $withdrawal->proof_attachment = $proofAttachment;
                $withdrawal->save();
            } else {
                // REJECT: Kembalikan nominal penarikan ke balance_available
                $withdrawal->status           = WalletWithdrawal::STATUS_REJECTED;
                $withdrawal->processed_at     = now();
                $withdrawal->admin_notes      = $adminNotes;
                $withdrawal->save();

                $wallet = Wallet::find($withdrawal->wallet_id);
                if ($wallet) {
                    $wallet->refundWithdrawal($withdrawal->amount);
                }
            }

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => ($action === 'APPROVE') ? 'Penarikan dana berhasil disetujui.' : 'Penarikan dana berhasil ditolak dan saldo telah dikembalikan ke pengguna.',
                'data'    => $withdrawal,
            ]);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal memproses status penarikan: ' . $e->getMessage(),
            ], 500);
        }
    }
}
