<?php

namespace App\Modules\FieldOps\Support;

use Illuminate\Support\Facades\DB;

/** Append-only log of every execution / review state change (TASK_LIFECYCLE §1). */
class Transitions
{
    public static function record(int $taskId, ?int $slotId, ?int $assignmentId, string $dimension, ?string $from, string $to, string $actorType, ?string $reason = null, ?string $note = null): void
    {
        DB::table('task_state_transitions')->insert([
            'task_id' => $taskId, 'task_slot_id' => $slotId, 'assignment_id' => $assignmentId, 'dimension' => $dimension,
            'from_state' => $from, 'to_state' => $to, 'actor_user_id' => $actorType === 'system' ? null : auth()->id(),
            'actor_type' => $actorType, 'reason_code' => $reason, 'note' => $note, 'created_at' => now(),
        ]);
    }
}
