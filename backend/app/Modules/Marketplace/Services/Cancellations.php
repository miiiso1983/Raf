<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Finance\Services\Receivables;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Settings\Services\Settings;
use App\Modules\Trust\Services\Reliability;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cancellation policy engine (REQ-CAN-001): every cancelled booking gets one immutable record with the timing bucket,
 * the policy values in force, the worker reliability effect, and the requester compensation percentage.
 * Compensation is informational: RafGo records it, the parties settle directly (no wallet, no transfer).
 */
class Cancellations
{
    public function __construct(private readonly Settings $settings, private readonly Receivables $receivables) {}

    public function record(Assignment $a, string $byType, ?string $reason, bool $afterArrival = false): void
    {
        $policy = $this->settings->get('cancellation.policy');
        $notice = (int) now()->diffInMinutes($a->starts_at, false);
        $rules = collect($policy[$byType === 'worker' ? 'worker' : 'requester'] ?? [])->sortByDesc('min_notice_h')->values();
        $hit = $rules->first(fn ($r) => $notice >= $r['min_notice_h'] * 60) ?? $rules->last();
        $index = $rules->search($hit);
        $bucket = $afterArrival ? 'after_arrival' : (['early', 'late', 'very_late'][$index] ?? 'very_late');

        DB::table('cancellations')->insertOrIgnore([
            'ulid' => (string) Str::ulid(), 'assignment_id' => $a->id, 'cancelled_by_type' => $byType, 'actor_user_id' => auth()->id(),
            'timing_bucket' => $bucket, 'notice_minutes' => max(0, $notice), 'reason' => $reason,
            'policy_snapshot' => json_encode($policy), 'created_at' => now(),
            'reliability_effect' => $byType === 'worker' ? ($afterArrival ? 'major' : ($hit['reliability'] ?? null)) : null,
            'compensation_pct' => $byType === 'requester' ? ($hit['compensation_pct'] ?? null) : null,
        ]);
        if ($byType === 'worker') {
            DB::afterCommit(fn () => app(Reliability::class)->refresh((int) $a->worker_profile_id));
        }
        if ($byType === 'requester') {
            // Phase 4: the compensation becomes a receivable line the requester pays the worker directly.
            $this->receivables->onCancellation($a, (int) ($hit['compensation_pct'] ?? 0));
        }
    }
}
