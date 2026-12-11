<?php

namespace App\Modules\Settings\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Shared\Support\Memo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Settings engine (REQ-SET-001..003, ADR-010).
 * Business policies have NO code defaults: a missing key is an error.
 * Resolution: organization override (if the key allows it) → platform value.
 */
class Settings
{
    private const CACHE_KEY = 'rafgo.settings.v1';

    public function __construct(private AuditLogger $audit) {}

    public function get(string $key, ?int $organizationId = null): mixed
    {
        if ($organizationId) {
            $override = Memo::get()->remember("settings.org.$organizationId.$key", fn () => DB::table('organization_settings')->where(['organization_id' => $organizationId, 'key' => $key])->value('value'));
            if ($override !== null && ($this->all()[$key]['allows_org_override'] ?? false)) {
                return json_decode($override, true);
            }
        }
        $all = $this->all();
        if (! array_key_exists($key, $all)) {
            throw new \LogicException("Setting [{$key}] is not defined. Business policies must be seeded, not hard-coded.");
        }

        return $all[$key]['value'];
    }

    public function enabled(string $flag): bool
    {
        return (bool) $this->get($flag);
    }

    /** @return array<string, array{value: mixed, status: string, allows_org_override: bool}> */
    public function all(): array
    {
        return Memo::get()->remember('settings.all', fn () => Cache::rememberForever(self::CACHE_KEY, function () {
            return DB::table('settings')->get()->mapWithKeys(fn ($s) => [$s->key => [
                'value' => json_decode($s->value, true),
                'status' => $s->status,
                'allows_org_override' => (bool) $s->allows_org_override,
                'is_financial' => (bool) $s->is_financial,
                'version' => $s->version,
            ]])->all();
        }));
    }

    /**
     * Change a platform setting. Versioned + audited; never retroactive (callers snapshot values on bookings).
     * Locked flags (wallet / money transfer) cannot be enabled in release 1 (MDP §4, REQ-FIN-006).
     */
    public function set(string $key, mixed $value, string $reason, ?int $actorId = null, ?string $status = null): void
    {
        if (in_array($key, ['features.wallet', 'features.money_transfer'], true) && $value) {
            throw DomainError::make('settings.locked_by_policy', 422, ['key' => $key]);
        }
        if (trim($reason) === '') {
            throw DomainError::make('settings.reason_required', 422);
        }

        DB::transaction(function () use ($key, $value, $reason, $actorId, $status) {
            $row = DB::table('settings')->where('key', $key)->lockForUpdate()->first();
            if (! $row) {
                throw DomainError::make('settings.unknown_key', 404, ['key' => $key]);
            }
            $this->assertType($row->value_type, $value, $key);
            $newVersion = $row->version + 1;
            $newStatus = $status ?? $row->status;
            DB::table('settings')->where('id', $row->id)->update([
                'value' => json_encode($value),
                'status' => $newStatus,
                'version' => $newVersion,
                'updated_by' => $actorId,
                'updated_at' => now(),
            ]);
            DB::table('settings_history')->insert([
                'key' => $key,
                'version' => $newVersion,
                'old_value' => $row->value,
                'new_value' => json_encode($value),
                'old_status' => $row->status,
                'new_status' => $newStatus,
                'reason' => $reason,
                'changed_by' => $actorId,
                'effective_from' => now()->format('Y-m-d H:i:s.v'),
                'created_at' => now()->format('Y-m-d H:i:s.v'),
            ]);
            $this->audit->record('settings.updated', null,
                ['key' => $key, 'value' => json_decode($row->value, true), 'status' => $row->status],
                ['key' => $key, 'value' => $value, 'status' => $newStatus],
                ['reason' => $reason, 'version' => $newVersion, 'financial' => (bool) $row->is_financial],
                $actorId);
        });
        $this->flush();
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        Memo::get()->forget('settings.');
    }

    private function assertType(string $type, mixed $value, string $key): void
    {
        $ok = match ($type) {
            'int' => is_int($value),
            'decimal' => is_string($value) && preg_match('/^-?\d+(\.\d{1,4})?$/', $value),
            'bool' => is_bool($value),
            'string' => is_string($value),
            'json' => is_array($value),
            default => false,
        };
        if (! $ok) {
            throw DomainError::make('settings.invalid_type', 422, ['key' => $key, 'type' => $type]);
        }
    }
}
