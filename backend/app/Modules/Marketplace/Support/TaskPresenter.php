<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Academy\Services\Academy;
use App\Modules\Finance\Services\PaymentTrack;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Shared\Support\Memo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Two projections of a task: the requester's full view and the public card workers see.
 * Workers never see internal fields (creator, approvals, budgets); requesters never see worker phones before booking (REQ-MSG-002).
 */
class TaskPresenter
{
    /** Loads open-slot counts, required courses and company payment records for many tasks at once, before calling card() in a loop. */
    public static function preload(iterable $tasks): void
    {
        $ids = collect($tasks)->pluck('id')->all();
        if (! $ids) {
            return;
        }
        $open = DB::table('task_slots')->whereIn('task_id', $ids)->where('execution_status', 'open')->groupBy('task_id')->selectRaw('task_id, COUNT(*) n')->pluck('n', 'task_id');
        foreach ($ids as $id) {
            Memo::get()->put("task.open_slots.$id", (int) ($open[$id] ?? 0));
        }
        Academy::preloadRequired($ids);
        app(PaymentTrack::class)->preload(collect($tasks)->pluck('organization_id')->unique()->values()->all());
    }

    public static function card(Task $task, ?int $distanceM = null): array
    {
        $point = isset($task->lat) ? ['lat' => (float) $task->lat, 'lng' => (float) $task->lng] : $task->point();
        $memo = Memo::get();
        $org = $memo->remember("org.card.{$task->organization_id}", fn () => DB::table('organizations')->where('id', $task->organization_id)->first(['trade_name', 'verification_status', 'rating_avg', 'rating_count']));
        $retail = $task->retail_location_id ? DB::table('retail_locations')->where('id', $task->retail_location_id)->first(['ulid', 'retail_code', 'name']) : null;

        return [
            'id' => $task->ulid,
            'type' => $task->type,
            'title' => $task->title,
            'service_type' => $memo->remember("service_type.key.{$task->service_type_id}", fn () => DB::table('service_types')->where('id', $task->service_type_id)->value('key')),
            'is_urgent' => (bool) $task->is_urgent,
            'organization' => ['name' => json_decode($org->trade_name, true), 'verified' => $org->verification_status === 'verified',
                // What a worker needs to trust the company before booking (REQ-RAT-004): revealed ratings and the payment record.
                'rating' => ['average' => $org->rating_avg !== null ? (float) $org->rating_avg : null, 'count' => (int) $org->rating_count],
                'payment' => app(PaymentTrack::class)->forOrganization((int) $task->organization_id)],
            'retail_location' => $retail ? ['id' => $retail->ulid, 'retail_code' => $retail->retail_code, 'name' => json_decode($retail->name, true)] : null,
            'location' => ['lat' => round($point['lat'], 6), 'lng' => round($point['lng'], 6)],
            'address' => $task->address,
            'governorate_code' => $memo->remember("governorate.code.{$task->governorate_id}", fn () => DB::table('governorates')->where('id', $task->governorate_id)->value('code')),
            'starts_at' => $task->starts_at->toIso8601String(),
            'ends_at' => $task->ends_at->toIso8601String(),
            'duration_min' => $task->durationMinutes(),
            'pay_per_worker_iqd' => (int) $task->pay_per_worker_iqd,
            'required_workers' => $task->required_workers,
            'open_slots' => (int) $memo->remember("task.open_slots.{$task->id}", fn () => DB::table('task_slots')->where(['task_id' => $task->id, 'execution_status' => 'open'])->count()),
            'assignment_method' => $task->assignment_method,
            'required_skills' => $task->required_skills ?? [],
            'min_experience_years' => $task->min_experience_years,
            'payment_term' => $task->payment_term,
            'posting_status' => $task->posting_status,
            'distance_m' => $distanceM,
        ];
    }

    public static function full(Task $task): array
    {
        $slots = DB::table('task_slots')->where('task_id', $task->id)->orderBy('slot_no')->get(['ulid', 'slot_no', 'execution_status']);
        $assignments = DB::table('assignments as a')->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')->join('users as u', 'u.id', '=', 'w.user_id')
            ->join('task_slots as s', 's.id', '=', 'a.task_slot_id')
            ->where('a.task_id', $task->id)->orderBy('a.id')
            ->get(['a.ulid', 'a.status', 'a.method', 'a.booked_at', 'a.cancelled_at', 'a.on_the_way_at', 'w.ulid as worker_id', 'w.first_name', 'w.family_name', 'u.phone_e164',
                's.execution_status', 's.review_status', 's.current_assignment_id', 'a.id as assignment_pk']);
        $sop = $task->sop_version_id ? DB::table('sop_versions as v')->join('sop_templates as t', 't.id', '=', 'v.sop_template_id')
            ->where('v.id', $task->sop_version_id)->first(['t.ulid', 't.name', 'v.version']) : null;

        return self::card($task) + [
            'description' => $task->description,
            'branch_id' => $task->branch_id ? DB::table('branches')->where('id', $task->branch_id)->value('ulid') : null,
            'booked_count' => $task->booked_count,
            'min_rating' => $task->min_rating,
            'allow_unrated' => (bool) $task->allow_unrated,
            'max_distance_m' => $task->max_distance_m,
            'payment_term_days' => $task->payment_term_days,
            'sop_summary' => $task->sop_summary,
            'photo_requirements' => $task->photo_requirements,
            'sop_template' => $sop ? ['id' => $sop->ulid, 'name' => json_decode($sop->name, true), 'version' => (int) $sop->version] : null,
            'requires_site_approval' => (bool) $task->requires_site_approval,
            'geofence_radius_m' => $task->geofence_radius_m,
            'published_at' => $task->published_at?->toIso8601String(),
            'cancelled_at' => $task->cancelled_at?->toIso8601String(),
            'cancel_reason' => $task->cancel_reason,
            'campaign_id' => $task->campaign_id ? DB::table('campaigns')->where('id', $task->campaign_id)->value('ulid') : null,
            'recurring_schedule_id' => $task->recurring_schedule_id ? DB::table('recurring_schedules')->where('id', $task->recurring_schedule_id)->value('ulid') : null,
            'route_stops' => $task->route_id ? DB::table('route_stops as s')->join('retail_locations as r', 'r.id', '=', 's.retail_location_id')
                ->where('s.route_id', $task->route_id)->orderBy('s.sequence')
                ->get(['s.sequence', 's.planned_duration_min', 'r.ulid as retail_location_id', 'r.retail_code', 'r.name'])
                ->map(fn ($r) => ['sequence' => $r->sequence, 'planned_duration_min' => $r->planned_duration_min, 'retail_location_id' => $r->retail_location_id, 'retail_code' => $r->retail_code, 'name' => json_decode($r->name, true)]) : [],
            'slots' => $slots->map(fn ($s) => ['id' => $s->ulid, 'slot_no' => $s->slot_no, 'status' => $s->execution_status]),
            'assignments' => $assignments->map(fn ($a) => [
                'id' => $a->ulid, 'status' => $a->status, 'method' => $a->method, 'booked_at' => $a->booked_at, 'cancelled_at' => $a->cancelled_at,
                'on_the_way_at' => $a->on_the_way_at ? Carbon::parse($a->on_the_way_at, 'UTC')->toIso8601String() : null,
                // Field status applies to the slot's current booking only; earlier (cancelled) bookings keep their own status.
                'execution_status' => $a->current_assignment_id === $a->assignment_pk ? $a->execution_status : null,
                'review_status' => $a->current_assignment_id === $a->assignment_pk ? $a->review_status : null,
                'worker' => ['id' => $a->worker_id, 'name' => $a->first_name.' '.$a->family_name,
                    // Contact only for a live or finished booking (REQ-MSG-002).
                    'phone' => in_array($a->status, ['active', 'completed'], true) ? $a->phone_e164 : null],
            ]),
            'pending_offers' => DB::table('offers as o')->join('worker_profiles as w', 'w.id', '=', 'o.worker_profile_id')
                ->where(['o.task_id' => $task->id, 'o.status' => 'pending'])
                ->get(['o.ulid', 'o.kind', 'o.expires_at', 'w.ulid as worker_id', 'w.first_name'])
                ->map(fn ($o) => ['id' => $o->ulid, 'kind' => $o->kind, 'expires_at' => $o->expires_at, 'worker' => ['id' => $o->worker_id, 'name' => $o->first_name]]),
            'applications_count' => DB::table('applications')->where(['task_id' => $task->id, 'status' => 'submitted'])->count(),
            'brand' => $task->brand_id ? DB::table('brands')->where('id', $task->brand_id)->first(['ulid as id', 'name']) : null,
            'products' => DB::table('task_products as tp')->join('products as p', 'p.id', '=', 'tp.product_id')->where('tp.task_id', $task->id)
                ->orderBy('p.name')->get(['p.ulid as id', 'p.sku', 'p.name', 'p.barcode']),
            'approval' => ($req = DB::table('approval_requests')->where(['subject_type' => 'task', 'subject_id' => $task->id])->orderByDesc('id')->first(['ulid', 'status', 'reason', 'current_step']))
                ? ['id' => $req->ulid, 'status' => $req->status, 'reason' => $req->reason, 'current_step' => $req->current_step] : null,
            'required_courses' => self::requiredCourses($task->id),
        ];
    }

    /** Worker as shown to requesters before booking: no phone, no exact location, no ID data. */
    public static function requiredCourses(int $taskId): array
    {
        return DB::table('task_required_courses as r')->join('courses as c', 'c.id', '=', 'r.course_id')->where('r.task_id', $taskId)
            ->get(['c.ulid', 'c.title', 'c.kind'])->map(fn ($c) => ['id' => $c->ulid, 'title' => json_decode($c->title, true), 'kind' => $c->kind])->all();
    }

    public static function workerPublic(object $w): array
    {
        return [
            'id' => $w->ulid,
            'name' => $w->first_name.' '.mb_substr($w->family_name, 0, 1).'.',
            'level' => $w->level,
            'experience_years' => (int) $w->experience_years,
            'rating_avg' => $w->rating_avg !== null ? (float) $w->rating_avg : null,
            'rating_count' => (int) $w->rating_count,
            'completed_slots' => (int) $w->completed_slots,
            'is_new' => $w->rating_avg === null,
            'skills' => DB::table('worker_skills as ws')->join('skills as s', 's.id', '=', 'ws.skill_id')->where('ws.worker_profile_id', $w->id)->pluck('s.key'),
        ];
    }
}
