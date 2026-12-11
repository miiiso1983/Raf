<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Finance\Models\CommissionRule;
use App\Modules\Finance\Models\Dispute;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Models\WriteOff;
use App\Modules\Finance\Services\Billing;
use App\Modules\Finance\Services\CommissionRules;
use App\Modules\Finance\Services\CreditControl;
use App\Modules\Finance\Services\Receivables;
use App\Modules\Finance\Support\FinancePresenter;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

/** Platform finance (Phase 4): commission rules, billing runs, invoices, collections, ageing, credit limits, payment disputes, write-offs. */
class AdminFinanceController extends Controller
{
    public function __construct(private Authorizer $authz, private FinancePresenter $presenter) {}

    /** REQ-BIL-009: worker wages (paid directly, off-platform) and platform revenue are reported side by side, never summed. */
    public function overview(Request $request, Billing $billing): JsonResponse
    {
        $this->can($request, 'admin.finance.view');
        $period = $request->validate(['period' => ['nullable', 'regex:/^\d{4}-\d{2}$/']])['period'] ?? now()->setTimezone('Asia/Baghdad')->format('Y-m');
        [$from, $to] = [Carbon::createFromFormat('Y-m-d', $period.'-01', 'Asia/Baghdad')->startOfMonth()->utc(), Carbon::createFromFormat('Y-m-d', $period.'-01', 'Asia/Baghdad')->endOfMonth()->utc()];
        $wages = DB::table('worker_receivables')->whereBetween('created_at', [$from, $to]);

        return response()->json([
            'period' => $period,
            'worker_wages' => [
                'note' => 'paid_directly_between_parties',
                'approved_iqd' => (int) (clone $wages)->sum('total_iqd'),
                'confirmed_paid_iqd' => (int) (clone $wages)->sum('confirmed_paid_iqd'),
                'open_iqd' => (int) DB::table('worker_receivables')->whereIn('status', ['payment_pending', 'partially_paid', 'receipt_confirmation_pending'])->sum(DB::raw('total_iqd - confirmed_paid_iqd')),
                'overdue_count' => DB::table('worker_receivables')->where('overdue', true)->count(),
                'open_disputes' => DB::table('disputes')->where(['type' => 'payment', 'status' => 'open'])->count(),
            ],
            'platform_revenue' => [
                'commission_earned_iqd' => (int) DB::table('commission_records')->where('period', $period)->sum('amount_iqd'),
                'uninvoiced_iqd' => (int) DB::table('commission_records')->whereNull('invoice_line_id')->sum('amount_iqd'),
                'invoiced_iqd' => (int) DB::table('invoices')->where('period', $period)->sum('total_iqd'),
                'collected_iqd' => (int) DB::table('platform_collections')->whereBetween('received_on', [$period.'-01', Carbon::parse($period.'-01')->endOfMonth()->toDateString()])->sum('amount_iqd'),
                'receivable_iqd' => $billing->aging()['totals']['total'],
            ],
        ]);
    }

    // ---- Commission rules ----
    public function rules(Request $request): JsonResponse
    {
        $this->can($request, 'admin.finance.view');
        $rows = DB::table('commission_rules as r')->leftJoin('organizations as o', 'o.id', '=', 'r.organization_id')->orderByDesc('r.id')->get(['r.*', 'o.ulid as org_ulid', 'o.legal_name as org_name']);

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->ulid, 'name' => $r->name, 'rule_type' => $r->rule_type, 'calc' => $r->calc, 'rate_pct' => $r->rate_pct,
            'fixed_iqd' => $r->fixed_iqd !== null ? (int) $r->fixed_iqd : null, 'tiers' => $r->tiers ? json_decode($r->tiers, true) : null,
            'organization' => $r->org_ulid ? ['id' => $r->org_ulid, 'name' => $r->org_name] : null, 'status' => $r->status,
            'valid_from' => FinancePresenter::iso($r->valid_from), 'valid_to' => FinancePresenter::iso($r->valid_to),
            'created_by_me' => (int) $r->created_by === $request->user()->id, 'notes' => $r->notes,
        ])->all(), 'default_rate_pct' => app(Settings::class)->get('commission.default_rate_pct')]);
    }

    public function storeRule(Request $request, CommissionRules $rules): JsonResponse
    {
        $this->can($request, 'admin.commission.rules');
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'rule_type' => ['required', Rule::in(['exemption', 'promotional', 'organization', 'retailer', 'service', 'volume_tier'])],
            'calc' => ['required_unless:rule_type,exemption', Rule::in(['percentage', 'fixed', 'tiers'])],
            'rate_pct' => ['required_if:calc,percentage', 'nullable', 'numeric', 'between:0,100'],
            'fixed_iqd' => ['required_if:calc,fixed', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'tiers' => ['required_if:calc,tiers', 'nullable', 'array', 'min:1', 'max:10'], 'tiers.*.min_slots' => ['required', 'integer', 'min:0'], 'tiers.*.rate_pct' => ['required', 'numeric', 'between:0,100'],
            'organization_id' => [Rule::requiredIf($request->input('rule_type') === 'organization'), 'nullable', 'string', 'size:26'],
            'retail_location_id' => [Rule::requiredIf($request->input('rule_type') === 'retailer'), 'nullable', 'string', 'size:26'],
            'service_type' => [Rule::requiredIf($request->input('rule_type') === 'service'), 'nullable', 'string', 'max:60'],
            'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date', 'after:valid_from'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        if ($request->input('rule_type') === 'volume_tier' && ($d['calc'] ?? null) !== 'tiers') {
            throw DomainError::make('validation.failed', 422, [], ['errors' => ['calc' => ['tiers']]]);
        }
        $d['organization_id'] = ! empty($d['organization_id']) ? (DB::table('organizations')->where('ulid', $d['organization_id'])->value('id') ?? throw DomainError::make('resource.not_found', 404)) : null;
        $d['retail_location_id'] = ! empty($d['retail_location_id']) ? (DB::table('retail_locations')->where('ulid', $d['retail_location_id'])->value('id') ?? throw DomainError::make('resource.not_found', 404)) : null;
        $d['service_type_id'] = ! empty($d['service_type']) ? (DB::table('service_types')->where('key', $d['service_type'])->value('id') ?? throw DomainError::make('resource.not_found', 404)) : null;
        $rule = $rules->create($d, $request->user()->id);

        return response()->json(['id' => $rule->ulid, 'status' => 'draft'], 201);
    }

    public function activateRule(Request $request, CommissionRule $rule, CommissionRules $rules): JsonResponse
    {
        $this->can($request, 'admin.commission.rules');

        return response()->json(['id' => $rule->ulid, 'status' => $rules->activate($rule, $request->user()->id)->status]);
    }

    public function retireRule(Request $request, CommissionRule $rule, CommissionRules $rules): JsonResponse
    {
        $this->can($request, 'admin.commission.rules');

        return response()->json(['id' => $rule->ulid, 'status' => $rules->retire($rule)->status]);
    }

    // ---- Billing ----
    public function billingRun(Request $request, Billing $billing): JsonResponse
    {
        $this->can($request, 'admin.finance.invoices');
        $period = $request->validate(['period' => ['required', 'regex:/^\d{4}-\d{2}$/']])['period'];

        return response()->json($billing->run($period, $request->user()->id), 201);
    }

    public function invoices(Request $request): JsonResponse
    {
        $this->can($request, 'admin.finance.view');
        $f = $request->validate(['period' => ['nullable', 'regex:/^\d{4}-\d{2}$/'], 'status' => ['nullable', 'string', 'max:20'], 'organization' => ['nullable', 'string', 'size:26']]);
        $q = DB::table('invoices')->orderByDesc('period')->orderByDesc('id');
        foreach (['period', 'status'] as $k) {
            if (! empty($f[$k])) {
                $q->where($k, $f[$k]);
            }
        }
        if (! empty($f['organization'])) {
            $q->where('organization_id', DB::table('organizations')->where('ulid', $f['organization'])->value('id'));
        }

        return response()->json(['data' => $q->limit(300)->get()->map(fn ($i) => $this->presenter->invoice($i))->all()]);
    }

    public function invoice(Request $request, Invoice $invoice): JsonResponse
    {
        $this->can($request, 'admin.finance.view');

        return response()->json($this->presenter->invoice(DB::table('invoices')->where('id', $invoice->id)->first(), true) + ['print_url' => RequesterFinanceController::printUrl($invoice->ulid)]);
    }

    public function creditNote(Request $request, Invoice $invoice, Billing $billing): JsonResponse
    {
        $this->can($request, 'admin.finance.invoices');
        $d = $request->validate(['amount_iqd' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $r = $billing->creditNote($invoice, $d['amount_iqd'], $d['reason'], $request->user()->id);

        return response()->json(['number' => $r['number'], 'invoice' => $this->presenter->invoice($r['invoice'], true)], 201);
    }

    // ---- Collections & AR ----
    public function collections(Request $request): JsonResponse
    {
        $this->can($request, 'admin.finance.view');
        $rows = DB::table('platform_collections as c')->join('organizations as o', 'o.id', '=', 'c.organization_id')->orderByDesc('c.id')->limit(200)->get(['c.*', 'o.ulid as org_ulid', 'o.legal_name']);

        return response()->json(['data' => $rows->map(fn ($c) => [
            'id' => $c->ulid, 'organization' => ['id' => $c->org_ulid, 'name' => $c->legal_name], 'amount_iqd' => (int) $c->amount_iqd,
            'method' => $c->method, 'received_on' => Carbon::parse($c->received_on)->toDateString(), 'reference' => $c->reference,
            'allocated_iqd' => (int) DB::table('collection_allocations')->where('collection_id', $c->id)->sum('amount_iqd'),
        ])->all()]);
    }

    public function storeCollection(Request $request, Billing $billing): JsonResponse
    {
        $this->can($request, 'admin.finance.collections');
        $d = $request->validate([
            'organization_id' => ['required', 'string', 'size:26'], 'amount_iqd' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'cheque', 'zaincash', 'qi_card'])], 'received_on' => ['required', 'date', 'before_or_equal:tomorrow'],
            'reference' => ['nullable', 'string', 'max:120'],
            'allocations' => ['nullable', 'array'], 'allocations.*.invoice' => ['required', 'string', 'size:26'], 'allocations.*.amount_iqd' => ['required', 'integer', 'min:1'],
        ]);
        $orgId = DB::table('organizations')->where('ulid', $d['organization_id'])->value('id') ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($billing->recordCollection($orgId, $d, $d['allocations'] ?? null, (string) $request->header('Idempotency-Key'), $request->user()->id), 201);
    }

    public function aging(Request $request, Billing $billing): JsonResponse
    {
        $this->can($request, 'admin.finance.view');

        return response()->json($billing->aging());
    }

    public function statement(Request $request, Billing $billing): JsonResponse
    {
        $this->can($request, 'admin.finance.view');
        $d = $request->validate(['organization' => ['required', 'string', 'size:26'], 'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);
        $org = Organization::where('ulid', $d['organization'])->first() ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($billing->statement($org->id, $d['from'], $d['to']) + [
            'csv_url' => URL::temporarySignedRoute('finance.statement.csv', now()->addMinutes(5), ['organization' => $org->ulid, 'from' => $d['from'], 'to' => $d['to']]),
        ]);
    }

    // ---- Credit limits ----
    public function creditLimits(Request $request, CreditControl $credit): JsonResponse
    {
        $this->can($request, 'admin.finance.view');
        $orgs = DB::table('organizations')->where('verification_status', 'verified')->orderBy('legal_name')->limit(500)->get(['id', 'ulid', 'legal_name']);

        return response()->json(['data' => $orgs->map(fn ($o) => ['organization' => ['id' => $o->ulid, 'name' => $o->legal_name]] + $credit->summary($o->id))->all()]);
    }

    public function setCreditLimit(Request $request, string $org, CreditControl $credit): JsonResponse
    {
        $this->can($request, 'admin.finance.credit_limits');
        $d = $request->validate([
            'limit_iqd' => ['required', 'integer', 'min:0', 'max:100000000000'], 'policy' => ['required', Rule::in(['block_publish_and_confirm', 'block_confirm', 'warn_only'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $orgId = DB::table('organizations')->where('ulid', $org)->value('id') ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($credit->setLimit($orgId, $d['limit_iqd'], $d['policy'], $d['reason'], $request->user()->id, $d['notes'] ?? null));
    }

    // ---- Payment disputes and write-offs ----
    public function disputes(Request $request): JsonResponse
    {
        $this->can($request, 'admin.finance.view', 'admin.disputes.manage');
        $status = $request->query('status', 'open');
        $rows = DB::table('disputes')->where('type', 'payment')->when($status !== 'all', fn ($q) => $q->where('status', $status))->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($d) => [
            'id' => $d->ulid, 'status' => $d->status, 'reason' => $d->reason, 'claim_amount_iqd' => $d->claim_amount_iqd !== null ? (int) $d->claim_amount_iqd : null,
            'opened_at' => FinancePresenter::iso($d->created_at), 'decision' => $d->decision ? json_decode($d->decision, true) : null,
            'receivable' => $this->presenter->receivable(DB::table('worker_receivables')->where('id', $d->receivable_id)->first(), 'requester', true)
                + ['organization' => ['name' => FinancePresenter::orgName(DB::table('organizations')->where('id', DB::table('worker_receivables')->where('id', $d->receivable_id)->value('organization_id'))->first())]],
        ])->all()]);
    }

    public function decideDispute(Request $request, Dispute $dispute, Receivables $service): JsonResponse
    {
        $this->can($request, 'admin.disputes.manage', 'admin.finance.invoices');
        $d = $request->validate(['note' => ['required', 'string', 'min:5', 'max:1000'], 'adjustment_iqd' => ['nullable', 'integer', 'between:-1000000000,1000000000']]);
        $after = $service->resolveDispute($dispute, $request->user()->id, $d['note'], (int) ($d['adjustment_iqd'] ?? 0));

        return response()->json($this->presenter->receivable($after, 'requester', true));
    }

    public function receivables(Request $request): JsonResponse
    {
        $this->can($request, 'admin.finance.view');
        $q = DB::table('worker_receivables')->orderBy('due_at');
        $request->boolean('overdue') ? $q->where('overdue', true) : $q->whereIn('status', ['payment_pending', 'partially_paid', 'receipt_confirmation_pending']);

        return response()->json(['data' => $q->limit(300)->get()->map(fn ($r) => $this->presenter->receivable($r, 'requester')
            + ['organization' => ['name' => FinancePresenter::orgName(DB::table('organizations')->where('id', $r->organization_id)->first())]])->all(),
            'write_offs' => DB::table('receivable_write_offs as w')->join('worker_receivables as r', 'r.id', '=', 'w.receivable_id')->where('w.status', 'pending')
                ->get(['w.ulid', 'w.amount_iqd', 'w.reason', 'w.requested_by', 'r.ulid as receivable'])
                ->map(fn ($w) => ['id' => $w->ulid, 'receivable_id' => $w->receivable, 'amount_iqd' => (int) $w->amount_iqd, 'reason' => $w->reason, 'requested_by_me' => (int) $w->requested_by === $request->user()->id])->all(),
        ]);
    }

    public function requestWriteOff(Request $request, Receivable $receivable, Receivables $service): JsonResponse
    {
        $this->can($request, 'admin.receivables.write_off');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']])['reason'];
        $w = $service->requestWriteOff($receivable, $request->user()->id, $reason);

        return response()->json(['id' => $w->ulid, 'status' => 'pending', 'amount_iqd' => (int) $w->amount_iqd], 201);
    }

    public function decideWriteOff(Request $request, WriteOff $writeOff, Receivables $service): JsonResponse
    {
        $this->can($request, 'admin.receivables.write_off');
        $d = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);
        $after = $service->decideWriteOff($writeOff, $request->user()->id, $d['approve'], $d['note'] ?? null);

        return response()->json($this->presenter->receivable($after, 'requester', true));
    }

    private function can(Request $request, string ...$permissions): void
    {
        foreach ($permissions as $p) {
            if ($this->authz->platformCan($request->user(), $p)) {
                return;
            }
        }
        $this->authz->authorizePlatform($request->user(), $permissions[0]);
    }
}
