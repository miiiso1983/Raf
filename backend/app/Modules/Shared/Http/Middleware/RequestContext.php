<?php

namespace App\Modules\Shared\Http\Middleware;

use App\Modules\Shared\Support\Memo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Assigns a request id and applies the locale from Accept-Language (ar default, en, ku). */
class RequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->forgetInstance(Memo::class);   // a fresh per-request memo, also when one process serves many requests
        $requestId = $request->headers->get('X-Request-Id');
        if (! $requestId || ! preg_match('/^[A-Za-z0-9-]{8,64}$/', $requestId)) {
            $requestId = (string) Str::ulid();
        }
        $request->attributes->set('request_id', $requestId);

        $locale = $request->getPreferredLanguage(config('rafgo.locales')) ?? 'ar';
        if ($request->user()?->locale && ! $request->headers->has('Accept-Language')) {
            $locale = $request->user()->locale;
        }
        App::setLocale($locale);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('Content-Language', $locale);

        return $response;
    }
}
