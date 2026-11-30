<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Mail\RegistrationOtpMail;
use App\Models\EmailOtp;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AuthController extends Controller
{
    private const OTP_EXPIRY_MINUTES = 10;

    private const OTP_RESEND_COOLDOWN_SECONDS = 60;

    private const OTP_MAX_ATTEMPTS = 5;

    /**
     * Validate registration details and send a 6-digit OTP to the customer's email via SMTP.
     */
    public function sendRegistrationOtp(Request $request): JsonResponse
    {
        if ($request->filled('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'phone_number' => 'nullable|string|max:30',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $email = $validated['email'];
        $existing = EmailOtp::where('email', $email)->first();

        if ($existing && $existing->last_sent_at) {
            $cooldownEndsAt = $existing->last_sent_at->copy()->addSeconds(self::OTP_RESEND_COOLDOWN_SECONDS);
            if ($cooldownEndsAt->isFuture()) {
                $retryAfter = max(1, (int) ceil(now()->diffInSeconds($cooldownEndsAt, true)));

                return ApiResponse::error(
                    "Please wait {$retryAfter} seconds before requesting another verification code.",
                    429,
                    ['otp' => ["Please wait {$retryAfter}s before resending."]]
                );
            }
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now();
        $expiresAt = $now->copy()->addMinutes(self::OTP_EXPIRY_MINUTES);

        EmailOtp::updateOrCreate(
            ['email' => $email],
            [
                'otp_hash' => Hash::make($otp),
                'attempts' => 0,
                'expires_at' => $expiresAt,
                'last_sent_at' => $now,
            ]
        );

        try {
            Mail::to($email)->send(new RegistrationOtpMail(
                $otp,
                trim($validated['name']),
                self::OTP_EXPIRY_MINUTES
            ));
        } catch (Throwable $e) {
            report($e);
            EmailOtp::where('email', $email)->delete();

            return ApiResponse::error(
                'Unable to send verification code right now. Please check your email address or try again later.',
                500
            );
        }

        return ApiResponse::success([
            'email' => $email,
            'expires_in_seconds' => self::OTP_EXPIRY_MINUTES * 60,
            'resend_cooldown_seconds' => self::OTP_RESEND_COOLDOWN_SECONDS,
        ], 'Verification code sent to your email.');
    }

    /**
     * Verify the 6-digit email OTP and register a new customer account.
     */
    public function register(Request $request): JsonResponse
    {
        if ($request->filled('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            'phone_number' => 'nullable|string|max:30',
            'password' => 'required|string|min:6|confirmed',
            'otp' => 'required|digits:6',
        ]);

        $email = $validated['email'];
        $otp = (string) $validated['otp'];

        $result = DB::transaction(function () use ($validated, $email, $otp) {
            $record = EmailOtp::where('email', $email)
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return ['error' => ApiResponse::error(
                    'Please request a verification code first.',
                    422,
                    ['otp' => ['No active verification code found for this email.']]
                )];
            }

            if ($record->expires_at->isPast()) {
                $record->delete();

                return ['error' => ApiResponse::error(
                    'Your verification code has expired. Please request a new one.',
                    422,
                    ['otp' => ['Verification code expired.']]
                )];
            }

            if ($record->attempts >= self::OTP_MAX_ATTEMPTS) {
                return ['error' => ApiResponse::error(
                    'Too many incorrect attempts. Please request a new verification code.',
                    422,
                    ['otp' => ['Maximum verification attempts exceeded.']]
                )];
            }

            if (! Hash::check($otp, $record->otp_hash)) {
                $record->increment('attempts');
                $remaining = max(0, self::OTP_MAX_ATTEMPTS - $record->attempts);

                return ['error' => ApiResponse::error(
                    $remaining > 0
                        ? "Invalid verification code. {$remaining} attempt(s) remaining."
                        : 'Too many incorrect attempts. Please request a new verification code.',
                    422,
                    ['otp' => ['The verification code is incorrect.']]
                )];
            }

            $user = User::create([
                'name' => trim($validated['name']),
                'email' => $email,
                'phone_number' => $validated['phone_number'] ?? null,
                'password' => $validated['password'],
                'role' => 'customer',
                'is_active' => true,
            ]);

            $record->delete();

            return ['user' => $user];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        $user = $result['user'];
        $token = $user->createToken('auth_token')->plainTextToken;

        return ApiResponse::success([
            'user' => $user,
            'token' => $token,
        ], 'Registration successful', 201);
    }

    /**
     * Authenticate user with credentials.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', strtolower(trim($validated['email'])))->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return ApiResponse::error('Invalid email or password.', 401);
        }

        if (! $user->is_active) {
            return ApiResponse::error('Your account has been deactivated. Please contact support.', 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return ApiResponse::success([
            'user' => $user,
            'token' => $token,
        ], 'Login successful');
    }

    /**
     * Get the authenticated user's profile.
     */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success([
            'user' => $request->user(),
        ], 'Authenticated user profile');
    }

    /**
     * Revoke current access token.
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user) {
            $user->currentAccessToken()?->delete();
        }

        return ApiResponse::success(null, 'Logged out successfully');
    }
}
