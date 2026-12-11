<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Models\User;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Platform directory (owner request, 2026-12-11): who has registered. Companies with their details, and promoters
 * (field workers) — every account that is neither a company member nor platform staff, with or without a work profile.
 * Lists show masked phones; the detail view shows the full number, as verification already does for the same roles.
 */
class AdminDirectoryController
{
    public function __construct(private Authorizer $authz) {}

    /** GET /admin/organizations?q=&status=&type=&page= */
    public function organizations(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.organizations.view');
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'string', 'max:30'], 'type' => ['nullable', 'string', 'max:30']]);

        $page = Organization::query()
            ->when($f['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('legal_name', 'like', $like)->orWhere('trade_name', 'like', $like)->orWhere('registration_number', 'like', $like)->orWhere('ulid', $term));
            })
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('verification_status', $s))
            ->when($f['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->withCount([
                'memberships as members_count' => fn ($q) => $q->where('status', 'active'),
                'branches',
            ])
            ->orderByDesc('id')
            ->paginate(25);
        $govs = $this->governorates();
        $tasks = DB::table('tasks')->whereIn('organization_id', $page->getCollection()->pluck('id'))->groupBy('organization_id')->pluck(DB::raw('count(*)'), 'organization_id');
        $creators = User::whereIn('id', $page->getCollection()->pluck('created_by_user_id')->filter())->get()->keyBy('id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (Organization $o) => [
                'id' => $o->ulid, 'type' => $o->type, 'legal_name' => $o->legal_name, 'trade_name' => $o->trade_name,
                'governorate' => $govs[$o->governorate_id] ?? null, 'verification_status' => $o->verification_status,
                'members_count' => $o->members_count, 'branches_count' => $o->branches_count, 'tasks_count' => (int) ($tasks[$o->id] ?? 0),
                'owner' => ($u = $creators[$o->created_by_user_id] ?? null) ? ['name' => $u->full_name_ar ?? $u->full_name_en ?? $u->username, 'phone' => $u->maskedPhone()] : null,
                'created_at' => $o->created_at,
            ])->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /admin/organizations/{id} */
    public function organization(Request $request, string $id): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.organizations.view');
        $o = Organization::where('ulid', $id)->firstOrFail();
        $members = $o->memberships()->with(['user', 'grants.role'])->orderBy('id')->get();
        $taskStats = DB::table('tasks')->where('organization_id', $o->id)->groupBy('posting_status')->pluck(DB::raw('count(*)'), 'posting_status');

        return response()->json([
            'id' => $o->ulid, 'type' => $o->type, 'legal_name' => $o->legal_name, 'trade_name' => $o->trade_name,
            'registration_number' => $o->registration_number, 'tax_id' => $o->tax_id, 'address' => $o->address,
            'billing_email' => $o->billing_email, 'billing_contact' => $o->billing_contact,
            'governorate' => $this->governorates()[$o->governorate_id] ?? null,
            'verification_status' => $o->verification_status, 'verified_at' => $o->verified_at, 'created_at' => $o->created_at,
            'members' => $members->map(fn ($m) => [
                'name' => $m->user->full_name_ar ?? $m->user->full_name_en ?? $m->user->username, 'phone' => $m->user->phone_e164,
                'email' => $m->user->email, 'title' => $m->title, 'status' => $m->status, 'joined_at' => $m->joined_at,
                'roles' => $m->grants->map(fn ($g) => $g->role->key)->unique()->values(),
            ])->values(),
            'branches' => $o->branches()->orderBy('id')->get()->map(fn ($b) => ['id' => $b->ulid, 'name' => $b->name, 'governorate' => $this->governorates()[$b->governorate_id] ?? null])->values(),
            'tasks' => ['total' => (int) $taskStats->sum(), 'by_status' => $taskStats->map(fn ($n) => (int) $n)],
        ]);
    }

    /** GET /admin/promoters?q=&status=&page= — status is a worker verification status or `no_profile`. */
    public function promoters(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.users.view');
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'string', 'max:30']]);

        $page = $this->promoterQuery()
            ->with('workerProfile')
            ->when($f['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $digits = preg_replace('/\D/', '', $term);
                $q->where(function ($w) use ($like, $digits) {
                    $w->where('full_name_ar', 'like', $like)->orWhere('full_name_en', 'like', $like)->orWhere('username', 'like', $like)->orWhere('email', 'like', $like)
                        ->orWhereHas('workerProfile', fn ($p) => $p->where(DB::raw("CONCAT_WS(' ', first_name, father_name, grandfather_name, family_name)"), 'like', $like));
                    if (strlen($digits) >= 4) {
                        $w->orWhere('phone_e164', 'like', '%'.substr($digits, -9).'%');
                    }
                });
            })
            ->when($f['status'] ?? null, fn ($q, $s) => $s === 'no_profile' ? $q->doesntHave('workerProfile') : $q->whereHas('workerProfile', fn ($p) => $p->where('verification_status', $s)))
            ->orderByDesc('id')
            ->paginate(25);
        $govs = $this->governorates();

        return response()->json([
            'data' => $page->getCollection()->map(fn (User $u) => $this->promoterRow($u, $govs, masked: true))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /admin/promoters/{id} (user id) */
    public function promoter(Request $request, string $id): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.users.view');
        $u = $this->promoterQuery()->with('workerProfile')->where('ulid', $id)->firstOrFail();
        $p = $u->workerProfile;
        $skills = $p ? DB::table('worker_skills')->join('skills', 'skills.id', '=', 'worker_skills.skill_id')->where('worker_profile_id', $p->id)->get(['skills.key', 'skills.name'])
            ->map(fn ($s) => ['key' => $s->key, 'name' => json_decode($s->name, true)])->values() : [];

        return response()->json($this->promoterRow($u, $this->governorates(), masked: false) + [
            'profile' => $p ? [
                'gender' => $p->gender, 'age' => $p->birth_date ? $p->ageOn(now()) : null, 'transport_mode' => $p->transport_mode,
                'level' => $p->level, 'reliability_score' => $p->reliability_score, 'is_accepting' => (bool) $p->is_accepting, 'skills' => $skills,
            ] : null,
            'email_verified' => (bool) $u->email_verified_at, 'phone_verified' => (bool) $u->phone_verified_at, 'account_status' => $u->status,
        ]);
    }

    /** Accounts that are not company members and not platform staff. */
    private function promoterQuery(): Builder
    {
        return User::query()
            ->whereNotIn('status', ['anonymized'])
            ->whereDoesntHave('platformRoles')
            // Someone who signed up as a company but has not created it yet is not a promoter.
            ->where(fn ($q) => $q->whereNull('signup_type')->orWhere('signup_type', '!=', 'company')->orHas('workerProfile'))
            ->where(fn ($q) => $q->has('workerProfile')->orWhereNotExists(fn ($m) => $m->select(DB::raw(1))->from('organization_memberships')->whereColumn('organization_memberships.user_id', 'users.id')));
    }

    private function promoterRow(User $u, array $govs, bool $masked): array
    {
        $p = $u->workerProfile;

        return [
            'id' => $u->ulid,
            'name' => $p ? $p->fullName() : ($u->full_name_ar ?? $u->full_name_en ?? $u->username),
            'username' => $u->username, 'email' => $u->email,
            'phone' => $masked ? $u->maskedPhone() : $u->phone_e164,
            'governorate' => $p ? ($govs[$p->governorate_id] ?? null) : null,
            'verification_status' => $p?->verification_status ?? 'no_profile',
            'experience_years' => $p?->experience_years, 'rating_avg' => $p?->rating_avg !== null ? (float) $p->rating_avg : null,
            'rating_count' => (int) ($p?->rating_count ?? 0), 'completed_slots' => (int) ($p?->completed_slots ?? 0),
            'registered_at' => $u->created_at, 'last_login_at' => $u->last_login_at,
        ];
    }

    /** @return array<int, array{code: string, name: array<string, string>}> */
    private function governorates(): array
    {
        static $cache;

        return $cache ??= DB::table('governorates')->get()->mapWithKeys(fn ($g) => [$g->id => ['code' => $g->code, 'name' => json_decode($g->name, true)]])->all();
    }
}
