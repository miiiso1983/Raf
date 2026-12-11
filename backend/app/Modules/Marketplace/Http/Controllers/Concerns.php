<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Marketplace\Models\Task;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

trait Concerns
{
    /** Task in the current organization context (tenant scope), else 404. */
    protected function orgTask(string $ulid): Task
    {
        return Task::where('ulid', $ulid)->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    /** Task visible on the marketplace (any organization), else 404. Drafts and cancelled tasks are not public. */
    protected function publicTask(string $ulid): Task
    {
        $task = Task::withoutGlobalScope('tenant')->where('ulid', $ulid)->first();
        if (! $task || in_array($task->posting_status, ['draft', 'internal_approval_pending', 'rejected'], true)) {
            throw DomainError::make('resource.not_found', 404);
        }

        return $task;
    }

    protected function worker(Request $request): WorkerProfile
    {
        return $request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 403);
    }

    protected function taskRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$req, 'string', 'max:200'],
            'service_type' => [$req, 'string', 'exists:service_types,key'],
            'description' => ['nullable', 'string', 'max:5000'],
            'branch_id' => ['nullable', 'string'],
            'retail_location_id' => ['nullable', 'string'],
            'location' => ['nullable', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:29,38'],
            'location.lng' => ['required_with:location', 'numeric', 'between:38,49'],
            'governorate_code' => ['nullable', 'exists:governorates,code'],
            'address' => ['nullable', 'string', 'max:500'],
            'starts_at' => [$req, 'date', 'after:now'],
            'ends_at' => $creating ? ['required', 'date', 'after:starts_at'] : ['sometimes', 'date'],
            'required_workers' => [$req, 'integer', 'between:1,200'],
            'pay_per_worker_iqd' => [$req, 'integer', 'between:1,100000000'],
            'required_skills' => ['nullable', 'array', 'max:10'],
            'required_skills.*' => ['string', 'exists:skills,key'],
            'min_experience_years' => ['nullable', 'integer', 'between:0,50'],
            'min_rating' => ['nullable', 'numeric', 'between:1,5'],
            'allow_unrated' => ['sometimes', 'boolean'],
            'max_distance_m' => ['nullable', 'integer', 'between:100,500000'],
            'assignment_method' => [$req, Rule::in(Task::METHODS)],
            'payment_term' => [$req, Rule::in(Task::PAYMENT_TERMS)],
            'payment_term_days' => ['nullable', 'required_if:payment_term,custom_days', 'integer', 'between:1,90'],
            'sop_summary' => ['nullable', 'string', 'max:2000'],
            'sop_template_id' => ['nullable', 'string'],
            'requires_site_approval' => ['sometimes', 'boolean'],
            'geofence_radius_m' => ['nullable', 'integer', 'between:10,1000'],
            'photo_requirements' => ['nullable', 'array', 'max:20'],
            'photo_requirements.*' => ['string', 'max:200'],
            'is_urgent' => ['sometimes', 'boolean'],
            'brand_id' => ['nullable', 'string'],
            'product_ids' => ['nullable', 'array', 'max:100'],
            'product_ids.*' => ['string', 'distinct'],
            'required_course_ids' => ['nullable', 'array', 'max:5'],
            'required_course_ids.*' => ['string', 'distinct'],
        ];
    }

    /** Max task length 24 h (a longer job is a recurring task). */
    protected function assertDuration(array $data): void
    {
        if (isset($data['starts_at'], $data['ends_at']) && strtotime($data['ends_at']) - strtotime($data['starts_at']) > 86400) {
            throw DomainError::make('tasks.too_long', 422);
        }
    }
}
