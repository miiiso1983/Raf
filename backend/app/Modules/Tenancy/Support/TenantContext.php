<?php

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;

/**
 * The active context of the current request (REQ-ACC-005, ARCHITECTURE §5.1).
 * Set only by ResolveContext middleware after verifying membership server-side.
 */
class TenantContext
{
    private ?string $type = null; // 'worker' | 'organization'

    private ?Organization $organization = null;

    private ?OrganizationMembership $membership = null;

    public function setWorker(): void
    {
        $this->type = 'worker';
        $this->organization = null;
        $this->membership = null;
    }

    public function setOrganization(Organization $org, ?OrganizationMembership $membership): void
    {
        $this->type = 'organization';
        $this->organization = $org;
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->type = null;
        $this->organization = null;
        $this->membership = null;
    }

    public function type(): ?string
    {
        return $this->type;
    }

    public function isWorker(): bool
    {
        return $this->type === 'worker';
    }

    public function organization(): ?Organization
    {
        return $this->organization;
    }

    public function organizationId(): ?int
    {
        return $this->organization?->id;
    }

    public function membership(): ?OrganizationMembership
    {
        return $this->membership;
    }
}
