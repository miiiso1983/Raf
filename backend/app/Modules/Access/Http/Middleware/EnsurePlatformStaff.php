<?php

namespace App\Modules\Access\Http\Middleware;

use App\Modules\Shared\Support\DomainError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** /admin routes: platform role + MFA-verified token (ability `admin`) required (REQ-RBAC-003, REQ-ACC-002). */
class EnsurePlatformStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->isPlatformStaff()) {
            throw DomainError::make('resource.not_found', 404); // do not advertise the admin surface
        }
        if (! $user->mfa_enabled_at || ! $user->tokenCan('admin')) {
            throw DomainError::make('mfa.required', 403);
        }

        return $next($request);
    }
}
