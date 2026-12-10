<?php

namespace Tests\Feature\Phase1;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Every implemented route must be described in packages/api-contract/openapi.yaml (path + method). */
class ApiContractTest extends TestCase
{
    protected bool $seed = false;

    public function test_every_api_route_is_in_the_openapi_contract(): void
    {
        $yaml = file_get_contents(base_path('../packages/api-contract/openapi.yaml'));
        $paths = explode("\ncomponents:", explode("\npaths:\n", $yaml, 2)[1], 2)[0];
        $documented = [];
        $current = null;
        foreach (explode("\n", $paths) as $line) {
            if (preg_match('#^  (/\S*):\s*$#', $line, $m)) {
                $current = preg_replace('/\{[^}]+\}/', '{}', $m[1]);
            } elseif ($current && preg_match('/^    (get|post|put|patch|delete):\s*$/', $line, $m)) {
                $documented[] = strtoupper($m[1]).' '.$current;
            }
        }

        $missing = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            $path = preg_replace('/\{[^}]+\}/', '{}', substr($route->uri(), strlen('api/v1')));
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                if (! in_array("$method $path", $documented, true)) {
                    $missing[] = "$method $path";
                }
            }
        }
        $this->assertSame([], $missing, 'Routes missing from openapi.yaml');
    }
}
