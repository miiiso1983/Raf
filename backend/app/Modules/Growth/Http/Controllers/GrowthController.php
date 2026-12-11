<?php

namespace App\Modules\Growth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Growth\Services\Crm;
use App\Modules\Growth\Services\Referrals;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Referrals for workers and companies; referral programs, review and rewards and the CRM for platform staff. */
class GrowthController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Referrals $referrals, private Crm $crm) {}

    // ---- Referrals: me (worker invites workers) and organization (company invites companies) ----

    public function mine(Request $request): JsonResponse
    {
        $u = $request->user();
        $code = $this->referrals->codeFor($u);
        $rows = DB::table('referrals')->where('referrer_user_id', $u->id)->whereNull('referrer_organization_id')->orderByDesc('id')->limit(100)->get();

        return response()->json(['code' => $code->code, 'program' => $this->activeProgram('worker'),
            'applied' => DB::table('referrals')->where('referee_user_id', $u->id)->exists(),
            'data' => $rows->map(fn ($r) => $this->referrals->presentReferral($r))->all()]);
    }

    public function apply(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:16']])['code'];

        return response()->json($this->referrals->presentReferral($this->referrals->apply($request->user(), $code)), 201);
    }

    public function org(Organization $organization, Request $request): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');
        $code = $this->referrals->codeFor($request->user(), $organization->id);
        $rows = DB::table('referrals')->where('referrer_organization_id', $organization->id)->orderByDesc('id')->limit(100)->get();

        return response()->json(['code' => $code->code, 'program' => $this->activeProgram('organization'),
            'applied' => DB::table('referrals')->where('referee_organization_id', $organization->id)->exists(),
            'data' => $rows->map(fn ($r) => $this->referrals->presentReferral($r))->all()]);
    }

    public function orgApply(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');
        $code = $request->validate(['code' => ['required', 'string', 'max:16']])['code'];

        return response()->json($this->referrals->presentReferral($this->referrals->apply($request->user(), $code, $organization->id)), 201);
    }

    private function activeProgram(string $audience): ?array
    {
        $p = DB::table('referral_programs')->where(['audience' => $audience, 'status' => 'active'])->where('starts_on', '<=', today())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', today()))->orderByDesc('id')->first();

        return $p ? $this->referrals->presentProgram($p) : null;
    }

    // ---- Admin: programs, referrals, rewards ----

    public function programs(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.referrals.manage');

        return response()->json(['data' => DB::table('referral_programs')->orderByDesc('id')->get()->map(fn ($p) => $this->referrals->presentProgram($p))->all()]);
    }

    public function storeProgram(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.referrals.manage');
        $d = $request->validate([
            'name' => ['required', 'array'], 'name.ar' => ['required', 'string', 'max:120'], 'name.en' => ['nullable', 'string', 'max:120'],
            'audience' => ['required', Rule::in(['worker', 'organization'])],
            'qualification.type' => ['required', Rule::in(['approved_tasks', 'first_invoice_paid'])], 'qualification.count' => ['required_if:qualification.type,approved_tasks', 'nullable', 'integer', 'between:1,100'],
            'reward.type' => ['required', Rule::in(['commission_discount', 'non_cash'])], 'reward.rate_pct' => ['required_if:reward.type,commission_discount', 'nullable', 'numeric', 'between:0,100'],
            'reward.months' => ['nullable', 'integer', 'between:1,24'], 'reward.description' => ['required_if:reward.type,non_cash', 'nullable', 'string', 'max:300'],
            'reward.fallback' => ['nullable', 'string', 'max:300'],
            'starts_on' => ['required', 'date'], 'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ]);
        if ($d['audience'] === 'worker' && $d['qualification']['type'] !== 'approved_tasks' || $d['audience'] === 'organization' && $d['qualification']['type'] !== 'first_invoice_paid') {
            throw DomainError::make('referral.qualification_mismatch', 422);
        }
        $id = DB::table('referral_programs')->insertGetId([
            'ulid' => (string) Str::ulid(), 'name' => json_encode($d['name'], JSON_UNESCAPED_UNICODE), 'audience' => $d['audience'],
            'qualification' => json_encode(array_filter($d['qualification'], fn ($v) => $v !== null)), 'reward' => json_encode(array_filter($d['reward'], fn ($v) => $v !== null), JSON_UNESCAPED_UNICODE),
            'starts_on' => $d['starts_on'], 'ends_on' => $d['ends_on'] ?? null, 'created_by_user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json($this->referrals->presentProgram(DB::table('referral_programs')->find($id)), 201);
    }

    public function programStatus(Request $request, string $program): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.referrals.manage');
        $s = $request->validate(['status' => ['required', Rule::in(['active', 'paused', 'ended'])]])['status'];
        $n = DB::table('referral_programs')->where('ulid', $program)->where('status', '!=', 'ended')->update(['status' => $s, 'updated_at' => now()]);
        if ($n !== 1) {
            throw DomainError::make('referral.invalid_state', 409);
        }

        return response()->json($this->referrals->presentProgram(DB::table('referral_programs')->where('ulid', $program)->first()));
    }

    public function referralsAdmin(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.referrals.manage');
        $q = DB::table('referrals')->orderByDesc('id');
        if ($request->filled('status')) {
            $q->where('status', $request->string('status'));
        }
        $counts = DB::table('referrals')->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return response()->json(['data' => $q->limit(200)->get()->map(fn ($r) => $this->referrals->presentReferral($r, true))->all(), 'counts' => $counts]);
    }

    public function review(Request $request, string $referral): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.referrals.manage');
        $approve = $request->validate(['approve' => ['required', 'boolean']])['approve'];
        $r = DB::table('referrals')->where('ulid', $referral)->first() ?? throw DomainError::make('resource.not_found', 404);
        $this->referrals->review($r, $request->user(), $approve);

        return response()->json($this->referrals->presentReferral(DB::table('referrals')->find($r->id), true));
    }

    public function fulfil(Request $request, string $reward): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.referrals.manage');
        $rw = DB::table('referral_rewards')->where('ulid', $reward)->first() ?? throw DomainError::make('resource.not_found', 404);
        if ($rw->kind !== 'non_cash') {
            throw DomainError::make('referral.reward_is_rule', 409);   // commission discounts take effect when finance activates the rule
        }
        $this->referrals->fulfil($rw, $request->user());

        return response()->json(['status' => 'fulfilled']);
    }

    // ---- Admin: CRM ----

    public function leads(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.crm.manage');
        $q = DB::table('crm_leads')->orderByRaw('next_follow_up_on IS NULL, next_follow_up_on')->orderByDesc('updated_at');
        if ($request->filled('stage')) {
            $q->where('stage', $request->string('stage'));
        }
        if ($request->filled('q')) {
            $q->where('company_name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->string('q')).'%');
        }
        if ($request->boolean('due')) {
            $q->whereNotIn('stage', ['won', 'lost'])->where('next_follow_up_on', '<=', today());
        }

        return response()->json(['data' => $q->limit(300)->get()->map(fn ($l) => $this->crm->present($l))->all(), 'pipeline' => $this->crm->pipeline()]);
    }

    public function storeLead(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.crm.manage');
        $d = $request->validate($this->leadRules() + ['company_name' => ['required', 'string', 'max:200'],
            'contacts' => ['nullable', 'array', 'max:10'], 'contacts.*.name' => ['required', 'string', 'max:120'], 'contacts.*.role' => ['nullable', 'string', 'max:80'],
            'contacts.*.phone' => ['nullable', 'string', 'max:30'], 'contacts.*.email' => ['nullable', 'email', 'max:200']]);

        return response()->json($this->crm->present($this->crm->create($d, $request->user()), true), 201);
    }

    public function lead(Request $request, string $lead): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.crm.manage');

        return response()->json($this->crm->present($this->findLead($lead), true));
    }

    public function updateLead(Request $request, string $lead): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.crm.manage');
        $d = $request->validate($this->leadRules() + ['company_name' => ['sometimes', 'string', 'max:200'], 'lock_version' => ['required', 'integer'],
            'stage' => ['sometimes', Rule::in(Crm::STAGES)], 'lost_reason' => ['nullable', 'string', 'max:500'], 'owner' => ['sometimes', 'nullable', 'string', 'size:26'],
            'converted_organization' => ['sometimes', 'nullable', 'string', 'size:26']]);

        return response()->json($this->crm->present($this->crm->update($this->findLead($lead), $d, $request->user()), true));
    }

    public function leadAction(Request $request, string $lead): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.crm.manage');
        $l = $this->findLead($lead);
        $d = $request->validate(['action' => ['required', Rule::in(['contact', 'activity', 'offer'])],
            'kind' => ['required_if:action,activity', 'nullable', Rule::in(['note', 'call', 'meeting', 'email'])], 'body' => ['nullable', 'string', 'max:4000'],
            'name' => ['required_if:action,contact', 'nullable', 'string', 'max:120'], 'role' => ['nullable', 'string', 'max:80'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email'],
            'title' => ['required_if:action,offer', 'nullable', 'string', 'max:200'], 'commission_pct' => ['nullable', 'numeric', 'between:0,100'],
            'free_tasks' => ['nullable', 'integer', 'min:0', 'max:1000'], 'terms' => ['nullable', 'string', 'max:4000'], 'valid_until' => ['nullable', 'date']]);
        match ($d['action']) {
            'contact' => $this->crm->addContact($l->id, $d),
            'activity' => $this->crm->activity($l->id, $d['kind'], $d['body'] ?? null, null, $request->user()->id),
            'offer' => $this->crm->offer($l, $d, $request->user()),
        };
        DB::table('crm_leads')->where('id', $l->id)->update(['updated_at' => now()]);

        return response()->json($this->crm->present(DB::table('crm_leads')->find($l->id), true), 201);
    }

    public function offerStatus(Request $request, string $offer): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.crm.manage');
        $s = $request->validate(['status' => ['required', Rule::in(['sent', 'accepted', 'rejected', 'expired'])]])['status'];
        $o = DB::table('crm_offers')->where('ulid', $offer)->first() ?? throw DomainError::make('resource.not_found', 404);
        $this->crm->setOfferStatus($o, $s, $request->user());

        return response()->json($this->crm->present(DB::table('crm_leads')->find($o->crm_lead_id), true));
    }

    private function leadRules(): array
    {
        return ['sector' => ['nullable', 'string', 'max:40'], 'governorate' => ['nullable', 'string', 'exists:governorates,code'],
            'source' => ['nullable', Rule::in(['referral', 'event', 'inbound', 'outbound', 'other'])], 'expected_monthly_tasks' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'next_follow_up_on' => ['nullable', 'date']];
    }

    private function findLead(string $ulid): object
    {
        return DB::table('crm_leads')->where('ulid', $ulid)->first() ?? throw DomainError::make('resource.not_found', 404);
    }
}
