<?php

namespace App\Modules\Audit\Services;

use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Immutable, hash-chained audit trail (REQ-AUD-001, SECURITY_POLICY §7).
 * Call inside the same DB transaction as the change it describes when possible.
 */
class AuditLogger
{
    public function record(
        string $action,
        ?object $entity = null,
        ?array $before = null,
        ?array $after = null,
        array $meta = [],
        ?int $actorUserId = null,
        ?int $contextOrgId = null,
        ?string $actorType = null,
    ): void {
        $request = request();
        $actorUserId ??= auth()->id();
        $actorType ??= $actorUserId ? 'user' : 'system';
        $contextOrgId ??= app(TenantContext::class)->organizationId();

        DB::transaction(function () use ($action, $entity, $before, $after, $meta, $actorUserId, $actorType, $contextOrgId, $request) {
            $head = DB::table('audit_chain_head')->where('id', 1)->lockForUpdate()->first();
            $row = [
                'ulid' => (string) Str::ulid(),
                'occurred_at' => now()->format('Y-m-d H:i:s.v'),
                'actor_user_id' => $actorUserId,
                'actor_type' => $actorType,
                'context_org_id' => $contextOrgId,
                'action' => $action,
                'entity_type' => $entity ? class_basename($entity) : null,
                'entity_id' => $entity?->id ?? null,
                'before' => $before !== null ? json_encode(self::redact($before), JSON_UNESCAPED_UNICODE) : null,
                'after' => $after !== null ? json_encode(self::redact($after), JSON_UNESCAPED_UNICODE) : null,
                'meta' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250, '') : null,
                'request_id' => $request?->attributes->get('request_id'),
                'prev_hash' => $head->last_hash,
            ];
            $row['hash'] = self::hashRow($row);
            $id = DB::table('audit_events')->insertGetId($row);
            DB::table('audit_chain_head')->where('id', 1)->update(['last_hash' => $row['hash'], 'last_event_id' => $id]);
        });
    }

    public static function hashRow(array $row): string
    {
        $fields = ['ulid', 'occurred_at', 'actor_user_id', 'actor_type', 'context_org_id', 'action', 'entity_type', 'entity_id', 'before', 'after', 'meta', 'prev_hash'];
        $canonical = implode("\x1f", array_map(function ($f) use ($row) {
            $v = $row[$f] ?? '';
            // MySQL JSON columns re-serialize documents (spacing, key order): hash a canonical form.
            if (in_array($f, ['before', 'after', 'meta'], true) && is_string($v) && $v !== '') {
                $v = json_encode(self::canonical(json_decode($v, true)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            return (string) $v;
        }, $fields));

        return hash('sha256', $canonical);
    }

    private static function canonical(mixed $v): mixed
    {
        if (is_array($v)) {
            if (! array_is_list($v)) {
                ksort($v, SORT_STRING);
            }

            return array_map([self::class, 'canonical'], $v);
        }

        return $v;
    }

    /** Never write secrets or raw identity numbers into the audit log. */
    private static function redact(array $data): array
    {
        foreach (['password', 'password_hash', 'code', 'code_hash', 'token', 'mfa_secret', 'id_number', 'remember_token'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = '[redacted]';
            }
        }

        return $data;
    }

    /** @return array{ok: bool, checked: int, broken_at: ?int} */
    public function verifyChain(): array
    {
        $prev = str_repeat('0', 64);
        $checked = 0;
        foreach (DB::table('audit_events')->orderBy('id')->cursor() as $e) {
            $row = (array) $e;
            $occurred = $row['occurred_at'];
            $row['occurred_at'] = substr((string) $occurred, 0, 23);
            if ($row['prev_hash'] !== $prev || self::hashRow($row) !== $row['hash']) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => $e->id];
            }
            $prev = $row['hash'];
            $checked++;
        }

        return ['ok' => true, 'checked' => $checked, 'broken_at' => null];
    }
}
