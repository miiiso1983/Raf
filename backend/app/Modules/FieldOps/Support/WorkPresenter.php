<?php

namespace App\Modules\FieldOps\Support;

use App\Modules\Enterprise\Services\Catalog;
use App\Modules\FieldOps\Services\Evidence;
use App\Modules\FieldOps\Services\Extensions;
use App\Modules\FieldOps\Services\Work;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Support\TaskPresenter;
use Illuminate\Support\Facades\DB;

/** One booking's field work: the frozen SOP, status on both machines, evidence, answers, attendance and review history. */
class WorkPresenter
{
    public function __construct(private Work $work, private Evidence $evidence, private Extensions $extensions) {}

    public function present(Assignment $a, bool $requester): array
    {
        $task = Task::withoutGlobalScope('tenant')->withCoordinates()->whereKey($a->task_id)->firstOrFail();
        $slot = DB::table('task_slots')->where('id', $a->task_slot_id)->first();
        $response = DB::table('form_responses')->where('assignment_id', $a->id)->whereIn('status', ['draft', 'submitted'])->orderByDesc('id')->first();
        $lastCorrection = DB::table('review_actions')->where(['assignment_id' => $a->id, 'action' => 'request_correction'])->orderByDesc('id')->first();
        $worker = DB::table('worker_profiles as w')->join('users as u', 'u.id', '=', 'w.user_id')->where('w.id', $a->worker_profile_id)->first(['w.ulid', 'w.first_name', 'w.family_name', 'u.phone_e164']);

        $out = [
            'id' => $a->ulid,
            'status' => $a->status,
            'task' => TaskPresenter::card($task) + ['requires_site_approval' => (bool) $task->requires_site_approval, 'sop_summary' => $task->sop_summary, 'photo_requirements' => $task->photo_requirements ?? []],
            'starts_at' => $a->starts_at->toIso8601String(),
            'ends_at' => $a->ends_at->toIso8601String(),
            'execution_status' => $slot->execution_status,
            'review_status' => $slot->review_status,
            'review_version' => (int) $slot->review_version,
            'review_due_at' => $slot->review_due_at ? now()->parse($slot->review_due_at)->toIso8601String() : null,
            'correction_rounds' => (int) $slot->correction_rounds,
            'correction' => $lastCorrection && $slot->review_status === 'correction_requested'
                ? ['items' => json_decode((string) $lastCorrection->items, true) ?? [], 'reason' => $lastCorrection->note] : null,
            'products' => $this->products($a),
            'sop' => $this->work->schema($a),
            'answers' => $response ? json_decode($response->answers, true) : (object) [],
            'answers_status' => $response?->status,
            'evidence' => $this->evidence->list($a, withUrls: true),
            'timeline' => [
                'scheduled_start' => $a->starts_at->toIso8601String(), 'arrived_at' => $a->arrived_at?->toIso8601String(),
                'site_approved_at' => $a->site_approved_at?->toIso8601String(), 'work_started_at' => $a->work_started_at?->toIso8601String(),
                'work_ended_at' => $a->work_ended_at?->toIso8601String(), 'submitted_at' => $a->submitted_at?->toIso8601String(),
                'approved_at' => $slot->approved_at ? now()->parse($slot->approved_at)->toIso8601String() : null,
            ],
            'extensions' => $this->extensions->forAssignment($a),
        ];
        if ($requester) {
            $out['worker'] = ['id' => $worker->ulid, 'name' => $worker->first_name.' '.$worker->family_name,
                'phone' => in_array($a->status, ['active', 'completed'], true) ? $worker->phone_e164 : null];
            $out['attendance'] = DB::table('attendance_events')->where('assignment_id', $a->id)->orderBy('id')->get()
                ->map(fn ($e) => ['kind' => $e->kind, 'method' => $e->method, 'distance_m' => $e->distance_m, 'accuracy_m' => $e->accuracy_m,
                    'within_geofence' => $e->within_geofence === null ? null : (bool) $e->within_geofence, 'server_time' => now()->parse($e->server_time)->toIso8601String(),
                    'provisional' => (bool) $e->provisional, 'exception_reason' => $e->exception_reason])->all();
            $evidenceIds = DB::table('task_evidence')->where('assignment_id', $a->id)->pluck('id');
            $out['risk_signals'] = DB::table('risk_signals')
                ->where(fn ($q) => $q->where(['subject_type' => 'assignment', 'subject_id' => $a->id])->orWhere(fn ($w) => $w->where('subject_type', 'evidence')->whereIn('subject_id', $evidenceIds)))
                ->orderBy('id')->get(['kind', 'severity', 'created_at'])->map(fn ($s) => (array) $s)->all();
            $out['alerts'] = $response ? DB::table('form_alerts')->where('form_response_id', $response->id)->get(['rule_key', 'severity', 'data'])
                ->map(fn ($r) => ['rule_key' => $r->rule_key, 'severity' => $r->severity, 'message' => json_decode((string) $r->data, true)['message'] ?? null])->all() : [];
            $out['reviews'] = DB::table('review_actions')->where('assignment_id', $a->id)->orderBy('id')->get(['action', 'note', 'items', 'round', 'created_at'])
                ->map(fn ($r) => ['action' => $r->action, 'note' => $r->note, 'items' => json_decode((string) $r->items, true), 'round' => (int) $r->round, 'at' => $r->created_at])->all();
        }

        return $out;
    }

    /** What to put on the shelf and how (REQ-PRD-001). Photos and shelf plans only while the booking stands. */
    private function products(Assignment $a): array
    {
        if (! in_array($a->status, ['active', 'completed'], true)) {
            return [];
        }

        return DB::table('task_products as tp')->join('products as p', 'p.id', '=', 'tp.product_id')->where('tp.task_id', $a->task_id)->orderBy('p.name')
            ->get(['p.ulid', 'p.sku', 'p.name', 'p.packaging', 'p.display_instructions', 'p.image_path', 'p.planogram_path'])
            ->map(fn ($p) => ['id' => $p->ulid, 'sku' => $p->sku, 'name' => $p->name, 'packaging' => $p->packaging, 'display_instructions' => $p->display_instructions,
                'image_url' => Catalog::imageUrl($p), 'has_planogram' => (bool) $p->planogram_path])->all();
    }
}
