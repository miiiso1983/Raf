<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Services\Approvals;
use App\Modules\Enterprise\Services\Budgets;
use App\Modules\Finance\Services\CommissionEngine;
use App\Modules\Finance\Services\CreditControl;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Models\TaskSlot;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Shared\Support\Geo;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Task drafting and the posting state machine (REQ-TSK-001..008, TASK_LIFECYCLE §2). */
class Tasks
{
    /** Fields that may change only while no slot is booked (REQ-TSK-008, REQ-OVT-002). */
    public const LOCKED_AFTER_BOOKING = ['pay_per_worker_iqd', 'starts_at', 'ends_at', 'payment_term', 'payment_term_days', 'sop_template_id', 'requires_site_approval'];

    public function __construct(private Settings $settings, private AuditLogger $audit, private CommissionEngine $commission, private CreditControl $credit,
        private Budgets $budgets, private Approvals $approvals) {}

    /**
     * @param  array  $data  validated fields; location resolved from `retail_location_id`, `branch_id` or `location`
     */
    public function createDraft(array $data, OrganizationMembership $by, string $type = 'single', array $links = []): Task
    {
        return DB::transaction(function () use ($data, $by, $type, $links) {
            $task = new Task(array_merge($this->attributes($data, $by->organization_id), $links, [
                'type' => $type === 'single' && ($data['required_workers'] ?? 1) > 1 ? 'group' : $type,
                'created_by_membership_id' => $by->id,
            ]));
            $task->organization_id = $by->organization_id;
            [$lat, $lng] = $this->resolveLocation($data, $task);
            $task->setPoint($lat, $lng);
            $task->save();
            $this->syncSlots($task);
            $this->syncProducts($task, $data);
            $this->syncCourses($task, $data);
            $this->audit->record('task.created', $task, null, ['type' => $task->type, 'title' => $task->title]);

            return $task->fresh();
        });
    }

    public function updateDraft(Task $task, array $data): Task
    {
        return DB::transaction(function () use ($task, $data) {
            $locked = Task::whereKey($task->id)->lockForUpdate()->first();
            if (! in_array($locked->posting_status, ['draft', 'published'], true)) {
                throw DomainError::make('tasks.invalid_state', 409);
            }
            if ($locked->booked_count > 0 && array_intersect(array_keys($data), self::LOCKED_AFTER_BOOKING)) {
                throw DomainError::make('tasks.locked_after_booking', 409);
            }
            if ($locked->posting_status === 'published' && isset($data['required_workers']) && $data['required_workers'] < $locked->booked_count) {
                throw DomainError::make('tasks.below_booked', 409);
            }
            $before = $locked->only(array_keys($data));
            $locked->fill($this->attributes($data, $locked->organization_id, partial: true));
            if (isset($data['retail_location_id']) || isset($data['branch_id']) || isset($data['location'])) {
                [$lat, $lng] = $this->resolveLocation($data, $locked);
                $locked->setPoint($lat, $lng);
            }
            $locked->lock_version++;   // changes the terms hash, so open booking screens must refresh
            $locked->save();
            $this->syncSlots($locked);
            $this->syncProducts($locked, $data);
            $this->syncCourses($locked, $data);
            $this->audit->record('task.updated', $locked, $before, $data);

            return $locked->fresh();
        });
    }

    /**
     * Publishes a draft, or sends it for internal approval when a workflow matches (REQ-APR-005). `$approved` is
     * used only by the approval engine after the last step approves.
     *
     * @return array{task: Task, warnings: string[], approval?: array}
     */
    public function publish(Task $task, ?OrganizationMembership $by = null, bool $approved = false): array
    {
        return DB::transaction(function () use ($task, $by, $approved) {
            $locked = Task::withoutGlobalScope('tenant')->whereKey($task->id)->lockForUpdate()->first();
            if ($locked->posting_status !== ($approved ? 'internal_approval_pending' : 'draft')) {
                throw DomainError::make('tasks.invalid_state', 409);
            }
            $org = Organization::find($locked->organization_id);
            if ($org->verification_status !== 'verified') {
                throw DomainError::make('tasks.org_not_verified', 403);
            }
            $cutoff = (int) $this->settings->get('booking.cutoff_before_start_min', $locked->organization_id);
            if ($locked->starts_at->copy()->subMinutes($cutoff)->isPast()) {
                throw DomainError::make('tasks.start_too_soon', 422, ['minutes' => $cutoff]);
            }
            // Credit check (REQ-BIL-006): estimated commission for every place must fit the available credit.
            $estimate = $this->commission->quote($locked, (int) $locked->pay_per_worker_iqd)['computed_iqd'] * (int) $locked->required_workers;
            $this->credit->assertCanPublish($locked, $estimate);
            // Budget check (REQ-TSK-007, REQ-CMP-003): the labour cost of every open place must fit each blocking budget.
            $this->budgets->assertCanPublish($locked);
            if (! $approved) {
                $by ??= OrganizationMembership::find($locked->created_by_membership_id);
                if ($req = $this->approvals->submit($locked, $by)) {
                    DB::table('tasks')->where('id', $locked->id)->update(['posting_status' => 'internal_approval_pending', 'updated_at' => now()]);
                    $this->audit->record('task.approval_requested', $locked, ['posting_status' => 'draft'], ['posting_status' => 'internal_approval_pending']);

                    return ['task' => $locked->fresh(), 'warnings' => $this->warnings($locked), 'approval' => $this->approvals->present($req, $by)];
                }
            }
            DB::table('tasks')->where('id', $locked->id)->update(['posting_status' => 'published', 'published_at' => now(), 'updated_at' => now()]);
            $this->audit->record('task.published', $locked, ['posting_status' => $locked->posting_status], ['posting_status' => 'published']);

            return ['task' => $locked->fresh(), 'warnings' => $this->warnings($locked)];
        });
    }

    public function duplicate(Task $task, OrganizationMembership $by, ?string $startsAt, ?string $endsAt): Task
    {
        $data = $task->only(['title', 'service_type_id', 'brand_id', 'description', 'branch_id', 'retail_location_id', 'address', 'governorate_id',
            'required_workers', 'pay_per_worker_iqd', 'required_skills', 'min_experience_years', 'min_rating', 'allow_unrated', 'max_distance_m',
            'assignment_method', 'payment_term', 'payment_term_days', 'sop_summary', 'photo_requirements', 'is_urgent',
            'sop_version_id', 'requires_site_approval', 'geofence_radius_m']);
        $point = $task->point();
        $data['location'] = $point;
        $data['starts_at'] = $startsAt ?? $task->starts_at->toIso8601String();
        $data['ends_at'] = $endsAt ?? $task->ends_at->toIso8601String();

        // Copies become standalone single/group drafts; campaign, route and recurring links are not copied.
        return $this->createDraft($data, $by);
    }

    /** Soft checks shown to the requester but never blocking (OD-15: soft floor only). */
    public function warnings(Task $task): array
    {
        $floor = (int) $this->settings->get('tasks.min_pay_per_hour_iqd', $task->organization_id);
        $hours = max(1, $task->durationMinutes()) / 60;

        return $floor > 0 && $task->pay_per_worker_iqd / $hours < $floor ? ['pay_below_floor'] : [];
    }

    /** Keeps one slot row per required worker while nothing is booked or held beyond the new count. */
    public function syncSlots(Task $task): void
    {
        $existing = TaskSlot::where('task_id', $task->id)->orderBy('slot_no')->get();
        for ($n = $existing->count() + 1; $n <= $task->required_workers; $n++) {
            TaskSlot::create(['task_id' => $task->id, 'slot_no' => $n, 'execution_status' => 'open']);
        }
        foreach ($existing->where('slot_no', '>', $task->required_workers) as $slot) {
            if ($slot->execution_status !== 'open') {
                throw DomainError::make('tasks.below_booked', 409);
            }
            $slot->delete();
        }
    }

    /** Optional products linked to the task (MDP §24: a task may have products or none). */
    private function syncProducts(Task $task, array $d): void
    {
        if (! array_key_exists('product_ids', $d)) {
            return;
        }
        $ids = DB::table('products')->where('organization_id', $task->organization_id)->whereIn('ulid', $d['product_ids'] ?? [])->pluck('id');
        if ($ids->count() !== count($d['product_ids'] ?? [])) {
            throw DomainError::make('catalog.invalid_product', 422);
        }
        DB::table('task_products')->where('task_id', $task->id)->delete();
        DB::table('task_products')->insert($ids->map(fn ($id) => ['task_id' => $task->id, 'product_id' => $id])->all());
    }

    /** Training a worker must have passed to book (REQ-ACD-002): the organization's own courses or published platform professional courses. */
    private function syncCourses(Task $task, array $d): void
    {
        if (! array_key_exists('required_course_ids', $d)) {
            return;
        }
        $ulids = $d['required_course_ids'] ?? [];
        $ids = DB::table('courses')->whereIn('ulid', $ulids)->where('status', 'published')
            ->where(fn ($q) => $q->where('organization_id', $task->organization_id)->orWhere(fn ($q) => $q->whereNull('organization_id')->where('kind', 'professional')))->pluck('id');
        if ($ids->count() !== count($ulids)) {
            throw DomainError::make('academy.invalid_course', 422);
        }
        DB::table('task_required_courses')->where('task_id', $task->id)->delete();
        DB::table('task_required_courses')->insert($ids->map(fn ($id) => ['task_id' => $task->id, 'course_id' => $id])->all());
    }

    private function attributes(array $d, int $orgId, bool $partial = false): array
    {
        $map = [];
        foreach (['title', 'description', 'address', 'required_workers', 'pay_per_worker_iqd', 'required_skills', 'min_experience_years', 'min_rating',
            'allow_unrated', 'max_distance_m', 'assignment_method', 'payment_term', 'payment_term_days', 'sop_summary', 'photo_requirements', 'is_urgent',
            'requires_site_approval', 'geofence_radius_m', 'sop_version_id'] as $k) {
            if (array_key_exists($k, $d)) {
                $map[$k] = $d[$k];
            }
        }
        // An explicit null on a column with a default means "no requirement" (found by the browser smoke test).
        foreach (['min_experience_years' => 0, 'allow_unrated' => true, 'is_urgent' => false] as $k => $default) {
            if (array_key_exists($k, $map) && $map[$k] === null) {
                $map[$k] = $default;
            }
        }
        if (isset($d['service_type'])) {
            $map['service_type_id'] = DB::table('service_types')->where('key', $d['service_type'])->value('id');
        } elseif (isset($d['service_type_id'])) {
            $map['service_type_id'] = $d['service_type_id'];
        }
        foreach (['starts_at', 'ends_at'] as $k) {
            if (isset($d[$k])) {
                $map[$k] = Carbon::parse($d[$k])->utc();
            }
        }
        if (array_key_exists('branch_id', $d)) {
            $map['branch_id'] = $d['branch_id'] === null ? null : (is_int($d['branch_id']) ? $d['branch_id']
                : DB::table('branches')->where(['ulid' => $d['branch_id'], 'organization_id' => $orgId])->value('id') ?? throw DomainError::make('tasks.invalid_branch', 422));
        }
        if (array_key_exists('retail_location_id', $d)) {
            $map['retail_location_id'] = $d['retail_location_id'] === null ? null : (is_int($d['retail_location_id']) ? $d['retail_location_id']
                : DB::table('retail_locations')->where('ulid', $d['retail_location_id'])->whereNull('merged_into_id')->value('id') ?? throw DomainError::make('tasks.invalid_location', 422));
        }
        if (array_key_exists('brand_id', $d)) {
            $map['brand_id'] = $d['brand_id'] === null ? null : (is_int($d['brand_id']) ? $d['brand_id']
                : DB::table('brands')->where(['ulid' => $d['brand_id'], 'organization_id' => $orgId])->value('id') ?? throw DomainError::make('catalog.invalid_brand', 422));
        }
        if (isset($d['governorate_id'])) {
            $map['governorate_id'] = $d['governorate_id'];
        }
        if (array_key_exists('sop_template_id', $d)) {
            // The latest published version of a platform template or one of this organization's own (REQ-SOP-003).
            $map['sop_version_id'] = $d['sop_template_id'] === null ? null : (DB::table('sop_templates as t')
                ->join('sop_versions as v', 'v.id', '=', 't.latest_version_id')
                ->where('t.ulid', $d['sop_template_id'])->where('v.status', 'published')
                ->where(fn ($q) => $q->whereNull('t.organization_id')->orWhere('t.organization_id', $orgId))
                ->value('v.id') ?? throw DomainError::make('sop.not_found', 422));
        }
        if (array_key_exists('requires_site_approval', $map) && $map['requires_site_approval'] === null) {
            $map['requires_site_approval'] = false;
        }

        return $map;
    }

    /** Location precedence: retail location → branch → explicit point. Governorate follows the location. */
    private function resolveLocation(array $d, Task $task): array
    {
        if ($task->retail_location_id) {
            $r = DB::table('retail_locations')->where('id', $task->retail_location_id)->selectRaw('governorate_id, address, '.Geo::latLng('location'))->first();
            $task->governorate_id = $r->governorate_id;
            $task->address ??= $r->address;

            return [(float) $r->lat, (float) $r->lng];
        }
        if ($task->branch_id) {
            $b = DB::table('branches')->where('id', $task->branch_id)->selectRaw('governorate_id, address, '.Geo::latLng('location'))->first();
            $task->governorate_id = $b->governorate_id;
            $task->address ??= $b->address;

            return [(float) $b->lat, (float) $b->lng];
        }
        if (! isset($d['location']['lat'], $d['location']['lng'])) {
            throw DomainError::make('tasks.location_required', 422);
        }
        if (isset($d['governorate_code'])) {
            $task->governorate_id = DB::table('governorates')->where('code', $d['governorate_code'])->value('id');
        }
        if (! $task->governorate_id) {
            // ADR-064: a point picked on the map without a governorate gets the nearest one.
            $task->governorate_id = DB::table('governorates')->where('code', Geo::nearestGovernorateCode((float) $d['location']['lat'], (float) $d['location']['lng']))->value('id');
        }
        if (! $task->governorate_id) {
            throw DomainError::make('tasks.location_required', 422);
        }

        return [(float) $d['location']['lat'], (float) $d['location']['lng']];
    }
}
