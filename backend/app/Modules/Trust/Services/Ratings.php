<?php

namespace App\Modules\Trust\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Trust\Models\Rating;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mutual double-blind ratings (REQ-RAT-001, BR-RAT-01/02, AT-43).
 * The requester rates the worker, the worker rates the organization, after the work is approved and within the window.
 * Neither side sees the other's rating until both are in or the window closes. Only revealed, non-hidden ratings count.
 */
class Ratings
{
    public const CRITERIA = [
        'requester' => ['quality', 'punctuality', 'sop_compliance', 'conduct', 'completion'],
        'worker' => ['payment_reliability', 'instruction_clarity', 'conduct', 'working_conditions', 'approval_speed'],
    ];

    public function __construct(private Settings $settings, private AuditLogger $audit, private Notifier $notifier) {}

    /** The facts a rating needs, or null when the assignment cannot be rated (not approved). */
    public function context(int $assignmentId): ?object
    {
        return DB::table('assignments as a')->join('task_slots as s', 's.id', '=', 'a.task_slot_id')->join('tasks as t', 't.id', '=', 'a.task_id')
            ->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')
            ->where('a.id', $assignmentId)->where('s.review_status', 'approved')->whereColumn('s.current_assignment_id', 'a.id')
            ->first(['a.id as assignment_id', 'a.ulid as assignment_ulid', 's.id as slot_id', 's.approved_at', 't.id as task_id', 't.ulid as task_ulid', 't.title',
                't.organization_id', 't.branch_id', 'a.worker_profile_id', 'w.user_id as worker_user_id']);
    }

    public function windowEnds(object $ctx): Carbon
    {
        return Carbon::parse($ctx->approved_at)->addDays((int) $this->settings->get('ratings.window_days'));
    }

    public function submit(object $ctx, string $raterType, int $raterUserId, array $scores, ?string $comment): object
    {
        if (now()->greaterThan($this->windowEnds($ctx))) {
            throw DomainError::make('rating.window_closed', 409);
        }
        if ($raterType === 'requester' && $raterUserId === (int) $ctx->worker_user_id) {
            throw DomainError::make('rating.self', 403);
        }
        $criteria = self::CRITERIA[$raterType];
        $clean = [];
        foreach ($criteria as $c) {
            $v = $scores[$c] ?? null;
            if (! is_int($v) || $v < 1 || $v > 5) {
                throw DomainError::make('rating.invalid_scores', 422, [], ['criteria' => $criteria]);
            }
            $clean[$c] = $v;
        }
        $overall = round(array_sum($clean) / count($clean), 2);

        return DB::transaction(function () use ($ctx, $raterType, $raterUserId, $clean, $overall, $comment) {
            try {
                $id = DB::table('ratings')->insertGetId([
                    'ulid' => (string) Str::ulid(), 'task_slot_id' => $ctx->slot_id, 'assignment_id' => $ctx->assignment_id,
                    'organization_id' => $ctx->organization_id, 'worker_profile_id' => $ctx->worker_profile_id, 'rater_type' => $raterType,
                    'rater_user_id' => $raterUserId, 'scores' => json_encode($clean), 'overall' => $overall, 'comment' => $comment, 'submitted_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('rating.already_submitted', 409);
            }
            $this->audit->record('rating.submitted', Rating::find($id), null, ['rater_type' => $raterType, 'overall' => $overall]);
            // Both sides in → reveal both together (the other side learns nothing before that).
            $both = DB::table('ratings')->where('assignment_id', $ctx->assignment_id)->lockForUpdate()->get();
            if ($both->count() === 2) {
                $this->reveal($both->pluck('id')->all());
            }

            return DB::table('ratings')->find($id);
        });
    }

    /** Window closed: reveal whatever was submitted (BR-RAT-01). */
    public function sweep(): int
    {
        $days = (int) $this->settings->get('ratings.window_days');
        $ids = DB::table('ratings as r')->join('task_slots as s', 's.id', '=', 'r.task_slot_id')
            ->whereNull('r.revealed_at')->where('s.approved_at', '<=', now()->subDays($days))->pluck('r.id')->all();
        foreach (array_chunk($ids, 200) as $chunk) {
            DB::transaction(fn () => $this->reveal($chunk));
        }

        return count($ids);
    }

    /** @param list<int> $ids */
    public function reveal(array $ids): void
    {
        $rows = DB::table('ratings')->whereIn('id', $ids)->whereNull('revealed_at')->get();
        if ($rows->isEmpty()) {
            return;
        }
        DB::table('ratings')->whereIn('id', $rows->pluck('id'))->update(['revealed_at' => now()]);
        foreach ($rows as $r) {
            if ($r->rater_type === 'requester') {
                $this->refreshWorker((int) $r->worker_profile_id);
                $userId = (int) DB::table('worker_profiles')->where('id', $r->worker_profile_id)->value('user_id');
                $this->notifier->notify($userId, 'trust', 'rating.received', ['overall' => (float) $r->overall], 'rating.received:'.$r->ulid);
            } else {
                $this->refreshOrganization((int) $r->organization_id);
            }
        }
    }

    /** An upheld rating appeal hides the rating; the record itself stays (REQ-DSP-003). */
    public function hide(int $ratingId, int $disputeId): void
    {
        $r = DB::table('ratings')->where('id', $ratingId)->first();
        if (! $r || $r->hidden_at) {
            return;
        }
        DB::table('ratings')->where('id', $ratingId)->update(['hidden_at' => now(), 'hidden_by_dispute_id' => $disputeId]);
        $r->rater_type === 'requester' ? $this->refreshWorker((int) $r->worker_profile_id) : $this->refreshOrganization((int) $r->organization_id);
    }

    public function refreshWorker(int $workerId): void
    {
        $agg = DB::table('ratings')->where(['worker_profile_id' => $workerId, 'rater_type' => 'requester'])->whereNotNull('revealed_at')->whereNull('hidden_at')
            ->selectRaw('AVG(overall) as avg, COUNT(*) as n')->first();
        DB::table('worker_profiles')->where('id', $workerId)->update(['rating_avg' => $agg->n ? round((float) $agg->avg, 2) : null, 'rating_count' => (int) $agg->n]);
    }

    public function refreshOrganization(int $orgId): void
    {
        $agg = DB::table('ratings')->where(['organization_id' => $orgId, 'rater_type' => 'worker'])->whereNotNull('revealed_at')->whereNull('hidden_at')
            ->selectRaw('AVG(overall) as avg, COUNT(*) as n')->first();
        DB::table('organizations')->where('id', $orgId)->update(['rating_avg' => $agg->n ? round((float) $agg->avg, 2) : null, 'rating_count' => (int) $agg->n]);
    }

    /** Per-criterion averages of what a ratee may see (revealed, not hidden). */
    public function breakdown(string $raterType, string $column, int $id): array
    {
        $rows = DB::table('ratings')->where([$column => $id, 'rater_type' => $raterType])->whereNotNull('revealed_at')->whereNull('hidden_at')->pluck('scores');
        $out = [];
        foreach (self::CRITERIA[$raterType] as $c) {
            $vals = $rows->map(fn ($s) => json_decode($s, true)[$c] ?? null)->filter();
            $out[$c] = $vals->isEmpty() ? null : round($vals->avg(), 2);
        }

        return $out;
    }

    /** What the viewer may see of one rating. $viewerSide: requester | worker | staff. */
    public function present(object $r, string $viewerSide): array
    {
        $own = $viewerSide === $r->rater_type;
        $visible = $own || $viewerSide === 'staff' || ($r->revealed_at !== null && $r->hidden_at === null);

        return [
            'id' => $r->ulid, 'rater_type' => $r->rater_type, 'mine' => $own,
            'scores' => $visible ? json_decode($r->scores, true) : null, 'overall' => $visible ? (float) $r->overall : null,
            'comment' => $visible ? $r->comment : null, 'submitted_at' => Carbon::parse($r->submitted_at)->toIso8601String(),
            'revealed' => $r->revealed_at !== null, 'hidden' => $r->hidden_at !== null,
        ];
    }

    /** Both sides' status for one assignment, as seen by $viewerSide. */
    public function forAssignment(object $ctx, string $viewerSide): array
    {
        $rows = DB::table('ratings')->where('assignment_id', $ctx->assignment_id)->get()->keyBy('rater_type');
        $mineType = $viewerSide;

        return [
            'window_ends_at' => $this->windowEnds($ctx)->toIso8601String(),
            'can_rate' => $viewerSide !== 'staff' && ! isset($rows[$mineType]) && now()->lessThanOrEqualTo($this->windowEnds($ctx)),
            'criteria' => $viewerSide === 'staff' ? self::CRITERIA : self::CRITERIA[$mineType],
            'mine' => isset($rows[$mineType]) ? $this->present($rows[$mineType], $viewerSide) : null,
            'theirs' => ($other = $rows[$mineType === 'requester' ? 'worker' : 'requester'] ?? null) ? $this->present($other, $viewerSide) : null,
        ];
    }
}
