<?php

namespace App\Modules\Enterprise\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Models\Budget;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Optional budgets (REQ-CMP-002/003, AT-40). A budget is a scope (organization, branch, region, brand or campaign)
 * plus a period. Spending is an append-only ledger of bucket moves; balances are sums, never stored:
 *   reserved  = booked work not yet approved        (NULL → reserved on booking)
 *   approved  = approved work not yet paid           (reserved → approved, plus NULL → approved for overtime/compensation)
 *   paid      = worker confirmed receipt             (approved → paid)
 *   released  = reservation ended without cost      (reserved → released)
 *   available = allocated − reserved − approved − paid
 * Each move is unique per (budget, source, bucket_to), so a retried or repeated hook can never count a cost twice.
 * Costs are the worker labour cost (agreed pay + accepted overtime + cancellation compensation), the amount the
 * organization pays directly to workers. Platform commission is tracked by billing and credit limits (ADR-038).
 * Lock order: … → organization credit row → budget rows (by id) → worker.
 */
class Budgets
{
    public const SCOPES = ['organization', 'branch', 'region', 'brand', 'campaign'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function create(array $d, OrganizationMembership $by): Budget
    {
        $this->assertScope($by->organization_id, $d['scope_type'], $d['scope_id'] ?? null);
        $b = Budget::create([
            'organization_id' => $by->organization_id, 'name' => $d['name'], 'scope_type' => $d['scope_type'], 'scope_id' => $d['scope_id'] ?? null,
            'period_start' => $d['period_start'], 'period_end' => $d['period_end'], 'allocated_iqd' => $d['allocated_iqd'],
            'enforcement' => $d['enforcement'] ?? 'block', 'created_by_membership_id' => $by->id,
        ]);
        $this->audit->record('budget.created', $b, null, $b->only(['name', 'scope_type', 'scope_id', 'allocated_iqd', 'period_start', 'period_end', 'enforcement']));

        return $b;
    }

    public function update(Budget $b, array $d): Budget
    {
        return DB::transaction(function () use ($b, $d) {
            $locked = Budget::whereKey($b->id)->lockForUpdate()->first();
            $before = $locked->only(array_keys($d));
            if (isset($d['allocated_iqd'])) {
                $f = $this->figures($locked, true);
                if ($d['allocated_iqd'] < $f['committed_iqd']) {
                    throw DomainError::make('budget.below_committed', 422, ['committed' => $f['committed_iqd']]);
                }
            }
            $locked->fill($d);
            $locked->lock_version++;
            $locked->save();
            $this->audit->record('budget.updated', $locked, $before, $d);

            return $locked;
        });
    }

    /** @return array{allocated_iqd:int, reserved_iqd:int, approved_iqd:int, paid_iqd:int, released_iqd:int, committed_iqd:int, available_iqd:int} */
    public function figures(object $b, bool $locking = false): array
    {
        $q = DB::table('budget_entries')->where('budget_id', $b->id);
        if ($locking) {
            $q->sharedLock();   // see ADR-031: plain reads would use a stale snapshot after the budget lock wait
        }
        $rows = $q->selectRaw("
            COALESCE(SUM(CASE WHEN bucket_to = 'reserved' THEN amount_iqd END), 0) - COALESCE(SUM(CASE WHEN bucket_from = 'reserved' THEN amount_iqd END), 0) AS reserved,
            COALESCE(SUM(CASE WHEN bucket_to = 'approved' THEN amount_iqd END), 0) - COALESCE(SUM(CASE WHEN bucket_from = 'approved' THEN amount_iqd END), 0) AS approved,
            COALESCE(SUM(CASE WHEN bucket_to = 'paid' THEN amount_iqd END), 0) AS paid,
            COALESCE(SUM(CASE WHEN bucket_to = 'released' THEN amount_iqd END), 0) AS released")->first();
        $committed = (int) $rows->reserved + (int) $rows->approved + (int) $rows->paid;

        return ['allocated_iqd' => (int) $b->allocated_iqd, 'reserved_iqd' => (int) $rows->reserved, 'approved_iqd' => (int) $rows->approved,
            'paid_iqd' => (int) $rows->paid, 'released_iqd' => (int) $rows->released, 'committed_iqd' => $committed,
            'available_iqd' => (int) $b->allocated_iqd - $committed];
    }

    /** Active budgets whose scope and period cover the task (one task can count against several dimensions). */
    public function budgetsFor(Task $task, bool $lock = false): array
    {
        $day = Carbon::parse($task->starts_at)->setTimezone('Asia/Baghdad')->toDateString();
        $regionId = $task->branch_id ? DB::table('branches')->where('id', $task->branch_id)->value('region_id') : null;
        $q = DB::table('budgets')->where(['organization_id' => $task->organization_id, 'status' => 'active'])
            ->where('period_start', '<=', $day)->where('period_end', '>=', $day)
            ->where(function ($w) use ($task, $regionId) {
                $w->where('scope_type', 'organization');
                foreach (['branch' => $task->branch_id, 'region' => $regionId, 'brand' => $task->brand_id, 'campaign' => $task->campaign_id] as $type => $id) {
                    if ($id) {
                        $w->orWhere(fn ($x) => $x->where(['scope_type' => $type, 'scope_id' => $id]));
                    }
                }
            })->orderBy('id');
        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->get()->all();
    }

    /** Publish check (REQ-TSK-007): required_workers × pay must fit every blocking budget. Nothing is reserved yet. */
    public function assertCanPublish(Task $task): array
    {
        $need = (int) $task->pay_per_worker_iqd * (int) ($task->required_workers - $task->booked_count);

        return $this->check($task, $need, 'publish');
    }

    /** Inside the booking transaction: reserve the agreed pay against every covering budget. */
    public function reserve(Task $task, Assignment $a): void
    {
        $amount = (int) $task->pay_per_worker_iqd;
        $budgets = $this->check($task, $amount, 'booking');
        foreach ($budgets as $b) {
            $this->move($b->id, null, 'reserved', $amount, 'assignment', $a->id);
        }
    }

    /** Booking ended without cost (cancellation, no-show, rejection). */
    public function release(int $assignmentId): void
    {
        foreach ($this->openReservations($assignmentId) as $budgetId => $amount) {
            $this->move($budgetId, 'reserved', 'released', $amount, 'assignment', $assignmentId);
        }
    }

    /** Work approved or compensation owed: the reservation turns into approved cost; any difference (overtime) is added. */
    public function approve(int $assignmentId, int $receivableId, int $totalIqd): void
    {
        $reserved = $this->openReservations($assignmentId);
        foreach ($reserved as $budgetId => $amount) {
            $this->move($budgetId, 'reserved', 'approved', min($amount, $totalIqd), 'assignment', $assignmentId);
            if ($amount > $totalIqd) {
                $this->move($budgetId, 'reserved', 'released', $amount - $totalIqd, 'assignment', $assignmentId);
            }
            if ($totalIqd > $amount) {
                $this->move($budgetId, null, 'approved', $totalIqd - $amount, 'receivable', $receivableId);
            }
        }
    }

    /** Compensation on a requester cancellation: the reservation is released and the compensation is approved cost. */
    public function compensate(int $assignmentId, int $receivableId, int $amount): void
    {
        foreach ($this->openReservations($assignmentId) as $budgetId => $reserved) {
            $this->move($budgetId, 'reserved', 'released', $reserved, 'assignment', $assignmentId);
            if ($amount > 0) {
                $this->move($budgetId, null, 'approved', $amount, 'receivable', $receivableId);
            }
        }
    }

    /** The worker confirmed receipt in full: approved cost becomes paid cost. */
    public function paid(int $assignmentId, int $receivableId): void
    {
        $budgetIds = DB::table('budget_entries')->where(fn ($q) => $q->where(['source_type' => 'assignment', 'source_id' => $assignmentId])
            ->orWhere(fn ($x) => $x->where(['source_type' => 'receivable', 'source_id' => $receivableId])))
            ->where('bucket_to', 'approved')->distinct()->pluck('budget_id');
        foreach ($budgetIds as $budgetId) {
            $approved = (int) DB::table('budget_entries')->where(['budget_id' => $budgetId, 'bucket_to' => 'approved'])
                ->where(fn ($q) => $q->where(['source_type' => 'assignment', 'source_id' => $assignmentId])
                    ->orWhere(fn ($x) => $x->where(['source_type' => 'receivable', 'source_id' => $receivableId])))->sum('amount_iqd');
            $this->move($budgetId, 'approved', 'paid', $approved, 'receivable', $receivableId);
        }
    }

    public function present(object $b, bool $detail = false): array
    {
        $out = [
            'id' => $b->ulid, 'name' => $b->name, 'scope_type' => $b->scope_type, 'scope' => $this->scopeLabel($b),
            'period_start' => Carbon::parse($b->period_start)->toDateString(), 'period_end' => Carbon::parse($b->period_end)->toDateString(),
            'enforcement' => $b->enforcement, 'status' => $b->status, 'lock_version' => (int) $b->lock_version,
        ] + $this->figures($b);
        if ($detail) {
            $out['entries'] = DB::table('budget_entries as e')->where('e.budget_id', $b->id)
                ->leftJoin('assignments as a', fn ($j) => $j->on('a.id', '=', 'e.source_id')->where('e.source_type', 'assignment'))
                ->leftJoin('worker_receivables as r', fn ($j) => $j->on('r.id', '=', 'e.source_id')->where('e.source_type', 'receivable'))
                ->leftJoin('tasks as t', 't.id', '=', DB::raw('COALESCE(a.task_id, (SELECT task_id FROM assignments WHERE assignments.id = r.assignment_id))'))
                ->orderByDesc('e.id')->limit(200)
                ->get(['e.bucket_from', 'e.bucket_to', 'e.amount_iqd', 'e.source_type', 'e.created_at', 't.ulid as task_id', 't.title as task_title'])
                ->map(fn ($e) => ['from' => $e->bucket_from, 'to' => $e->bucket_to, 'amount_iqd' => (int) $e->amount_iqd, 'source' => $e->source_type,
                    'task_id' => $e->task_id, 'task_title' => $e->task_title, 'at' => Carbon::parse($e->created_at)->toIso8601String()])->all();
        }

        return $out;
    }

    private function check(Task $task, int $amount, string $stage): array
    {
        $budgets = $this->budgetsFor($task, true);
        foreach ($budgets as $b) {
            $f = $this->figures($b, true);
            if ($b->enforcement === 'block' && $amount > $f['available_iqd']) {
                throw DomainError::make('budget.insufficient', 422, ['name' => $b->name, 'available' => max(0, $f['available_iqd'])],
                    ['budget_id' => $b->ulid, 'available_iqd' => $f['available_iqd'], 'required_iqd' => $amount, 'stage' => $stage]);
            }
        }

        return $budgets;
    }

    /** @return array<int,int> budget_id => amount still reserved for this assignment */
    private function openReservations(int $assignmentId): array
    {
        $rows = DB::table('budget_entries')->where(['source_type' => 'assignment', 'source_id' => $assignmentId])
            ->groupBy('budget_id')->selectRaw("budget_id,
                COALESCE(SUM(CASE WHEN bucket_to = 'reserved' THEN amount_iqd END), 0) - COALESCE(SUM(CASE WHEN bucket_from = 'reserved' THEN amount_iqd END), 0) AS open")
            ->get();
        $out = [];
        foreach ($rows as $r) {
            if ((int) $r->open > 0) {
                $out[(int) $r->budget_id] = (int) $r->open;
            }
        }
        if ($out) {
            DB::table('budgets')->whereIn('id', array_keys($out))->orderBy('id')->lockForUpdate()->get(['id']);
        }

        return $out;
    }

    private function move(int $budgetId, ?string $from, string $to, int $amount, string $sourceType, int $sourceId): void
    {
        if ($amount <= 0) {
            return;
        }
        DB::table('budget_entries')->insertOrIgnore([
            'budget_id' => $budgetId, 'bucket_from' => $from, 'bucket_to' => $to, 'amount_iqd' => $amount,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'created_at' => now(),
        ]);
    }

    private function assertScope(int $orgId, string $type, ?int $id): void
    {
        $table = ['branch' => 'branches', 'region' => 'regions', 'brand' => 'brands', 'campaign' => 'campaigns'][$type] ?? null;
        if ($type === 'organization' ? $id !== null : ! $table || ! $id || ! DB::table($table)->where(['id' => $id, 'organization_id' => $orgId])->exists()) {
            throw DomainError::make('budget.invalid_scope', 422);
        }
    }

    private function scopeLabel(object $b): ?string
    {
        return match ($b->scope_type) {
            'branch' => $this->jsonName(DB::table('branches')->where('id', $b->scope_id)->value('name')),
            'region' => $this->jsonName(DB::table('regions')->where('id', $b->scope_id)->value('name')),
            'brand' => DB::table('brands')->where('id', $b->scope_id)->value('name'),
            'campaign' => DB::table('campaigns')->where('id', $b->scope_id)->value('name'),
            default => null,
        };
    }

    private function jsonName(?string $json): ?string
    {
        $n = $json ? json_decode($json, true) : null;

        return is_array($n) ? ($n[app()->getLocale()] ?? $n['ar'] ?? reset($n)) : $json;
    }
}
