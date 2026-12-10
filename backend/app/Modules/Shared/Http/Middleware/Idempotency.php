<?php

namespace App\Modules\Shared\Http\Middleware;

use App\Modules\Shared\Support\DomainError;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key handling for mutating endpoints (REQ-ASG-013, FINANCIAL_RULES §3).
 * - Same key + same body → stored response is replayed.
 * - Same key + different body → 422 idempotency.key_reused.
 * - Same key while first request still running → 409 idempotency.in_progress.
 */
class Idempotency
{
    public const TTL_HOURS = 24;

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->headers->get('Idempotency-Key', '');
        if (! preg_match('/^[A-Za-z0-9-]{16,64}$/', $key)) {
            throw DomainError::make('idempotency.key_required', 400);
        }
        $userId = (int) optional($request->user())->id;
        $scope = $request->method().' '.$request->route()?->uri();
        $hash = hash('sha256', $scope."\n".$request->getContent());

        try {
            DB::table('idempotency_keys')->insert([
                'user_id' => $userId,
                'idem_key' => $key,
                'request_hash' => $hash,
                'status' => 'processing',
                'expires_at' => now()->addHours(self::TTL_HOURS),
                'created_at' => now(),
            ]);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            $row = DB::table('idempotency_keys')->where(['user_id' => $userId, 'idem_key' => $key])->first();
            if ($row->request_hash !== $hash) {
                throw DomainError::make('idempotency.key_reused', 422);
            }
            if ($row->status === 'processing') {
                throw DomainError::make('idempotency.in_progress', 409);
            }

            return response($row->response_body, $row->response_status, [
                'Content-Type' => $row->response_content_type ?: 'application/json',
                'Idempotent-Replayed' => 'true',
            ]);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            DB::table('idempotency_keys')->where(['user_id' => $userId, 'idem_key' => $key])->delete();
            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            DB::table('idempotency_keys')->where(['user_id' => $userId, 'idem_key' => $key])->delete();
        } else {
            DB::table('idempotency_keys')->where(['user_id' => $userId, 'idem_key' => $key])->update([
                'status' => 'completed',
                'response_status' => $response->getStatusCode(),
                'response_body' => $response->getContent(),
                'response_content_type' => $response->headers->get('Content-Type'),
            ]);
        }

        return $response;
    }
}
