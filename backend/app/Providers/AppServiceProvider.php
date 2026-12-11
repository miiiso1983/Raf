<?php

namespace App\Providers;

use App\Modules\Access\Services\Authorizer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Authorizer::class);
    }

    public function boot(): void
    {
        // SECURITY_POLICY §2/§5 rate limits.
        RateLimiter::for('otp', fn (Request $r) => [
            Limit::perMinute(10)->by('ip:'.$r->ip()),
            Limit::perHour(60)->by('ip-h:'.$r->ip()),
        ]);
        // Password sign-in and sign-up (ADR-060): looser per address than SMS codes, since offices share one IP;
        // wrong passwords are also limited per account in PasswordAuthController.
        RateLimiter::for('auth', fn (Request $r) => [
            Limit::perMinute(30)->by('ip:'.$r->ip()),
            Limit::perHour(300)->by('ip-h:'.$r->ip()),
        ]);
        RateLimiter::for('uploads', fn (Request $r) => Limit::perMinute(30)->by('u:'.optional($r->user())->id));
        RateLimiter::for('contributions', fn (Request $r) => Limit::perHour(60)->by('u:'.optional($r->user())->id));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(240)->by($r->user()?->id ?: $r->ip()));

        // SECURITY_POLICY §2 session idle timeouts: admin sessions 15 min, web sessions 8 h; app tokens have none (ADR-056).
        Sanctum::authenticateAccessTokensUsing(function ($token, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }
            $idle = match (true) {
                $token->can('admin') => (int) config('rafgo.auth.admin_idle_minutes'),
                str_starts_with((string) $token->name, 'web:') => (int) config('rafgo.auth.web_idle_minutes'),
                default => 0,
            };

            return $idle === 0 || ($token->last_used_at ?? $token->created_at)->gt(now()->subMinutes($idle));
        });
    }
}
