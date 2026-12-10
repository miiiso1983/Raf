<?php

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant-private model (🔒 in DATABASE_ERD). When a request has an organization context,
 * all queries are constrained to it and new rows are stamped with it (REQ-TEN-004).
 * Platform/admin code paths that need cross-tenant reads must call ->withoutGlobalScope('tenant') explicitly.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $q) {
            $orgId = app(TenantContext::class)->organizationId();
            if ($orgId !== null) {
                $q->where($q->getModel()->getTable().'.organization_id', $orgId);
            }
        });

        static::creating(function ($model) {
            if (empty($model->organization_id)) {
                $orgId = app(TenantContext::class)->organizationId();
                if ($orgId === null) {
                    throw new \LogicException(static::class.' requires an organization context.');
                }
                $model->organization_id = $orgId;
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
