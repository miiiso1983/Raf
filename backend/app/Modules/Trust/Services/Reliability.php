<?php

namespace App\Modules\Trust\Services;

use App\Modules\Settings\Services\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reliability score v1 (REQ-RAT-003, BR-REL-01/02, BUSINESS_RULES §10, ADR-046).
 * Facts only: approved work (on time / late), corrections, worker cancellations by notice bucket, confirmed no-shows.
 * Never counted: declined offers, inactivity, early cancellations, excluded events (upheld disputes), events under an open dispute.
 *
 * Each booked slot gets a value v in [0, 1]: on time 1.0, late 0.6, minus 0.2 per correction round;
 * late cancellation 0.5, very late cancellation / after arrival 0, confirmed no-show 0.
 * score = 100 × (prior_n × prior + Σ v) / (prior_n + n), over the rolling window; null when n = 0.
 */
class Reliability
{
    public const WEIGHTS = [
        'completed_on_time' => 1.0, 'completed_late' => 0.6, 'correction_needed' => -0.2,
        'worker_cancel_early' => 0.0, 'worker_cancel_late' => -0.5, 'worker_cancel_very_late' => -1.0, 'no_show_confirmed' => -2.0,
    ];

    public function __construct(private Settings $settings, private Levels $levels) {}

    /** Record any new facts for the worker (idempotent), then recompute the score, completed count and level. */
    public function refresh(int $workerId): ?float
    {
        $this->collect($workerId);
        $score = $this->score($workerId);
        $completed = DB::table('reliability_events')->where('worker_profile_id', $workerId)->whereIn('kind', ['completed_on_time', 'completed_late'])->count();
        DB::table('worker_profiles')->where('id', $workerId)->update([
            'reliability_score' => $score, 'completed_slots' => $completed, 'reliability_refreshed_at' => now(),
        ]);
        $this->levels->evaluate($workerId);

        return $score;
    }

    /** Workers with activity since their last refresh (scheduled job). */
    public function refreshDue(): int
    {
        $ids = DB::table('worker_profiles as w')
            ->whereExists(fn ($q) => $q->from('assignments as a')->whereColumn('a.worker_profile_id', 'w.id')
                ->where(fn ($q) => $q->whereNull('w.reliability_refreshed_at')->orWhereColumn('a.updated_at', '>', 'w.reliability_refreshed_at')))
            ->orWhere('w.reliability_refreshed_at', '<', now()->subDay())
            ->pluck('w.id');
        foreach ($ids as $id) {
            $this->refresh((int) $id);
        }

        return $ids->count();
    }

    public function collect(int $workerId): void
    {
        $grace = (int) $this->settings->get('reliability.late_grace_min');
        $rows = [];
        $done = DB::table('assignments as a')->join('task_slots as s', 's.id', '=', 'a.task_slot_id')
            ->where('a.worker_profile_id', $workerId)->where('s.review_status', 'approved')->whereColumn('s.current_assignment_id', 'a.id')
            ->get(['a.id', 'a.arrived_at', 'a.starts_at', 's.approved_at']);
        foreach ($done as $a) {
            $late = $a->arrived_at && strtotime($a->arrived_at) > strtotime($a->starts_at) + $grace * 60;
            $rows[] = $this->row($workerId, $late ? 'completed_late' : 'completed_on_time', 'assignment', $a->id, $a->approved_at);
        }
        $corrections = DB::table('review_actions as r')->join('assignments as a', 'a.id', '=', 'r.assignment_id')
            ->where('a.worker_profile_id', $workerId)->where('r.action', 'request_correction')->get(['r.id', 'r.created_at']);
        foreach ($corrections as $c) {
            $rows[] = $this->row($workerId, 'correction_needed', 'review_action', $c->id, $c->created_at);
        }
        $cancels = DB::table('cancellations as c')->join('assignments as a', 'a.id', '=', 'c.assignment_id')
            ->where('a.worker_profile_id', $workerId)->where('c.cancelled_by_type', 'worker')->get(['c.id', 'c.timing_bucket', 'c.created_at']);
        foreach ($cancels as $c) {
            $kind = ['early' => 'worker_cancel_early', 'late' => 'worker_cancel_late'][$c->timing_bucket] ?? 'worker_cancel_very_late';
            $rows[] = $this->row($workerId, $kind, 'cancellation', $c->id, $c->created_at);
        }
        $noShows = DB::table('assignments')->where(['worker_profile_id' => $workerId, 'status' => 'no_show'])->get(['id', 'starts_at']);
        foreach ($noShows as $a) {
            $rows[] = $this->row($workerId, 'no_show_confirmed', 'assignment', $a->id, $a->starts_at);
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('reliability_events')->insertOrIgnore($chunk);
        }
    }

    public function score(int $workerId): ?float
    {
        $prior = (float) $this->settings->get('reliability.prior');
        $priorN = (int) $this->settings->get('reliability.prior_n');
        $events = $this->countedEvents($workerId);
        $perSlot = [];
        foreach ($events as $e) {
            $key = $this->slotKey($e);
            if ($e->kind === 'worker_cancel_early') {
                continue;
            }
            if ($e->kind === 'correction_needed') {
                $perSlot[$key]['corr'] = ($perSlot[$key]['corr'] ?? 0) + (float) $e->weight;

                continue;
            }
            $base = (float) $e->weight;
            $perSlot[$key]['base'] = $base >= 0 ? $base : 1 + $base;
        }
        $n = 0;
        $sum = 0.0;
        foreach ($perSlot as $s) {
            if (! isset($s['base'])) {
                continue;   // a correction on work still under review counts once the outcome is known
            }
            $n++;
            $sum += max(0.0, min(1.0, $s['base'] + ($s['corr'] ?? 0)));
        }

        return $n === 0 ? null : round(100 * ($priorN * $prior + $sum) / ($priorN + $n), 2);
    }

    /** Events inside the window, minus exclusions and anything under an open dispute. */
    public function countedEvents(int $workerId): Collection
    {
        $days = (int) $this->settings->get('reliability.window_days');
        $openDisputeAssignments = DB::table('disputes')->where('worker_profile_id', $workerId)->whereIn('status', ['open', 'awaiting_parties', 'under_review'])
            ->whereNotNull('assignment_id')->pluck('assignment_id')->all();

        return DB::table('reliability_events as e')
            ->leftJoin('reliability_exclusions as x', 'x.reliability_event_id', '=', 'e.id')
            ->leftJoin('review_actions as ra', fn ($j) => $j->on('ra.id', '=', 'e.source_id')->where('e.source_type', 'review_action'))
            ->leftJoin('cancellations as c', fn ($j) => $j->on('c.id', '=', 'e.source_id')->where('e.source_type', 'cancellation'))
            ->where('e.worker_profile_id', $workerId)->whereNull('x.id')->where('e.occurred_at', '>=', now()->subDays($days))
            ->get(['e.id', 'e.kind', 'e.weight', 'e.source_type', 'e.source_id', 'e.occurred_at', 'ra.assignment_id as ra_assignment', 'c.assignment_id as c_assignment'])
            ->reject(fn ($e) => in_array($this->assignmentOf($e), $openDisputeAssignments, false));
    }

    public function assignmentOf(object $e): int
    {
        return (int) ($e->source_type === 'assignment' ? $e->source_id : ($e->ra_assignment ?? $e->c_assignment));
    }

    /** Explanation for the worker: counted events by kind (Passport shows this next to the score). */
    public function explain(int $workerId): array
    {
        return $this->countedEvents($workerId)->groupBy('kind')->map->count()->all();
    }

    private function slotKey(object $e): string
    {
        return 'a'.$this->assignmentOf($e);
    }

    private function row(int $workerId, string $kind, string $sourceType, int $sourceId, $at): array
    {
        return ['worker_profile_id' => $workerId, 'kind' => $kind, 'weight' => self::WEIGHTS[$kind], 'source_type' => $sourceType,
            'source_id' => $sourceId, 'occurred_at' => $at ?? now(), 'created_at' => now()];
    }
}
