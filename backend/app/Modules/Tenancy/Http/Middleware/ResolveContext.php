<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves `X-RafGo-Context: worker | org:<ulid>`. The header is only a hint:
 * the user must hold an ACTIVE membership in that organization, verified here on every request.
 * Routes under /organizations/{organization} force the context to that organization.
 */
class ResolveContext
{
    public function __construct(private TenantContext $ctx) {}

    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $this->ctx->clear();
        $user = $request->user();
        $routeOrg = $request->route('organization');
        $header = (string) $request->headers->get('X-RafGo-Context', '');

        $orgUlid = null;
        if ($routeOrg !== null) {
            $orgUlid = is_string($routeOrg) ? $routeOrg : $routeOrg->ulid;
        } elseif (str_starts_with($header, 'org:')) {
            $orgUlid = substr($header, 4);
        }

        if ($orgUlid !== null) {
            $org = Organization::where('ulid', $orgUlid)->first();
            $membership = $org ? $user->memberships()->where('organization_id', $org->id)->where('status', 'active')->first() : null;
            if (! $org || ! $membership) {
                // Do not reveal whether the organization exists (REQ-TEN-004).
                throw DomainError::make('resource.not_found', 404);
            }
            $this->ctx->setOrganization($org, $membership);
            if ($routeOrg !== null && is_string($routeOrg)) {
                $request->route()->setParameter('organization', $org);
            }
        } elseif ($header === 'worker') {
            $this->ctx->setWorker();
        }

        if ($mode === 'organization' && $this->ctx->organizationId() === null) {
            throw DomainError::make('context.organization_required', 400);
        }
        if ($mode === 'worker' && ! $this->ctx->isWorker()) {
            throw DomainError::make('context.worker_required', 400);
        }

        return $next($request);
    }
}
