<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Settings\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Admin settings (REQ-SET-001/002) and audit log viewer (REQ-AUD-001). */
class AdminSettingsController
{
    public function __construct(private Authorizer $authz, private Settings $settings) {}

    public function index(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.settings.view');
        $rows = DB::table('settings')->orderBy('category')->orderBy('key')->get();

        return response()->json(['data' => $rows->map(fn ($s) => [
            'key' => $s->key, 'value' => json_decode($s->value, true), 'type' => $s->value_type, 'status' => $s->status,
            'category' => $s->category, 'financial' => (bool) $s->is_financial, 'org_override' => (bool) $s->allows_org_override,
            'version' => $s->version, 'updated_at' => $s->updated_at,
        ])]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $row = DB::table('settings')->where('key', $key)->first();
        abort_if(! $row, 404);
        $this->authz->authorizePlatform($request->user(), $row->is_financial ? 'admin.settings.manage_financial' : 'admin.settings.manage');
        $data = $request->validate(['value' => ['present'], 'reason' => ['required', 'string', 'min:5', 'max:500'], 'status' => ['nullable', 'in:approved,proposed']]);
        $this->settings->set($key, $data['value'], $data['reason'], $request->user()->id, $data['status'] ?? null);

        return response()->json(['key' => $key, 'value' => $this->settings->get($key), 'version' => DB::table('settings')->where('key', $key)->value('version')]);
    }

    public function audit(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.audit.view');
        $q = DB::table('audit_events')->orderByDesc('id')->limit(min((int) $request->query('limit', 50), 200));
        if ($a = $request->query('action')) {
            $q->where('action', $a);
        }

        return response()->json(['data' => $q->get(['ulid', 'occurred_at', 'actor_type', 'action', 'entity_type', 'request_id'])]);
    }
}
