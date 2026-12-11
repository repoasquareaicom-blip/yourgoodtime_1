<?php

namespace App\Http\Controllers;

use App\Models\AdminUser;
use App\Models\OtpRecord;
use App\Services\OtpIssueService;
use App\Services\OtpVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

class AdminAuthController extends Controller
{
    private const PIN_RULE = 'regex:/\A[0-9]{4}\z/';

    private const PIN_MAX_ATTEMPTS = 5;

    public function sendOtp(Request $request, OtpIssueService $otpIssueService): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:254'],
        ]);
        $admin = $this->findActiveAdmin(strtolower($validated['email']));

        if (! $admin) {
            return $this->failure('Access denied. This email is not authorized for admin access.', 403);
        }

        try {
            $otpIssueService->issue($admin->email, OtpRecord::PURPOSE_ADMIN_PIN_SETUP);
        } catch (Throwable $exception) {
            Log::warning('Admin OTP send failed.', [
                'admin_id' => $admin->id,
                'exception' => $exception::class,
            ]);

            return $this->failure('Unable to send a verification code right now. Please try again.', 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'A verification code has been sent to your admin email.',
        ]);
    }

    public function verifyOtp(Request $request, OtpVerificationService $otpVerificationService): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'otp' => ['required', 'string', 'regex:/\A[0-9]{4}\z/'],
        ]);
        $email = strtolower($validated['email']);

        $setupToken = DB::transaction(function () use ($email, $validated, $otpVerificationService): ?string {
            $admin = $this->lockActiveAdmin($email);

            if (! $admin || ! $otpVerificationService->verify($email, $validated['otp'], OtpRecord::PURPOSE_ADMIN_PIN_SETUP)) {
                return null;
            }

            $token = bin2hex(random_bytes(32));
            $admin->forceFill([
                'email_verified_at' => $admin->email_verified_at ?? now(),
                'pin_setup_token_hash' => $this->setupTokenHash($token, $email),
                'pin_setup_expires_at' => now()->addMinutes(5),
            ])->save();

            return $token;
        });

        if ($setupToken === null) {
            return $this->failure('Invalid or expired verification code. Request a new code if needed.');
        }

        return response()->json(['success' => true, 'setup_token' => $setupToken]);
    }

    public function setPin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'setup_token' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'pin' => ['required', 'string', self::PIN_RULE],
        ]);
        $email = strtolower($validated['email']);

        $browserToken = DB::transaction(function () use ($email, $validated): ?string {
            $admin = $this->lockActiveAdmin($email);

            if (! $admin?->pin_setup_token_hash || ! $admin->pin_setup_expires_at?->isFuture()
                || ! hash_equals($admin->pin_setup_token_hash, $this->setupTokenHash($validated['setup_token'], $email))) {
                return null;
            }

            $token = bin2hex(random_bytes(32));
            $admin->forceFill([
                'pin_hash' => Hash::make($this->pinSecret($admin, $validated['pin'])),
                'pin_browser_token_hash' => hash('sha256', $token),
                'pin_failed_attempts' => 0,
                'pin_setup_token_hash' => null,
                'pin_setup_expires_at' => null,
            ])->save();
            $admin->tokens()->delete();

            return $token;
        });

        if ($browserToken === null) {
            return $this->failure('PIN setup has expired. Verify your email again.', 410);
        }

        return response()->json(['success' => true])->withCookie(Cookie::create(
            $this->browserCookieName($request), $browserToken, now()->addYear(), '/', null,
            $this->secureBrowserCookie($request), true, false, Cookie::SAMESITE_STRICT,
        ));
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate(['pin' => ['required', 'string', self::PIN_RULE]]);
        $browserToken = $request->cookie($this->browserCookieName($request));

        if (! is_string($browserToken) || ! preg_match('/\A[0-9a-f]{64}\z/', $browserToken)) {
            return $this->failure('Set up a PIN on this browser before signing in.');
        }

        return DB::transaction(function () use ($browserToken, $validated): JsonResponse {
            $admin = AdminUser::query()
                ->where('pin_browser_token_hash', hash('sha256', $browserToken))
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $admin?->pin_hash) {
                return $this->failure('Set up a PIN on this browser before signing in.');
            }

            if ($admin->pin_failed_attempts >= self::PIN_MAX_ATTEMPTS) {
                return $this->pinLocked();
            }

            if (! Hash::check($this->pinSecret($admin, $validated['pin']), $admin->pin_hash)) {
                $admin->increment('pin_failed_attempts');

                return $admin->pin_failed_attempts >= self::PIN_MAX_ATTEMPTS
                    ? $this->pinLocked()
                    : $this->failure('Incorrect PIN.');
            }

            $admin->forceFill(['pin_failed_attempts' => 0, 'last_login_at' => now()])->save();
            $admin->tokens()->delete();

            return response()->json([
                'success' => true,
                'message' => 'Admin login successful.',
                'token' => $admin->createToken('admin-auth-token')->plainTextToken,
                'token_type' => 'Bearer',
                'user' => $this->adminPayload($admin),
            ]);
        });
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'user' => $this->adminPayload($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token) {
            $token->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Admin logged out successfully.',
        ]);
    }

    private function findActiveAdmin(string $email): ?AdminUser
    {
        $admin = AdminUser::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        return $admin && strtolower($admin->email) === $email ? $admin : null;
    }

    private function lockActiveAdmin(string $email): ?AdminUser
    {
        $candidate = $this->findActiveAdmin($email);
        $admin = $candidate ? AdminUser::query()->lockForUpdate()->find($candidate->id) : null;

        return $admin?->is_active && strtolower($admin->email) === $email ? $admin : null;
    }

    private function setupTokenHash(string $token, string $email): string
    {
        return hash('sha256', $token.'|'.$email);
    }

    private function pinSecret(AdminUser $admin, string $pin): string
    {
        return hash_hmac('sha256', 'admin-pin|'.$admin->id.'|'.strtolower($admin->email).'|'.$pin, app('encrypter')->getKey());
    }

    private function secureBrowserCookie(Request $request): bool
    {
        return $request->isSecure() || str_starts_with(config('app.url', ''), 'https://') || app()->environment('production');
    }

    private function browserCookieName(Request $request): string
    {
        return $this->secureBrowserCookie($request) ? '__Host-ygt_admin_browser' : 'ygt_admin_browser';
    }

    private function pinLocked(): JsonResponse
    {
        return $this->failure('Too many incorrect PINs. Verify your email to reset your PIN.', 423);
    }

    private function failure(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private function adminPayload(AdminUser $admin): array
    {
        return [
            'id' => $admin->id,
            'name' => $admin->name,
            'email' => $admin->email,
            'is_admin' => true,
            'account_type' => 'admin',
            'last_login_at' => $admin->last_login_at?->toJSON(),
        ];
    }
}
