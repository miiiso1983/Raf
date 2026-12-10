<?php

namespace App\Providers;

use App\Modules\Access\Services\Authorizer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('uploads', fn (Request $r) => Limit::perMinute(30)->by('u:'.optional($r->user())->id));
        RateLimiter::for('contributions', fn (Request $r) => Limit::perHour(60)->by('u:'.optional($r->user())->id));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(240)->by($r->user()?->id ?: $r->ip()));
    }
}
