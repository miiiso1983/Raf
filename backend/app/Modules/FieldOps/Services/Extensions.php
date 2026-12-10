<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\FieldOps\Support\Transitions;
use App\Modules\FieldOps\Support\WorkNotices;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\TaskSlot;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Overtime / extension (REQ-OVT-001): original duration, extra minutes, extra pay and the new total are shown to both sides.
 * It takes effect only with the worker's consent AND an authorized requester's approval; whoever proposes gives their side.
 */
class Extensions
{
    public const EXPIRY_MIN = 30;

    public function __construct(private AuditLogger $audit, private WorkNotices $notices) {}

    public function propose(Assignment $a, string $by, int $minutes, int $extraPay): array
    {
        return DB::transaction(function () use ($a, $by, $minutes, $extraPay) {
            $slot = TaskSlot::whereKey($a->task_slot_id)->lockForUpdate()->firstOrFail();
            if ($a->status !== 'active' || ! in_array($slot->execution_status, ['arrived', 'start_approval_pending', 'in_progress'], true)) {
                throw DomainError::make('extension.invalid_state', 409);
            }
            $pay = (int) DB::table('tasks')->where('id', $a->task_id)->value('pay_per_worker_iqd');
            $accepted = (int) DB::table('extension_requests')->where(['assignment_id' => $a->id, 'status' => 'accepted'])->sum('additional_pay_iqd');
            $original = (int) $a->starts_at->diffInMinutes($a->ends_at);
            $ulid = (string) Str::ulid();
            try {
                DB::table('extension_requests')->insert([
                    'ulid' => $ulid, 'assignment_id' => $a->id, 'original_minutes' => $original, 'additional_minutes' => $minutes,
                    'original_pay_iqd' => $pay + $accepted, 'additional_pay_iqd' => $extraPay, 'new_total_iqd' => $pay + $accepted + $extraPay,
                    'requested_by_type' => $by, 'requested_by_user_id' => auth()->id(), 'status' => 'pending',
                    'requester_decided_by' => $by === 'requester' ? auth()->id() : null, 'requester_decided_at' => $by === 'requester' ? now() : null,
                    'worker_decided_at' => $by === 'worker' ? now() : null,
                    'expires_at' => now()->addMinutes(self::EXPIRY_MIN), 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw DomainError::make('extension.pending_exists', 409);
            }
            $by === 'requester'
                ? $this->notices->toWorker($a, 'extension.proposed', ['extension_id' => $ulid], 'extension:'.$ulid)
                : $this->notices->toRequester($a, 'extension.proposed', ['extension_id' => $ulid], 'extension:'.$ulid);

            return $this->present(DB::table('extension_requests')->where('ulid', $ulid)->first());
        });
    }

    /** The other side answers. $side is who is answering: worker or requester. */
    public function decide(Assignment $a, string $ulid, string $side, bool $accept): array
    {
        return DB::transaction(function () use ($a, $ulid, $side, $accept) {
            $e = DB::table('extension_requests')->where(['assignment_id' => $a->id, 'ulid' => $ulid])->lockForUpdate()->first() ?? throw DomainError::make('resource.not_found', 404);
            if ($e->status !== 'pending' || now()->gte($e->expires_at) || $e->requested_by_type === $side) {
                throw DomainError::make('extension.invalid_state', 409);
            }
            $fields = $side === 'worker' ? ['worker_decided_at' => now()] : ['requester_decided_by' => auth()->id(), 'requester_decided_at' => now()];
            if (! $accept) {
                DB::table('extension_requests')->where('id', $e->id)->update($fields + ['status' => 'declined', 'updated_at' => now()]);

                return $this->present(DB::table('extension_requests')->find($e->id));
            }
            $a = Assignment::whereKey($a->id)->lockForUpdate()->firstOrFail();
            $newEnd = $a->ends_at->copy()->addMinutes($e->additional_minutes);
            $conflict = Assignment::where(['worker_profile_id' => $a->worker_profile_id, 'status' => 'active'])->where('id', '!=', $a->id)
                ->where('starts_at', '<', $newEnd)->where('ends_at', '>', $a->ends_at)->lockForUpdate()->exists();
            if ($conflict) {
                throw DomainError::make('booking.schedule_conflict', 409);
            }
            $a->update(['ends_at' => $newEnd]);
            DB::table('extension_requests')->where('id', $e->id)->update($fields + ['status' => 'accepted', 'updated_at' => now()]);
            Transitions::record($a->task_id, $a->task_slot_id, $a->id, 'execution', null, 'extended', $side, 'extension_accepted', "+{$e->additional_minutes} min, +{$e->additional_pay_iqd} IQD");
            $this->audit->record('extension.accepted', $a, null, ['extension' => $ulid, 'minutes' => $e->additional_minutes, 'pay' => $e->additional_pay_iqd]);
            $side === 'worker'
                ? $this->notices->toRequester($a, 'extension.accepted', ['extension_id' => $ulid], 'extension.accepted:'.$ulid)
                : $this->notices->toWorker($a, 'extension.accepted', ['extension_id' => $ulid], 'extension.accepted:'.$ulid);

            return $this->present(DB::table('extension_requests')->find($e->id));
        });
    }

    public function forAssignment(Assignment $a): array
    {
        return DB::table('extension_requests')->where('assignment_id', $a->id)->orderBy('id')->get()->map(fn ($e) => $this->present($e))->all();
    }

    public function expire(): int
    {
        return DB::table('extension_requests')->where('status', 'pending')->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
    }

    private function present(object $e): array
    {
        return [
            'id' => $e->ulid, 'status' => $e->status, 'requested_by' => $e->requested_by_type,
            'original_minutes' => (int) $e->original_minutes, 'additional_minutes' => (int) $e->additional_minutes,
            'original_pay_iqd' => (int) $e->original_pay_iqd, 'additional_pay_iqd' => (int) $e->additional_pay_iqd, 'new_total_iqd' => (int) $e->new_total_iqd,
            'expires_at' => now()->parse($e->expires_at)->toIso8601String(),
        ];
    }
}
