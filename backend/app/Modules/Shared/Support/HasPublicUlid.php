<?php

namespace App\Modules\Shared\Support;

use Illuminate\Support\Str;

/**
 * Adds a public, non-enumerable ULID (`ulid` column) used for routing and API ids.
 * Internal BIGINT primary keys are never exposed (ADR-003).
 */
trait HasPublicUlid
{
    public static function bootHasPublicUlid(): void
    {
        static::creating(function ($model) {
            if (empty($model->ulid)) {
                $model->ulid = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
