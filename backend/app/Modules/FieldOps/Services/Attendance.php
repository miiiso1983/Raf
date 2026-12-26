<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\FieldOps\Support\Transitions;
use App\Modules\FieldOps\Support\WorkNotices;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Models\TaskSlot;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Shared\Support\Geo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Check-in and start of work (REQ-ATT-001…008).
 *
 * GPS check-in passes when `distance − accuracy ≤ radius`. A failed GPS check never blocks the worker silently and is never
 * treated as fraud on its own: the worker can use the site's rotating QR, or a supervisor can record the arrival with a reason.
 * Each fallback is a documented exception; GPS mismatches become low-severity risk signals for review.
 */
class Attendance
{
    public function __construct(private Settings $settings, private AuditLogger $audit, private WorkNotices $notices) {}

    /**
     * @param  array{method:string, lat?:float, lng?:float, accuracy_m?:int, device_time?:string, qr_token?:string, client_uuid:string, mock_location?:bool, offline?:bool}  $in
     */
    public function checkIn(Assignment $a, array $in): array
    {
        try {
            return $this->checkInTx($a, $in);
        } finally {
            // Signals about a refused check-in must survive the rollback of that attempt.
            foreach ($this->pending as $p) {
                $this->signal(...$p);
            }
            $this->pending = [];
        }
    }

    /**
     * The worker says they have left for the site (ADR-075). Only the time is stored, never a location, and it does not
     * replace the check-in or stop the no-show timer. Safe to repeat: the first time is kept and the company is told once.
     */
    public function onTheWay(Assignment $a): array
    {
        return DB::transaction(function () use ($a) {
            [, $slot, $a] = $this->lock($a);
            if ($a->on_the_way_at) {
                return ['on_the_way_at' => $a->on_the_way_at->toIso8601String(), 'replayed' => true];
            }
            if ($a->status !== 'active' || $slot->execution_status !== 'booked' || now()->gte($a->ends_at)) {
                throw DomainError::make('work.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
            }
            if (now()->lt($this->onTheWayFrom($a))) {
                throw DomainError::make('attendance.on_the_way_too_early', 409, ['minutes' => (int) $this->settings->get('attendance.on_the_way_window_min')]);
            }
            $a->update(['on_the_way_at' => now()]);
            $worker = DB::table('worker_profiles')->where('id', $a->worker_profile_id)->first(['first_name', 'family_name']);
            $this->notices->toRequester($a, 'work.on_the_way', ['name' => $worker->first_name.' '.$worker->family_name], 'work.on_the_way:'.$a->ulid);

            return ['on_the_way_at' => $a->on_the_way_at->toIso8601String()];
        });
    }

    public function onTheWayFrom(Assignment $a): Carbon
    {
        return $a->starts_at->copy()->subMinutes((int) $this->settings->get('attendance.on_the_way_window_min'));
    }

    /** @var list<array> risk signals recorded after the transaction */
    private array $pending = [];

    private function checkInTx(Assignment $a, array $in): array
    {
        return DB::transaction(function () use ($a, $in) {
            [$task, $slot, $a] = $this->lock($a);
            $existing = DB::table('attendance_events')->where(['assignment_id' => $a->id, 'client_uuid' => $in['client_uuid']])->first();
            if ($existing) {
                return ['event' => $existing->ulid, 'execution_status' => $slot->execution_status, 'replayed' => true];
            }
            if ($a->status !== 'active' || $slot->execution_status !== 'booked') {
                throw DomainError::make('attendance.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
            }
            $early = (int) $this->settings->get('attendance.early_checkin_min', $task->organization_id);
            if (now()->lt($a->starts_at->copy()->subMinutes($early))) {
                throw DomainError::make('attendance.too_early', 409, ['minutes' => $early]);
            }
            if (now()->gte($a->ends_at)) {
                throw DomainError::make('attendance.too_late', 409);
            }

            $radius = $task->geofence_radius_m ?: (int) $this->settings->get('attendance.geofence_radius_m', $task->organization_id);
            $distance = isset($in['lat'], $in['lng']) ? $this->distance($task->id, (float) $in['lat'], (float) $in['lng']) : null;
            $accuracy = isset($in['accuracy_m']) ? (int) $in['accuracy_m'] : null;
            $within = $distance !== null && $accuracy !== null ? ($distance - $accuracy) <= $radius : null;
            $signals = [];
            if (! empty($in['mock_location'])) {
                $signals[] = 'mock_location';
            }

            if ($in['method'] === 'qr') {
                if (! $this->verifyQr($task, (string) ($in['qr_token'] ?? ''))) {
                    throw DomainError::make('attendance.invalid_qr', 422);
                }
                if ($within === false) {
                    $signals[] = 'gps_outside_geofence';
                }
            } else {
                if ($distance === null || $accuracy === null) {
                    throw DomainError::make('attendance.location_required', 422);
                }
                $maxAccuracy = (int) $this->settings->get('attendance.max_accuracy_m', $task->organization_id);
                if ($accuracy > $maxAccuracy) {
                    $this->pending[] = [$a, 'low_accuracy', 'low', ['accuracy_m' => $accuracy]];
                    throw DomainError::make('attendance.low_accuracy', 422, ['max' => $maxAccuracy], ['accuracy_m' => $accuracy, 'fallbacks' => ['qr', 'supervisor']]);
                }
                if (! $within) {
                    $this->pending[] = [$a, 'gps_outside_geofence', 'low', ['distance_m' => $distance, 'accuracy_m' => $accuracy, 'radius_m' => $radius]];
                    throw DomainError::make('attendance.outside_geofence', 422, ['distance' => $distance], ['distance_m' => $distance, 'radius_m' => $radius, 'fallbacks' => ['qr', 'supervisor']]);
                }
            }
            foreach ($signals as $s) {
                $this->signal($a, $s, $s === 'mock_location' ? 'medium' : 'low', ['distance_m' => $distance]);
            }

            $event = $this->recordEvent($a, $slot, 'check_in', $in['method'], $in, $distance, $within, $signals);

            return ['event' => $event, 'execution_status' => $this->arrive($task, $slot, $a, 'worker')];
        });
    }

    /** Supervisor records the arrival when GPS and QR both fail (REQ-ATT-004); the reason is mandatory and audited. */
    public function supervisorCheckIn(Assignment $a, string $reason): array
    {
        return DB::transaction(function () use ($a, $reason) {
            [$task, $slot, $a] = $this->lock($a);
            if ($a->status !== 'active' || $slot->execution_status !== 'booked') {
                throw DomainError::make('attendance.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
            }
            $event = $this->recordEvent($a, $slot, 'check_in', 'supervisor', ['client_uuid' => (string) Str::uuid()], null, null, [], $reason, auth()->id());
            $this->audit->record('attendance.supervisor_check_in', $a, null, ['reason' => $reason]);

            return ['event' => $event, 'execution_status' => $this->arrive($task, $slot, $a, 'requester')];
        });
    }

    /** The site confirms the worker may start; time spent waiting is the site's, not the worker's (REQ-ATT-006). */
    public function siteApprove(Assignment $a): array
    {
        return DB::transaction(function () use ($a) {
            [$task, $slot, $a] = $this->lock($a);
            if ($slot->execution_status !== 'start_approval_pending') {
                throw DomainError::make('attendance.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
            }
            $this->recordEvent($a, $slot, 'site_approval', 'supervisor', ['client_uuid' => (string) Str::uuid()], null, null, [], null, auth()->id());
            $a->update(['site_approved_at' => now(), 'work_started_at' => now()]);
            $slot->update(['execution_status' => 'in_progress']);
            Transitions::record($task->id, $slot->id, $a->id, 'execution', 'start_approval_pending', 'in_progress', 'requester', 'site_approved');
            $this->notices->toWorker($a, 'work.start_approved', [], 'work.start_approved:'.$a->ulid);

            return ['execution_status' => 'in_progress'];
        });
    }

    /** Rotating QR for the site screen: HMAC over the task and the current time window (REQ-ATT-004). */
    public function qrToken(Task $task): array
    {
        $ttl = (int) $this->settings->get('attendance.qr_ttl_sec', $task->organization_id);
        $window = intdiv(time(), $ttl);

        return ['token' => $this->sign($task, $window), 'expires_in' => $ttl - (time() % $ttl), 'ttl' => $ttl];
    }

    public function verifyQr(Task $task, string $token): bool
    {
        $ttl = (int) $this->settings->get('attendance.qr_ttl_sec', $task->organization_id);
        $window = intdiv(time(), $ttl);
        foreach ([$window, $window - 1] as $w) {   // one window of grace for a code scanned as it rotates
            if (hash_equals($this->sign($task, $w), $token)) {
                return true;
            }
        }

        return false;
    }

    private function sign(Task $task, int $window): string
    {
        $key = config('rafgo.hmac_key') ?: config('app.key');

        return $task->ulid.'.'.$window.'.'.substr(hash_hmac('sha256', 'qr|'.$task->ulid.'|'.$window, $key), 0, 32);
    }

    /** @return array{0: Task, 1: TaskSlot, 2: Assignment} locked in the booking lock order: task → slot → assignment */
    private function lock(Assignment $a): array
    {
        $task = Task::withoutGlobalScope('tenant')->whereKey($a->task_id)->lockForUpdate()->firstOrFail();
        $slot = TaskSlot::whereKey($a->task_slot_id)->lockForUpdate()->firstOrFail();

        return [$task, $slot, Assignment::whereKey($a->id)->lockForUpdate()->firstOrFail()];
    }

    private function arrive(Task $task, TaskSlot $slot, Assignment $a, string $actor): string
    {
        $next = $task->requires_site_approval ? 'start_approval_pending' : 'in_progress';
        $a->update(['arrived_at' => now()] + ($next === 'in_progress' ? ['work_started_at' => now()] : []));
        $slot->update(['execution_status' => $next]);
        Transitions::record($task->id, $slot->id, $a->id, 'execution', 'booked', 'arrived', $actor, 'check_in');
        Transitions::record($task->id, $slot->id, $a->id, 'execution', 'arrived', $next, $actor);
        $this->notices->toRequester($a, $next === 'in_progress' ? 'work.arrived' : 'work.awaiting_site_approval', [], 'work.arrived:'.$a->ulid);

        return $next;
    }

    private function recordEvent(Assignment $a, TaskSlot $slot, string $kind, string $method, array $in, ?int $distance, ?bool $within, array $signals, ?string $reason = null, ?int $approvedBy = null): string
    {
        $ulid = (string) Str::ulid();
        $point = isset($in['lat'], $in['lng']) ? Geo::point((float) $in['lat'], (float) $in['lng']) : null;
        DB::table('attendance_events')->insert([
            'ulid' => $ulid, 'task_slot_id' => $slot->id, 'assignment_id' => $a->id, 'kind' => $kind, 'method' => $method,
            'location' => $point, 'accuracy_m' => $in['accuracy_m'] ?? null, 'distance_m' => $distance, 'within_geofence' => $within,
            'device_time' => isset($in['device_time']) ? now()->parse($in['device_time'])->utc() : null, 'server_time' => now(),
            'mock_location' => ! empty($in['mock_location']), 'signals' => $signals ? json_encode($signals) : null,
            'approved_by_user_id' => $approvedBy, 'exception_reason' => $reason, 'client_uuid' => $in['client_uuid'],
            // Offline check-ins (REQ-OFF-005) are provisional until reviewed; the server time is still authoritative (REQ-ATT-003).
            'provisional' => ! empty($in['offline']),
        ]);

        return $ulid;
    }

    private function distance(int $taskId, float $lat, float $lng): int
    {
        $row = DB::selectOne(
            'SELECT ST_Distance_Sphere(location, '.Geo::fromText('?').') AS d FROM tasks WHERE id = ?',
            [sprintf('POINT(%F %F)', $lng, $lat), $taskId]
        );

        return (int) round((float) $row->d);
    }

    private function signal(Assignment $a, string $kind, string $severity, array $data): void
    {
        DB::table('risk_signals')->insert(['subject_type' => 'assignment', 'subject_id' => $a->id, 'kind' => $kind, 'severity' => $severity, 'data' => json_encode($data), 'created_at' => now()]);
    }
}
