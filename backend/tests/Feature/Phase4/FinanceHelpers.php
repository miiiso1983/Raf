<?php

namespace Tests\Feature\Phase4;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Phase3\FieldOpsHelpers;

trait FinanceHelpers
{
    use FieldOpsHelpers;

    /** Booked → checked in → submitted (notes-only form) → requester approves. Returns the context plus the receivable ulid. */
    protected function approvedWork(array $taskOver = [], ?callable $beforeApprove = null, ?array $c = null): array
    {
        $c ??= $this->bookedWork($taskOver);
        $this->travelTo($c['starts']->copy()->subMinutes(5));
        $this->checkIn($c)->assertCreated();
        if ($beforeApprove) {
            $beforeApprove($c);   // while the work is in progress (e.g. an extension)
        }
        $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/submit", ['answers' => []])->assertOk();
        $version = $this->requester($c, 'GET', '')->assertOk()->json('review_version');
        $this->requester($c, 'POST', '/approve', ['review_version' => $version])->assertOk();
        $c['receivable'] = DB::table('worker_receivables as r')->join('assignments as a', 'a.id', '=', 'r.assignment_id')->where('a.ulid', $c['assignment'])->value('r.ulid');

        return $c;
    }

    protected function orgApi(array $c, string $method, string $path, array $body = [], bool $idem = false): TestResponse
    {
        $req = $this->as($c['token'], 'org:'.$c['org']);
        if ($idem) {
            $req = $req->withHeaders(['Idempotency-Key' => (string) Str::uuid()]);
        }

        return $req->json($method, "/api/v1/organizations/{$c['org']}{$path}", $body);
    }

    protected function workerApi(array $c, string $method, string $path, array $body = [], ?string $key = null): TestResponse
    {
        return $this->as($c['worker'], 'worker')->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])->json($method, "/api/v1{$path}", $body);
    }

    protected function pay(array $c, int $amount, ?string $key = null): TestResponse
    {
        return $this->as($c['token'], 'org:'.$c['org'])->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])
            ->postJson("/api/v1/organizations/{$c['org']}/receivables/{$c['receivable']}/payments", [
                'amount_iqd' => $amount, 'method' => 'cash', 'paid_on' => now()->toDateString(), 'reference' => 'R-'.$amount,
            ]);
    }
}
