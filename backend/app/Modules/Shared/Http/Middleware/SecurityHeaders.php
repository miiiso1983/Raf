<?php

namespace App\Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers on every response (Phase 7 security audit, REQ-NFR-001, SECURITY_POLICY §5).
 * API answers are data, never documents: nothing may frame, sniff or script them. Printable pages that set their own
 * Content-Security-Policy keep it. HSTS is sent only over HTTPS so local HTTP development keeps working.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        if (! $h->has('X-Frame-Options')) {
            $h->set('X-Frame-Options', 'DENY');
        }
        $h->set('Referrer-Policy', 'no-referrer');
        if (! $h->has('Permissions-Policy')) {
            $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        }
        // JSON stays with RafGo's own sites; signed files (evidence, portfolio, printable documents) are authorized by their
        // signature and are shown by the web apps, which may live on another site in development or behind a CDN.
        $isJson = str_contains((string) $h->get('Content-Type'), 'json');
        $h->set('Cross-Origin-Resource-Policy', $isJson ? 'same-site' : 'cross-origin');
        if (! $h->has('Content-Security-Policy')) {
            // Printable pages (invoice, report) are server-escaped HTML with inline style and a print button only.
            $html = str_starts_with((string) $h->get('Content-Type'), 'text/html');
            $h->set('Content-Security-Policy', $html
                ? "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src data:; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"
                : "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
        }
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        $h->remove('X-Powered-By');

        return $response;
    }
}
