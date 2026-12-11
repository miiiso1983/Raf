<?php

namespace App\Modules\RetailNetwork\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\RetailNetwork\Models\RetailLocation;
use App\Modules\RetailNetwork\Services\RetailDirectory;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Shared\Support\Geo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Admin review queue, verification, merge and claim decisions (REQ-RTL-006/007). */
class AdminRetailController
{
    public function __construct(private Authorizer $authz, private RetailDirectory $directory, private AuditLogger $audit) {}

    public function queue(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.retail.review');
        $rows = DB::table('retail_locations')->where('verification_status', 'unverified')
            ->selectRaw('ulid, retail_code, name, store_type, source, created_at, '.Geo::latLng('location'))
            ->orderBy('created_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->ulid, 'retail_code' => $r->retail_code, 'name' => json_decode($r->name, true), 'store_type' => $r->store_type,
            'source' => $r->source, 'location' => ['lat' => (float) $r->lat, 'lng' => (float) $r->lng], 'created_at' => $r->created_at,
            'possible_duplicates' => $this->directory->candidates((float) $r->lat, (float) $r->lng, 75)->where('ulid', '!=', $r->ulid)->map(fn ($d) => ['id' => $d->ulid, 'retail_code' => $d->retail_code])->values(),
        ])]);
    }

    /** Pending ownership claims, oldest first (REQ-RTL-007). */
    public function claims(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.retail.review');
        $rows = DB::table('retail_claims as c')
            ->join('retail_locations as l', 'l.id', '=', 'c.retail_location_id')
            ->join('organizations as o', 'o.id', '=', 'c.organization_id')
            ->where('c.status', 'pending')->orderBy('c.created_at')->limit(100)
            ->get(['c.ulid', 'c.evidence_note', 'c.created_at', 'l.retail_code', 'l.name as location_name', 'o.trade_name as organization_name']);

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->ulid, 'retail_code' => $r->retail_code, 'location_name' => json_decode($r->location_name, true),
            'organization_name' => json_decode($r->organization_name, true), 'evidence_note' => $r->evidence_note, 'created_at' => $r->created_at,
        ])]);
    }

    public function decide(Request $request, string $location): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.retail.review');
        $data = $request->validate(['decision' => ['required', 'in:verified,rejected'], 'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:500']]);
        $loc = RetailLocation::where('ulid', $location)->firstOrFail();
        if ($loc->verification_status === 'merged') {
            throw DomainError::make('retail.invalid_state', 409);
        }
        $before = $loc->verification_status;
        DB::table('retail_locations')->where('id', $loc->id)->update(['verification_status' => $data['decision'], 'updated_at' => now()]);
        $this->audit->record('retail.reviewed', $loc, ['status' => $before], ['status' => $data['decision']], ['reason' => $data['reason'] ?? null]);

        return response()->json(['id' => $loc->ulid, 'verification_status' => $data['decision']]);
    }

    public function merge(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.retail.review');
        $data = $request->validate(['survivor_id' => ['required', 'string'], 'merged_id' => ['required', 'string', 'different:survivor_id'], 'reason' => ['required', 'string', 'max:500']]);
        $survivor = RetailLocation::where('ulid', $data['survivor_id'])->firstOrFail();
        $merged = RetailLocation::where('ulid', $data['merged_id'])->firstOrFail();
        $this->directory->merge($survivor, $merged, $request->user(), $data['reason']);

        return response()->json(['survivor' => $survivor->retail_code, 'merged' => $merged->retail_code]);
    }

    public function decideClaim(Request $request, string $claim): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.retail.review');
        $data = $request->validate(['decision' => ['required', 'in:approved,rejected']]);
        DB::transaction(function () use ($claim, $data, $request) {
            $c = DB::table('retail_claims')->where('ulid', $claim)->lockForUpdate()->first();
            abort_if(! $c || $c->status !== 'pending', 404);
            DB::table('retail_claims')->where('id', $c->id)->update(['status' => $data['decision'], 'decided_by' => $request->user()->id, 'decided_at' => now(), 'updated_at' => now()]);
            if ($data['decision'] === 'approved') {
                DB::table('retail_locations')->where('id', $c->retail_location_id)->whereNull('owner_organization_id')
                    ->update(['owner_organization_id' => $c->organization_id, 'verification_status' => 'verified', 'updated_at' => now()]);
            }
            $this->audit->record('retail.claim_decided', null, null, ['claim' => $claim, 'decision' => $data['decision']]);
        });

        return response()->json(['status' => $data['decision']]);
    }
}
