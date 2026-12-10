<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\Task;
use App\Modules\Settings\Services\Settings;
use Illuminate\Support\Facades\DB;

/**
 * The exact terms a worker sees before taking a slot (REQ-TSK-006). The client echoes `terms_hash`
 * when booking; a mismatch means something changed since the worker looked, and booking is refused.
 */
class Terms
{
    public function __construct(private Settings $settings) {}

    public function for(Task $task): array
    {
        return [
            'task_id' => $task->ulid,
            'task_version' => (int) $task->lock_version,
            'pay_per_worker_iqd' => (int) $task->pay_per_worker_iqd,
            'currency' => 'IQD',
            'starts_at' => $task->starts_at->copy()->setTimezone('Asia/Baghdad')->toIso8601String(),
            'ends_at' => $task->ends_at->copy()->setTimezone('Asia/Baghdad')->toIso8601String(),
            'duration_min' => $task->durationMinutes(),
            'payment_term' => $task->payment_term,
            'payment_term_days' => $task->payment_term_days,
            // BR-FIN-04: due date counts from approval (Asia/Baghdad); worker confirms receipt — RafGo never holds money.
            'due_date_rule' => 'from_approval',
            'review_auto_approve_hours' => (int) $this->settings->get('review.auto_approve_hours', $task->organization_id),
            'cancellation_policy' => $this->settings->get('cancellation.policy'),
            'sop_summary' => $task->sop_summary,
            'photo_requirements' => $task->photo_requirements,
            'sop_version_id' => $task->sop_version_id ? DB::table('sop_versions')->where('id', $task->sop_version_id)->value('ulid') : null,
            'requires_site_approval' => (bool) $task->requires_site_approval,
            'money_handling' => 'direct_between_parties',
        ];
    }

    public function hash(array $terms): string
    {
        return hash('sha256', json_encode(self::canonical($terms), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonical(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v);
        }

        return array_map([self::class, 'canonical'], $v);
    }
}
