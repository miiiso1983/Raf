<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Services\Receivables;
use App\Modules\Finance\Support\FinancePresenter;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Worker side (Phase 4): what each requester owes me, confirm what I received, or dispute it (REQ-FIN-004). */
class WorkerFinanceController extends Controller
{
    public function __construct(private FinancePresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $worker = $this->worker($request);
        $rows = DB::table('worker_receivables')->where('worker_profile_id', $worker)->orderByRaw("FIELD(status, 'receipt_confirmation_pending', 'partially_paid', 'payment_pending', 'paid', 'written_off')")
            ->orderBy('due_at')->limit(200)->get();
        $open = $rows->whereIn('status', ['payment_pending', 'partially_paid', 'receipt_confirmation_pending']);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->presenter->receivable($r, 'worker'))->all(),
            'totals' => [
                'expected_iqd' => (int) $open->sum(fn ($r) => (int) $r->total_iqd - (int) $r->confirmed_paid_iqd),
                'to_confirm' => $rows->where('status', 'receipt_confirmation_pending')->count(),
                'overdue_iqd' => (int) $open->where('overdue', true)->sum(fn ($r) => (int) $r->total_iqd - (int) $r->confirmed_paid_iqd),
                'received_iqd' => (int) $rows->sum(fn ($r) => (int) $r->confirmed_paid_iqd),
            ],
        ]);
    }

    public function show(Request $request, string $receivable): JsonResponse
    {
        return response()->json($this->presenter->receivable($this->mine($request, $receivable), 'worker', true));
    }

    public function confirm(Request $request, string $receivable, Receivables $service): JsonResponse
    {
        $r = $this->mine($request, $receivable);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['confirmed_full', 'confirmed_partial', 'not_received'])],
            'payment_id' => ['nullable', 'string', 'size:26'], 'amount_iqd' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $after = $service->confirm(Receivable::find($r->id), $request->user()->id, $data, (string) $request->header('Idempotency-Key'));

        return response()->json($this->presenter->receivable($after, 'worker', true), 201);
    }

    public function dispute(Request $request, string $receivable, Receivables $service): JsonResponse
    {
        $r = $this->mine($request, $receivable);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000'], 'claim_amount_iqd' => ['nullable', 'integer', 'min:1', 'max:1000000000']]);
        $after = $service->openDispute(Receivable::find($r->id), $request->user()->id, $data['reason'], $data['claim_amount_iqd'] ?? null);

        return response()->json($this->presenter->receivable($after, 'worker', true), 201);
    }

    private function worker(Request $request): int
    {
        return ($request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 403))->id;
    }

    private function mine(Request $request, string $ulid): object
    {
        return DB::table('worker_receivables')->where(['ulid' => $ulid, 'worker_profile_id' => $this->worker($request)])->first()
            ?? throw DomainError::make('resource.not_found', 404);
    }
}
