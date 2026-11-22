<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\ActivityLog;
use App\Services\ActivityLogService;
use App\Mail\EmailVerificationOtpMail;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Exceptions\TokenExpiredException;
use Tymon\JWTAuth\Exceptions\TokenInvalidException;
use Tymon\JWTAuth\Exceptions\JWTException;
use Carbon\Carbon;

class AuthController extends Controller
{
    private function issueToken(User $user): string
    {
        $claims = [
            'uid'             => $user->user_id,
            'role'            => $user->role,
            'name'            => $user->name,
            'email'           => $user->email,
            'tv'              => (int) $user->token_version,
            'google_verified' => $user->isGoogleVerified(),
        ];

        $ttlMap   = config('auth_tokens.ttl_seconds');
        $ttlSec   = $ttlMap[$user->role] ?? ($ttlMap['default'] ?? (30 * 24 * 60 * 60));

        $factory = JWTAuth::factory();
        $ttlMinutes = ($ttlSec && $ttlSec > 0) ? (int) ($ttlSec / 60) : (30 * 24 * 60);
        $factory->setTTL($ttlMinutes);
        return JWTAuth::claims($claims)->fromUser($user);
    }

    public function register(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        if ($v->fails()) {
            return response()->json($v->errors(), 422);
        }

        // Check if email exists
        $existing = User::where('email', $request->email)->first();
        if ($existing) {
            if (!$existing->email_verified_at && $existing->created_at->lt(now()->subHour())) {
                DB::table('email_verification_otps')->where('email', $request->email)->delete();
                $existing->forceDelete();
            } else if (!$existing->email_verified_at) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Email sudah terdaftar. Silakan cek email untuk verifikasi OTP.',
                ], 409);
            } else {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Email sudah digunakan.',
                ], 409);
            }
        }

        // EMAIL_VERIFICATION_ENABLED=true  → email_verified_at kosong (harus verifikasi)
        // EMAIL_VERIFICATION_ENABLED=false → email_verified_at diisi now() (bypass verifikasi)
        $emailVerificationEnabled = false;
        //$emailVerificationEnabled = config('app.email_verification_enabled', true);

        $user = User::create([
            'name'              => $request->name,
            'email'             => $request->email,
            'password'          => Hash::make($request->password),
            'role'              => 'ibu_hamil',
            'is_active'         => true,
            'auth_provider'     => 'email',
            'email_verified_at' => $emailVerificationEnabled ? null : now(),
        ]);

        if (!$emailVerificationEnabled) {
            $token  = $this->issueToken($user);
            $ttlMap = config('auth_tokens.ttl_seconds');
            $ttlSec = $ttlMap[$user->role] ?? ($ttlMap['default'] ?? 0);

            ActivityLogService::logFromUser(
                ActivityLog::TYPE_REGISTER,
                $user,
                "User {$user->name} berhasil registrasi (verifikasi email dinonaktifkan).",
                request: $request
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Registrasi berhasil.',
                'user'    => $this->userPayload($user),
                'authorization' => [
                    'token'      => $token,
                    'type'       => 'bearer',
                    'expires_in' => $ttlSec ?: null,
                ],
            ]);
        }

        // $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // DB::table('email_verification_otps')->updateOrInsert(
        //     ['email' => $request->email],
        //     [
        //         // 'otp'        => Hash::make($otp),
        //         // 'expires_at' => Carbon::now()->addMinutes(15),
        //         // 'created_at' => Carbon::now(),
        //         // 'updated_at' => Carbon::now(),
        //     ]
        // );

        // try {
        //     Mail::to($request->email)->send(new EmailVerificationOtpMail($otp, $user->name));
        // } catch (\Exception $e) {
        //     // Dev fallback: return OTP in response
        //     return response()->json([
        //         // 'status'  => 'success',
        //         // 'message' => 'Registrasi berhasil. (Dev: OTP = ' . $otp . ')',
        //         // 'user'    => $this->userPayload($user),
        //     ]);
        // }

        // ActivityLogService::logFromUser(
        //     ActivityLog::TYPE_REGISTER,
        //     $user,
        //     "User {$user->name} berhasil melakukan registrasi. Menunggu verifikasi email.",
        //     request: $request
        // );

        // return response()->json([
        //     'status'  => 'success',
        //     'message' => 'Registrasi berhasil. Silakan cek email untuk kode OTP verifikasi.',
        //     'user'    => $this->userPayload($user),
        // ]);
    }

    public function login(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email'    => ['required','email'],
            'password' => ['required','string','min:6'],
        ]);
        if ($v->fails()) return response()->json($v->errors(), 422);

        $cred = $request->only('email','password');

        $user = User::where('email',$cred['email'])->first();
        if (!$user) {
            return response()->json(['status'=>'error','message'=>'Unauthorized'], 401);
        }

        if ($user->auth_provider === 'google' && !$user->password) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Akun ini terdaftar via Google. Silakan login dengan Google.',
            ], 400);
        }

        if (!$user->is_active) {
            return response()->json(['status'=>'error','message'=>'Account is deactivated. Contact admin.'], 403);
        }

        $emailVerificationEnabled = filter_var(env('EMAIL_VERIFICATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN);

        if ($emailVerificationEnabled && $user->auth_provider === 'email' && !$user->email_verified_at) {
            return response()->json([
                'status'                => 'error',
                'message'               => 'Email belum diverifikasi. Silakan cek email untuk kode OTP.',
                'requires_verification' => true,
            ], 403);
        }

        if (!$emailVerificationEnabled && !$user->email_verified_at) {
            $user->email_verified_at = now();
            $user->save();
        }

        if (!auth('api')->attempt($cred)) {
            return response()->json(['status'=>'error','message'=>'Unauthorized'], 401);
        }

        $token = $this->issueToken($user);

        ActivityLogService::logFromUser(
            ActivityLog::TYPE_LOGIN,
            $user,
            "User {$user->name} berhasil login.",
            request: $request
        );

        $ttlMap = config('auth_tokens.ttl_seconds');
        $ttlSec = $ttlMap[$user->role] ?? ($ttlMap['default'] ?? 0);

        return response()->json([
            'status' => 'success',
            'user'   => [
                'user_id'            => $user->user_id,
                'name'               => $user->name,
                'email'              => $user->email,
                'role'               => $user->role,
                'category'           => $user->category,
                'auth_provider'      => $user->auth_provider,
                'is_google_verified' => $user->isGoogleVerified(),
            ],
            'authorization' => [
                'token'      => $token,
                'type'       => 'bearer',
                'expires_in' => $ttlSec ?: null,
            ],
        ]);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email' => ['required', 'email'],
            // 'otp'   => ['required', 'string', 'size:6'],
        ]);
        if ($v->fails()) return response()->json($v->errors(), 422);

        // $record = DB::table('email_verification_otps')->where('email', $request->email)->first();
        // if (!$record) {
        //     return response()->json(['status' => 'error', 'message' => 'OTP tidak ditemukan. Silakan kirim ulang.'], 400);
        // }

        // if (Carbon::now()->isAfter($record->expires_at)) {
        //     return response()->json(['status' => 'error', 'message' => 'OTP telah kedaluwarsa. Silakan kirim ulang.'], 400);
        // }

        // if (!Hash::check($request->otp, $record->otp)) {
        //     return response()->json(['status' => 'error', 'message' => 'OTP tidak valid.'], 400);
        // }

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['status' => 'error', 'message' => 'User tidak ditemukan.'], 404);
        }

        $user->update(['email_verified_at' => now()]);
        DB::table('email_verification_otps')->where('email', $request->email)->delete();

        $token  = $this->issueToken($user);
        $ttlMap = config('auth_tokens.ttl_seconds');
        $ttlSec = $ttlMap[$user->role] ?? ($ttlMap['default'] ?? 0);

        return response()->json([
            'status'  => 'success',
            'message' => 'Email berhasil diverifikasi.',
            'user'    => $this->userPayload($user),
            'authorization' => [
                'token'      => $token,
                'type'       => 'bearer',
                'expires_in' => $ttlSec ?: null,
            ],
        ]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email' => ['required', 'email'],
        ]);
        if ($v->fails()) return response()->json($v->errors(), 422);

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['status' => 'error', 'message' => 'Email tidak terdaftar.'], 404);
        }

        if ($user->email_verified_at) {
            return response()->json(['status' => 'error', 'message' => 'Email sudah diverifikasi.'], 400);
        }

        // $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // DB::table('email_verification_otps')->updateOrInsert(
        //     ['email' => $request->email],
        //     [
        //         // 'otp'        => Hash::make($otp),
        //         // 'expires_at' => Carbon::now()->addMinutes(15),
        //         // 'created_at' => Carbon::now(),
        //         // 'updated_at' => Carbon::now(),
        //     ]
        // );

        // try {
        //     Mail::to($request->email)->send(new EmailVerificationOtpMail($otp, $user->name));
        //     return response()->json(['status' => 'success', 'message' => 'OTP verifikasi telah dikirim ulang.']);
        // } catch (\Exception $e) {
        //     return response()->json([
        //         // 'status'  => 'success',
        //         // 'message' => 'Dev mode: OTP = ' . $otp,
        //     ]);
        // }
        
        return response()->json(['status' => 'success', 'message' => 'Fitur OTP dinonaktifkan sementara.']);
    }

    public function logout(Request $request): JsonResponse
    {
        try {
            $payload = JWTAuth::parseToken()->getPayload();
            $uid  = (int) $payload->get('uid');
            $user = User::select('user_id','name','email','role')->find($uid);
            if ($user) {
                ActivityLogService::logFromUser(
                    ActivityLog::TYPE_LOGOUT,
                    $user,
                    "User {$user->name} berhasil logout.",
                    request: $request
                );
            }
        } catch (\Throwable $e) {}

        try { JWTAuth::invalidate(JWTAuth::getToken()); } catch (\Throwable $e) {}

        return response()->json(['status'=>'success','message'=>'Successfully logged out']);
    }

    public function refresh(Request $request): JsonResponse
    {
        [$uid, $role, $payload] = \App\Support\AuthToken::ensureActiveAndFreshOrFail($request);
        $user = User::select('user_id','name','email','role','category','auth_provider','google_id','token_version')->find($uid);
        $token = $this->issueToken($user);

        $ttlMap = config('auth_tokens.ttl_seconds');
        $ttlSec = $ttlMap[$user->role] ?? ($ttlMap['default'] ?? 0);

        return response()->json([
            'status' => 'success',
            'user'   => [
                'user_id'            => $user->user_id,
                'name'               => $user->name,
                'email'              => $user->email,
                'role'               => $user->role,
                'category'           => $user->category,
                'auth_provider'      => $user->auth_provider,
                'is_google_verified' => $user->isGoogleVerified(),
            ],
            'authorization' => [
                'token'      => $token,
                'type'       => 'bearer',
                'expires_in' => $ttlSec ?: null,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        [$uid, $role] = \App\Support\AuthToken::ensureActiveAndFreshOrFail($request);
        $user = User::select('user_id','name','email','role','category','auth_provider','google_id')->find($uid);
        if ($user) {
            $user->is_google_verified = $user->isGoogleVerified();
        }

        return response()->json($user);
    }

    public function change(Request $request): JsonResponse
    {
        try {
            $token   = JWTAuth::parseToken()->getToken();
            $payload = JWTAuth::setToken($token)->getPayload();
            $uid     = (int) $payload->get('uid');
        } catch (TokenExpiredException $e) {
            abort(response()->json(['status'=>'error','message'=>'Token has expired.'], 401));
        } catch (TokenInvalidException $e) {
            abort(response()->json(['status'=>'error','message'=>'Token is invalid.'], 401));
        } catch (JWTException $e) {
            abort(response()->json(['status'=>'error','message'=>'Unable to parse token.'], 401));
        } catch (\Throwable $e) {
            abort(response()->json(['status'=>'error','message'=>'Invalid or missing token.'], 401));
        }

        $data = $request->validate([
            'new_password' => ['required','string','min:6'],
        ]);

        $user = DB::table('users')->where('user_id', $uid)->first();
        if (! $user) {
            return response()->json(['status'=>'error','message'=>'User not found.'], 404);
        }

        DB::table('users')
            ->where('user_id', $uid)
            ->update([
                'password'      => Hash::make($data['new_password']),
                'token_version' => DB::raw('token_version + 1'),
                'updated_at'    => now(),
            ]);

        ActivityLogService::log(
            ActivityLog::TYPE_CHANGE_PASSWORD,
            $uid,
            $user->name ?? null,
            $user->email ?? null,
            $user->role ?? null,
            "User berhasil mengganti password.",
            request: $request
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Password changed. Previous tokens revoked.',
        ], 200);
    }

    private function makeToken(User $user): string
    {
        /** @var \Tymon\JWTAuth\JWTGuard $jwt */
        $jwt = Auth::guard('api');

        $builder = $jwt->claims([
            'uid'   => $user->user_id,
            'role'  => $user->role,
            'name'  => $user->name,
            'email' => $user->email,
        ]);

        if (in_array($user->role, ['bidan', 'dinkes'])) {
            config(['jwt.ttl' => 120]);
        } else {
            config(['jwt.ttl' => null]);
        }

        return $builder->fromUser($user);
    }

    private function userPayload(User $user): array
    {
        return [
            'user_id'            => $user->user_id,
            'name'               => $user->name,
            'email'              => $user->email,
            'role'               => $user->role,
            'category'           => $user->category,
            'auth_provider'      => $user->auth_provider,
            'is_google_verified' => $user->isGoogleVerified(),
        ];
    }
}
