<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Support\Totp;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * TOTP MFA (REQ-ACC-002). Platform staff must verify MFA to obtain an `admin`-capable token
 * (valid 12 h) before any /admin route works (SECURITY_POLICY §2).
 */
class MfaController
{
    public function __construct(private AuditLogger $audit) {}

    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->mfa_enabled_at) {
            throw DomainError::make('mfa.already_enabled', 409);
        }
        $secret = Totp::generateSecret();
        $user->forceFill(['mfa_secret' => $secret])->save();

        return response()->json(['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->phone_e164)]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'digits:6']])['code'];
        $user = $request->user();
        if (! $user->mfa_secret || $user->mfa_enabled_at) {
            throw DomainError::make('mfa.not_in_setup', 409);
        }
        $this->check($user, $code);
        $user->forceFill(['mfa_enabled_at' => now()])->save();
        $this->audit->record('mfa.enabled', $user);

        return response()->json(['mfa_enabled' => true]);
    }

    /** Exchange a valid TOTP for a short-lived token carrying the `admin` ability. */
    public function verify(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'digits:6']])['code'];
        $user = $request->user();
        if (! $user->mfa_enabled_at) {
            throw DomainError::make('mfa.required', 403);
        }
        $this->check($user, $code);
        $token = $user->createToken('admin-session', ['app', 'admin'], now()->addHours(12));
        $this->audit->record('mfa.verified', $user);

        return response()->json(['token' => $token->plainTextToken, 'expires_at' => $token->accessToken->expires_at]);
    }

    private function check($user, string $code): void
    {
        $key = 'mfa:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw DomainError::make('rate_limited', 429);
        }
        if (! Totp::verify($user->mfa_secret, $code)) {
            RateLimiter::hit($key, 300);
            throw DomainError::make('mfa.invalid_code', 422);
        }
        RateLimiter::clear($key);
    }
}
