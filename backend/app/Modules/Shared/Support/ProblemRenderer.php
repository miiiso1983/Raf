<?php

namespace App\Modules\Shared\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Renders API errors as application/problem+json (docs/API_SPECIFICATION.md §1). */
class ProblemRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! ($request->is('api/*') || $request->expectsJson())) {
            return null;
        }

        [$status, $code, $params, $errors, $extra] = match (true) {
            $e instanceof DomainError => [$e->status, $e->errorCode, $e->params, null, $e->extra],
            $e instanceof ValidationException => [422, 'validation.failed', [], $e->errors(), []],
            $e instanceof AuthenticationException => [401, 'auth.unauthenticated', [], null, []],
            $e instanceof AuthorizationException => [403, 'auth.forbidden', [], null, []],
            $e instanceof ModelNotFoundException => [404, 'resource.not_found', [], null, []],
            $e instanceof ThrottleRequestsException => [429, 'rate_limited', [], null, []],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), $e->getStatusCode() === 404 ? 'resource.not_found' : 'http.error', [], null, []],
            default => [500, 'server.error', [], null, []],
        };

        if ($status === 500 && config('app.debug')) {
            return null; // let Laravel show debug output locally
        }

        $key = 'errors.'.$code;
        $message = trans()->has($key) ? __($key, $params) : __('errors.generic');

        $body = array_filter([
            'type' => 'https://docs.rafgo/errors/'.$code,
            'title' => $code,
            'status' => $status,
            'code' => $code,
            'message' => $message,
            'request_id' => $request->attributes->get('request_id'),
            'errors' => $errors,
        ], fn ($v) => $v !== null) + $extra;

        $response = new JsonResponse($body, $status, ['Content-Type' => 'application/problem+json']);
        if ($e instanceof ThrottleRequestsException) {
            foreach ($e->getHeaders() as $h => $v) {
                $response->headers->set($h, $v);
            }
        }

        return $response;
    }
}
