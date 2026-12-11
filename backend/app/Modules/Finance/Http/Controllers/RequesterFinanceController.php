<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Services\Billing;
use App\Modules\Finance\Services\CreditControl;
use App\Modules\Finance\Services\Receivables;
use App\Modules\Finance\Support\FinancePresenter;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

/** Requester side (Phase 4): what the organization owes its workers, payments it records, and RafGo's invoices to it. */
class RequesterFinanceController extends Controller
{
    public const METHODS = ['cash', 'bank_transfer', 'zaincash', 'qi_card', 'other'];

    public function __construct(private TenantContext $ctx, private Authorizer $authz, private FinancePresenter $presenter) {}

    public function receivables(Request $request, Organization $organization): JsonResponse
    {
        $branches = $this->authz->allowedBranchIds($this->ctx->membership(), 'receivables.view');
        if ($branches === []) {
            throw DomainError::make('auth.forbidden', 403, ['permission' => 'receivables.view']);
        }
        $f = $request->validate(['status' => ['nullable', 'string', 'max:40'], 'overdue' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1']]);
        $q = DB::table('worker_receivables as r')->where('r.organization_id', $organization->id)->select('r.*')->orderByDesc('r.id');
        if ($branches !== null) {
            $q->join('task_slots as s', 's.id', '=', 'r.task_slot_id')->join('tasks as t', 't.id', '=', 's.task_id')->whereIn('t.branch_id', $branches);
        }
        if (! empty($f['status'])) {
            $f['status'] === 'open' ? $q->whereIn('r.status', ['payment_pending', 'partially_paid', 'receipt_confirmation_pending']) : $q->where('r.status', $f['status']);
        }
        if ($request->boolean('overdue')) {
            $q->where('r.overdue', true);
        }
        $page = $q->paginate(30);
        $totals = DB::table('worker_receivables')->where('organization_id', $organization->id)->whereIn('status', ['payment_pending', 'partially_paid', 'receipt_confirmation_pending'])
            ->selectRaw('COUNT(*) n, COALESCE(SUM(total_iqd - confirmed_paid_iqd),0) open_iqd, COALESCE(SUM(IF(overdue, total_iqd - confirmed_paid_iqd, 0)),0) overdue_iqd')->first();

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->presenter->receivable($r, 'requester'))->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'totals' => ['open_count' => (int) $totals->n, 'open_iqd' => (int) $totals->open_iqd, 'overdue_iqd' => (int) $totals->overdue_iqd],
        ]);
    }

    public function receivable(Organization $organization, string $receivable): JsonResponse
    {
        $r = $this->resolve($organization, $receivable, 'receivables.view');

        return response()->json($this->presenter->receivable($r, 'requester', true));
    }

    public function recordPayment(Request $request, Organization $organization, string $receivable, Receivables $service): JsonResponse
    {
        $r = $this->resolve($organization, $receivable, 'payments.record');
        $data = $request->validate([
            'amount_iqd' => ['required', 'integer', 'min:1', 'max:1000000000'], 'method' => ['required', Rule::in(self::METHODS)],
            'paid_on' => ['required', 'date', 'before_or_equal:tomorrow'], 'reference' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $res = $service->recordPayment(Receivable::find($r->id), $request->user()->id, $data, (string) $request->header('Idempotency-Key'));

        return response()->json(['payment_id' => $res['payment'], 'receivable' => $this->presenter->receivable($res['receivable'], 'requester', true)], 201);
    }

    public function voidPayment(Request $request, Organization $organization, string $receivable, string $payment, Receivables $service): JsonResponse
    {
        $r = $this->resolve($organization, $receivable, 'payments.record');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];
        $after = $service->voidPayment(Receivable::find($r->id), $payment, $request->user()->id, $reason);

        return response()->json($this->presenter->receivable($after, 'requester', true));
    }

    public function summary(Organization $organization, CreditControl $credit): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'invoices.view');

        return response()->json(['credit' => $credit->summary($organization->id) + ['currency' => 'IQD']]);
    }

    public function invoices(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'invoices.view');
        $rows = DB::table('invoices')->where('organization_id', $organization->id)->orderByDesc('period')->orderByDesc('id')->limit(120)->get();

        return response()->json(['data' => $rows->map(fn ($i) => $this->presenter->invoice($i))->all()]);
    }

    public function invoice(Organization $organization, string $invoice): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'invoices.view');
        $i = DB::table('invoices')->where(['organization_id' => $organization->id, 'ulid' => $invoice])->first() ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($this->presenter->invoice($i, true) + ['print_url' => self::printUrl($i->ulid)]);
    }

    public function statement(Request $request, Organization $organization, Billing $billing): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'invoices.view');
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);

        return response()->json($billing->statement($organization->id, $d['from'], $d['to']) + [
            'csv_url' => URL::temporarySignedRoute('finance.statement.csv', now()->addMinutes(5), ['organization' => $organization->ulid, 'from' => $d['from'], 'to' => $d['to']]),
        ]);
    }

    public static function printUrl(string $ulid): string
    {
        return URL::temporarySignedRoute('invoice.print', now()->addMinutes(5), ['invoice' => $ulid, 'lang' => app()->getLocale()]);
    }

    private function resolve(Organization $organization, string $ulid, string $permission): object
    {
        $r = DB::table('worker_receivables')->where(['organization_id' => $organization->id, 'ulid' => $ulid])->first() ?? throw DomainError::make('resource.not_found', 404);
        $branch = DB::table('task_slots as s')->join('tasks as t', 't.id', '=', 's.task_id')->where('s.id', $r->task_slot_id)->value('t.branch_id');
        $this->authz->authorizeMembership($this->ctx->membership(), $permission, $branch);

        return $r;
    }
}
