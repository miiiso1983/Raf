<?php

namespace App\Modules\Shared\Support;

use Closure;

/**
 * Per-request memo (Phase 7 performance, REQ-NFR-003). Bound as a scoped instance, so values live for one HTTP request or one queued
 * job and are never shared between users. Use it for lookups repeated inside list endpoints (settings, reference data,
 * per-worker facts) instead of re-querying them for every row.
 */
final class Memo
{
    private array $values = [];

    public function remember(string $key, Closure $resolve): mixed
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : ($this->values[$key] = $resolve());
    }

    public function put(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function forget(string $prefix): void
    {
        foreach (array_keys($this->values) as $k) {
            if (str_starts_with($k, $prefix)) {
                unset($this->values[$k]);
            }
        }
    }

    public static function get(): self
    {
        return app(self::class);
    }
}
