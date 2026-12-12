<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Marketplace\Models\Campaign;
use App\Modules\Marketplace\Models\RecurringSchedule;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Services\Recurring;
use App\Modules\Marketplace\Services\Tasks;
use App\Modules\Marketplace\Support\TaskPresenter;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Multi-location campaigns (foundation, REQ-CMP-001 in Phase 5), recurring schedules and favorite workers. */
class PlanningController
{
    use Concerns;

    public function __construct(private Authorizer $authz, private TenantContext $ctx, private Tasks $tasks, private Recurring $recurring) {}

    public function storeCampaign(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $this->authz->authorizeMembership($m, 'campaigns.manage');
        $this->authz->authorizeMembership($m, 'tasks.create_draft');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'locations' => ['required', 'array', 'min:1', 'max:200'],
            'locations.*' => ['string', 'distinct'],
            'task' => ['required', 'array'],
        ] + $this->campaignTaskRules());
        $this->assertDuration($data['task']);

        return DB::transaction(function () use ($data, $m) {
            $campaign = Campaign::create([
                'organization_id' => $m->organization_id, 'name' => $data['name'], 'created_by_membership_id' => $m->id,
                'start_date' => substr($data['task']['starts_at'], 0, 10), 'end_date' => substr($data['task']['ends_at'], 0, 10),
            ]);
            $ids = [];
            foreach ($data['locations'] as $loc) {
                $ids[] = $this->tasks->createDraft($data['task'] + ['retail_location_id' => $loc], $m, 'campaign_item', ['campaign_id' => $campaign->id])->ulid;
            }

            return response()->json(['id' => $campaign->ulid, 'name' => $campaign->name, 'task_ids' => $ids], 201);
        });
    }

    /**
     * Adds draft tasks for many places to a running campaign, one per store or branch with the same terms (REQ-CMP-001).
     * A place that already has a live task in this campaign at the same start time is skipped, so repeating the step is safe.
     */
    public function addCampaignTasks(Request $request, Organization $organization, string $campaign): JsonResponse
    {
        $m = $this->ctx->membership();
        $this->authz->authorizeMembership($m, 'campaigns.manage');
        $this->authz->authorizeMembership($m, 'tasks.create_draft');
        $c = Campaign::where(['ulid' => $campaign, 'organization_id' => $organization->id])->firstOrFail();
        $data = $request->validate([
            'locations' => ['required_without:branches', 'array', 'max:200'], 'locations.*' => ['string', 'distinct'],
            'branches' => ['required_without:locations', 'array', 'max:200'], 'branches.*' => ['string', 'distinct'],
            'task' => ['required', 'array'],
        ] + $this->campaignTaskRules());
        $this->assertDuration($data['task']);
        $places = array_merge(array_map(fn ($id) => ['retail_location_id' => $id], $data['locations'] ?? []), array_map(fn ($id) => ['branch_id' => $id], $data['branches'] ?? []));
        if (! $places || count($places) > 200) {
            throw ValidationException::withMessages(['locations' => [__('validation.between.array', ['attribute' => 'locations', 'min' => 1, 'max' => 200])]]);
        }

        return DB::transaction(function () use ($c, $data, $m, $places) {
            $c = Campaign::whereKey($c->id)->lockForUpdate()->first();   // two people adding at once must see each other's drafts
            if ($c->status !== 'active') {
                throw DomainError::make('campaigns.not_active', 409);
            }
            $start = Carbon::parse($data['task']['starts_at']);
            $end = Carbon::parse($data['task']['ends_at']);
            $task = $data['task'] + ['brand_id' => $c->brand_id];
            $taken = Task::where('tasks.campaign_id', $c->id)->where('tasks.starts_at', $start->copy()->utc())->whereNotIn('tasks.posting_status', ['cancelled', 'rejected', 'expired']);
            $takenStores = (clone $taken)->join('retail_locations as r', 'r.id', '=', 'tasks.retail_location_id')->pluck('r.ulid')->flip();
            $takenBranches = (clone $taken)->whereNull('tasks.retail_location_id')->join('branches as b', 'b.id', '=', 'tasks.branch_id')->pluck('b.ulid')->flip();
            $ids = $skipped = [];
            foreach ($places as $place) {
                if (isset($place['retail_location_id']) ? isset($takenStores[$place['retail_location_id']]) : isset($takenBranches[$place['branch_id']])) {
                    $skipped[] = array_values($place)[0];

                    continue;
                }
                $ids[] = $this->tasks->createDraft($place + $task, $m, 'campaign_item', ['campaign_id' => $c->id])->ulid;
            }
            if ($ids) {
                $c->update(['start_date' => min($c->start_date->toDateString(), $start->copy()->tz('Asia/Baghdad')->toDateString()),
                    'end_date' => max($c->end_date->toDateString(), $end->copy()->tz('Asia/Baghdad')->toDateString())]);
            }

            return response()->json(['task_ids' => $ids, 'skipped' => $skipped], 201);
        });
    }

    /** Task terms shared by every place of a campaign; the place itself comes from the list. */
    private function campaignTaskRules(): array
    {
        return collect($this->taskRules(true))->except(['branch_id', 'retail_location_id', 'location', 'location.lat', 'location.lng', 'governorate_code', 'address'])
            ->mapWithKeys(fn ($r, $k) => ["task.$k" => $r])->all();
    }

    public function publishCampaign(Organization $organization, string $campaign): JsonResponse
    {
        $m = $this->ctx->membership();
        $this->authz->authorizeMembership($m, 'tasks.publish');
        $c = Campaign::where(['ulid' => $campaign, 'organization_id' => $organization->id])->firstOrFail();
        $published = $pending = 0;
        foreach (Task::where(['campaign_id' => $c->id, 'posting_status' => 'draft'])->get() as $t) {
            $r = $this->tasks->publish($t, $m);
            isset($r['approval']) ? $pending++ : $published++;
        }

        return response()->json(['published' => $published, 'pending_approval' => $pending]);
    }

    public function storeRecurring(Request $request, Organization $organization): JsonResponse
    {
        $m = $this->ctx->membership();
        $this->authz->authorizeMembership($m, 'tasks.create_draft');
        $rules = collect($this->taskRules(true))->except(['starts_at', 'ends_at'])->mapWithKeys(fn ($r, $k) => ["task.$k" => $r])->all();
        $data = $request->validate([
            'task' => ['required', 'array'],
            'weekdays' => ['required', 'array', 'min:1', 'max:7'], 'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'start_time' => ['required', 'date_format:H:i'], 'end_time' => ['required', 'date_format:H:i', 'different:start_time'],
            'start_date' => ['required', 'date', 'after_or_equal:today'], 'end_date' => ['required', 'date', 'after_or_equal:start_date', 'before:'.now()->addYear()->toDateString()],
            'auto_publish' => ['sometimes', 'boolean'],
        ] + $rules);
        if ($data['auto_publish'] ?? false) {
            $this->authz->authorizeMembership($m, 'tasks.publish');
        }
        $s = $this->recurring->create($data['task'], $data, $m);

        return response()->json($this->presentSchedule($s), 201);
    }

    public function indexRecurring(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return response()->json(['data' => RecurringSchedule::where('organization_id', $organization->id)->orderByDesc('id')->get()->map(fn ($s) => $this->presentSchedule($s))]);
    }

    public function updateRecurring(Request $request, Organization $organization, string $schedule): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.create_draft');
        $s = RecurringSchedule::where(['ulid' => $schedule, 'organization_id' => $organization->id])->firstOrFail();
        $rules = collect($this->taskRules(false))->except(['starts_at', 'ends_at'])->mapWithKeys(fn ($r, $k) => ["task.$k" => $r])->all();
        $data = $request->validate(['task' => ['sometimes', 'array'], 'start_time' => ['sometimes', 'date_format:H:i'], 'end_time' => ['sometimes', 'date_format:H:i']] + $rules);
        $times = isset($data['start_time']) || isset($data['end_time']) ? ['start_time' => $data['start_time'] ?? $s->start_time, 'end_time' => $data['end_time'] ?? $s->end_time] : null;
        $updated = $this->recurring->update($s, $data['task'] ?? [], $times);

        return response()->json($this->presentSchedule($s->fresh()) + ['occurrences_updated' => $updated]);
    }

    public function stopRecurring(Organization $organization, string $schedule): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.cancel');
        $s = RecurringSchedule::where(['ulid' => $schedule, 'organization_id' => $organization->id])->firstOrFail();
        $this->recurring->stop($s);

        return response()->json($this->presentSchedule($s->fresh()));
    }

    public function favorites(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'favorites.manage');
        $rows = DB::table('favorite_workers as f')->join('worker_profiles as w', 'w.id', '=', 'f.worker_profile_id')
            ->where('f.organization_id', $organization->id)->orderByDesc('f.created_at')->get(['w.*']);

        return response()->json(['data' => $rows->map(fn ($w) => TaskPresenter::workerPublic($w))]);
    }

    /** A worker can be a favorite only after they worked for this organization (no browsing the worker base). */
    public function addFavorite(Request $request, Organization $organization, string $worker): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'favorites.manage');
        $w = DB::table('worker_profiles')->where('ulid', $worker)->first() ?? throw DomainError::make('resource.not_found', 404);
        $worked = DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')
            ->where(['t.organization_id' => $organization->id, 'a.worker_profile_id' => $w->id])->whereIn('a.status', ['active', 'completed'])->exists();
        if (! $worked) {
            throw DomainError::make('favorites.not_worked_together', 422);
        }
        DB::table('favorite_workers')->insertOrIgnore(['organization_id' => $organization->id, 'worker_profile_id' => $w->id, 'added_by' => $request->user()->id, 'created_at' => now()]);

        return response()->json(['status' => 'added'], 201);
    }

    public function removeFavorite(Organization $organization, string $worker): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'favorites.manage');
        $id = DB::table('worker_profiles')->where('ulid', $worker)->value('id');
        DB::table('favorite_workers')->where(['organization_id' => $organization->id, 'worker_profile_id' => $id])->delete();

        return response()->json(null, 204);
    }

    private function presentSchedule(RecurringSchedule $s): array
    {
        return [
            'id' => $s->ulid, 'status' => $s->status, 'weekdays' => $s->weekdays, 'start_time' => substr($s->start_time, 0, 5), 'end_time' => substr($s->end_time, 0, 5),
            'start_date' => $s->start_date->toDateString(), 'end_date' => $s->end_date->toDateString(), 'auto_publish' => $s->auto_publish,
            'last_generated_until' => $s->last_generated_until?->toDateString(), 'template' => $s->template,
            'occurrences' => DB::table('tasks')->where('recurring_schedule_id', $s->id)->count(),
        ];
    }
}
