<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Academy\Services\Academy;
use App\Modules\Marketplace\Models\Application;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\Offer;
use App\Modules\Marketplace\Models\Task;
use App\Modules\Marketplace\Services\Booking;
use App\Modules\Marketplace\Services\Eligibility;
use App\Modules\Marketplace\Services\MatchScorer;
use App\Modules\Marketplace\Services\Terms;
use App\Modules\Marketplace\Support\TaskPresenter;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Shared\Support\Geo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Worker side: feed, terms, booking, applications, offers, own bookings (calendar). */
class WorkerMarketController
{
    use Concerns;

    /** Distances the app offers in its filter; the feed suggests the next one when nothing is near. */
    private const DISTANCE_STEPS_M = [5000, 15000, 30000, 50000, 100000];

    /** Filter days are calendar days in Iraq. */
    private const TIMEZONE = 'Asia/Baghdad';

    public function __construct(private Booking $booking, private Terms $terms, private Eligibility $eligibility, private MatchScorer $scorer, private Settings $settings) {}

    /**
     * Nearby suitable tasks (REQ-MAT-002). Distance is measured from `near` when the worker shares it for this search,
     * otherwise from their private home point (never returned). Sorted by match score.
     * Optional filters: lowest pay, days (Baghdad calendar days, inclusive) and service types. When nothing matches,
     * `meta.wider` names the nearest larger distance that has matching tasks, so the app can offer it (ADR-070).
     */
    public function feed(Request $request): JsonResponse
    {
        $worker = $this->worker($request);
        $data = $request->validate([
            'near' => ['nullable', 'regex:/^-?\d+(\.\d+)?,-?\d+(\.\d+)?$/'],
            'radius_m' => ['nullable', 'integer', 'between:500,100000'],
            'governorate_code' => ['nullable', 'exists:governorates,code'],
            'min_pay_iqd' => ['nullable', 'integer', 'between:0,100000000'],
            'day_from' => ['nullable', 'date_format:Y-m-d'],
            'day_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('day_from') ? ['after_or_equal:day_from'] : [])],
            'service_types' => ['nullable', 'array', 'max:20'],
            'service_types.*' => ['string', 'exists:service_types,key'],
        ]);
        $radius = (int) ($data['radius_m'] ?? $this->settings->get('matching.feed_radius_m'));
        if (isset($data['near'])) {
            [$lat, $lng] = array_map('floatval', explode(',', $data['near']));
            [$originSql, $binding] = [Geo::fromText('?'), sprintf('POINT(%F %F)', $lng, $lat)];
        } else {
            [$originSql, $binding] = ['(SELECT home_location FROM worker_profiles WHERE id = ?)', $worker->id];
        }
        $q = Task::withoutGlobalScope('tenant')->withCoordinates()
            ->selectRaw("ROUND(ST_Distance_Sphere(tasks.location, {$originSql})) AS distance_m", [$binding])
            ->where('posting_status', 'published')->whereIn('assignment_method', ['instant', 'application'])
            ->where('starts_at', '>', now())->whereColumn('booked_count', '<', 'required_workers')
            // ADR-068: demo (store-review) tasks only for demo workers, real tasks only for real workers.
            ->whereExists(fn ($s) => $s->from('organizations as o')->whereColumn('o.id', 'tasks.organization_id')->where('o.is_demo', (bool) $worker->is_demo));
        if (isset($data['min_pay_iqd'])) {
            $q->where('pay_per_worker_iqd', '>=', (int) $data['min_pay_iqd']);
        }
        if (isset($data['day_from'])) {
            $q->where('starts_at', '>=', Carbon::parse($data['day_from'], self::TIMEZONE)->startOfDay()->utc());
        }
        if (isset($data['day_to'])) {
            $q->where('starts_at', '<', Carbon::parse($data['day_to'], self::TIMEZONE)->addDay()->startOfDay()->utc());
        }
        if (! empty($data['service_types'])) {
            $q->whereIn('service_type_id', DB::table('service_types')->whereIn('key', $data['service_types'])->pluck('id'));
        }
        $anyDistance = clone $q;
        if (isset($data['governorate_code'])) {
            $q->where('governorate_id', DB::table('governorates')->where('code', $data['governorate_code'])->value('id'));
        } else {
            $q->having('distance_m', '<=', $radius);
        }
        $items = [];
        $tasks = $q->orderBy('starts_at')->limit(200)->get();
        TaskPresenter::preload($tasks);
        foreach ($tasks as $task) {
            $reason = $this->eligibility->reason($task, $worker);
            $score = $this->scorer->score($task, $worker, (int) $task->distance_m)['score'];
            $items[] = TaskPresenter::card($task, (int) $task->distance_m) + ['match_score' => $score, 'eligible' => $reason === null, 'ineligible_reason' => $reason];
        }
        usort($items, fn ($a, $b) => [$b['eligible'], $b['is_urgent'], $b['match_score']] <=> [$a['eligible'], $a['is_urgent'], $a['match_score']]);

        $byDistance = ! isset($data['governorate_code']);

        return response()->json(['data' => array_slice($items, 0, 100), 'meta' => [
            'radius_m' => $byDistance ? $radius : null,
            'wider' => $byDistance && ! $items ? $this->widerDistance($anyDistance, $radius) : null,
        ]]);
    }

    /** The smallest distance step above $radius that has matching tasks, or null when even the largest has none. */
    private function widerDistance(Builder $matching, int $radius): ?array
    {
        $found = $matching->having('distance_m', '<=', max(self::DISTANCE_STEPS_M))->orderBy('distance_m')->limit(100)->get()->pluck('distance_m');
        foreach (self::DISTANCE_STEPS_M as $step) {
            $count = $found->filter(fn ($d) => $d <= $step)->count();
            if ($step > $radius && $count > 0) {
                return ['radius_m' => $step, 'count' => $count];
            }
        }

        return null;
    }

    public function show(Request $request, string $task): JsonResponse
    {
        $worker = $this->worker($request);
        $t = $this->publicTask($task);
        $distance = $this->eligibility->distanceM($t, $worker);
        DB::table('matching_events')->insert(['task_id' => $t->id, 'worker_profile_id' => $worker->id, 'event' => 'viewed', 'distance_m' => $distance, 'created_at' => now()]);
        $mine = Assignment::where(['task_id' => $t->id, 'worker_profile_id' => $worker->id])->orderByDesc('id')->first();
        $app = Application::where(['task_id' => $t->id, 'worker_profile_id' => $worker->id])->first();

        return response()->json(TaskPresenter::card($t, $distance) + [
            'description' => $t->description,
            'sop_summary' => $t->sop_summary,
            'eligible' => ($reason = $this->eligibility->reason($t, $worker)) === null,
            'ineligible_reason' => $reason,
            'missing_courses' => $reason === 'training_required' ? app(Academy::class)->missingFor($t->id, $worker->id) : [],
            'required_courses' => TaskPresenter::requiredCourses($t->id),
            'my_assignment' => $mine ? ['id' => $mine->ulid, 'status' => $mine->status] : null,
            'my_application' => $app ? ['id' => $app->ulid, 'status' => $app->status] : null,
            'on_waitlist' => DB::table('waitlist_entries')->where(['task_id' => $t->id, 'worker_profile_id' => $worker->id, 'status' => 'waiting'])->exists(),
            // Site contact appears only once this worker holds an active booking (REQ-MSG-002).
            'site_contact' => $mine?->status === 'active' ? DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.id', $t->created_by_membership_id)->first(['u.full_name_ar as name', 'u.phone_e164 as phone']) : null,
        ]);
    }

    /** REQ-TSK-006: the exact terms and their hash; the client sends the hash back when booking. */
    public function terms(Request $request, string $task): JsonResponse
    {
        $this->worker($request);
        $t = $this->publicTask($task);
        $terms = $this->terms->for($t);

        return response()->json(['terms' => $terms, 'terms_hash' => $this->terms->hash($terms)]);
    }

    public function book(Request $request, string $task): JsonResponse
    {
        $worker = $this->worker($request);
        $hash = $request->validate(['terms_hash' => ['required', 'string', 'size:64']])['terms_hash'];
        $a = $this->booking->bookInstant($this->publicTask($task), $worker, $hash);

        return response()->json($this->presentAssignment($a), 201);
    }

    public function apply(Request $request, string $task): JsonResponse
    {
        $worker = $this->worker($request);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;
        $app = $this->booking->apply($this->publicTask($task), $worker, $note);

        return response()->json(['id' => $app->ulid, 'status' => $app->status], 201);
    }

    public function retractApplication(Request $request, string $task): JsonResponse
    {
        $worker = $this->worker($request);
        $t = $this->publicTask($task);
        $app = Application::where(['task_id' => $t->id, 'worker_profile_id' => $worker->id])->first() ?? throw DomainError::make('resource.not_found', 404);
        $this->booking->retractApplication($app);

        return response()->json(['status' => 'withdrawn']);
    }

    public function joinWaitlist(Request $request, string $task): JsonResponse
    {
        $this->booking->joinWaitlist($this->publicTask($task), $this->worker($request));

        return response()->json(['status' => 'waiting'], 201);
    }

    public function leaveWaitlist(Request $request, string $task): JsonResponse
    {
        $worker = $this->worker($request);
        DB::table('waitlist_entries')->where(['task_id' => $this->publicTask($task)->id, 'worker_profile_id' => $worker->id])->update(['status' => 'left', 'updated_at' => now()]);

        return response()->json(null, 204);
    }

    public function offers(Request $request): JsonResponse
    {
        $worker = $this->worker($request);
        $rows = Offer::where(['worker_profile_id' => $worker->id, 'status' => 'pending'])->where('expires_at', '>', now())->orderBy('expires_at')->get();

        return response()->json(['data' => $rows->map(fn ($o) => [
            'id' => $o->ulid, 'kind' => $o->kind, 'expires_at' => $o->expires_at->toIso8601String(),
            'task' => TaskPresenter::card(Task::withoutGlobalScope('tenant')->find($o->task_id)),
        ])]);
    }

    public function acceptOffer(Request $request, string $offer): JsonResponse
    {
        $worker = $this->worker($request);
        $hash = $request->validate(['terms_hash' => ['required', 'string', 'size:64']])['terms_hash'];
        $o = Offer::where('ulid', $offer)->first() ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($this->presentAssignment($this->booking->acceptOffer($o, $worker, $hash)), 201);
    }

    public function declineOffer(Request $request, string $offer): JsonResponse
    {
        $o = Offer::where('ulid', $offer)->first() ?? throw DomainError::make('resource.not_found', 404);
        $this->booking->declineOffer($o, $this->worker($request));

        return response()->json(['status' => 'declined']);
    }

    /** Own bookings for a date range: the worker calendar (REQ-ASG-012). */
    public function assignments(Request $request): JsonResponse
    {
        $worker = $this->worker($request);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'status' => ['nullable', 'string']]);
        $q = Assignment::where('worker_profile_id', $worker->id)->orderBy('starts_at');
        $q->where('starts_at', '>=', isset($data['from']) ? Carbon::parse($data['from'])->utc() : now()->subDays(30));
        if (isset($data['to'])) {
            $q->where('starts_at', '<', Carbon::parse($data['to'])->utc());
        }
        $q->whereIn('status', isset($data['status']) ? explode(',', $data['status']) : ['active', 'completed']);

        return response()->json(['data' => $q->limit(200)->get()->map(fn ($a) => $this->presentAssignment($a))]);
    }

    public function cancelAssignment(Request $request, string $assignment): JsonResponse
    {
        $worker = $this->worker($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
        $a = Assignment::where('ulid', $assignment)->first() ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($this->presentAssignment($this->booking->cancelByWorker($a, $worker, $reason)));
    }

    private function presentAssignment(Assignment $a): array
    {
        $task = Task::withoutGlobalScope('tenant')->find($a->task_id);

        return [
            'id' => $a->ulid, 'status' => $a->status, 'method' => $a->method, 'booked_at' => $a->booked_at->toIso8601String(),
            'starts_at' => $a->starts_at->toIso8601String(), 'ends_at' => $a->ends_at->toIso8601String(),
            'terms_hash' => DB::table('task_terms_snapshots')->where('assignment_id', $a->id)->value('terms_hash'),
            'task' => TaskPresenter::card($task),
        ];
    }
}
