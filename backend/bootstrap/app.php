<?php

use App\Modules\Access\Http\Middleware\EnsurePlatformStaff;
use App\Modules\Shared\Http\Middleware\Idempotency;
use App\Modules\Shared\Http\Middleware\RequestContext;
use App\Modules\Shared\Http\Middleware\SecurityHeaders;
use App\Modules\Shared\Support\ProblemRenderer;
use App\Modules\Tenancy\Http\Middleware\ResolveContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [RequestContext::class]);
        $middleware->append(SecurityHeaders::class);
        // Behind a reverse proxy (Cloudways runs nginx in front of Apache) the client IP comes from X-Forwarded-For.
        // Without this, every user shares the proxy's IP and the OTP rate limits and audit IPs are wrong.
        $proxies = (string) env('RAFGO_TRUSTED_PROXIES', '');
        if ($proxies !== '') {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        // No web login route exists: API guests get the JSON 401 problem, browsers go to the business app's login.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/app/login');
        $middleware->alias([
            'ctx' => ResolveContext::class,
            'idempotent' => Idempotency::class,
            'platform' => EnsurePlatformStaff::class,
        ]);
    })
    ->withCommands([__DIR__.'/../app/Modules/Audit/Console', __DIR__.'/../app/Modules/Access/Console', __DIR__.'/../app/Modules/Marketplace/Console', __DIR__.'/../app/Modules/Finance/Console', __DIR__.'/../app/Modules/Enterprise/Console', __DIR__.'/../app/Modules/Trust/Console'])
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::render($e, $request));
    })->create();
