<?php

namespace App\Modules\Enterprise\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Models\ApiKey;
use App\Modules\Enterprise\Models\Product;
use App\Modules\Enterprise\Services\Catalog;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Product catalog (REQ-PRD-001) and organization API keys for the read-only public API (REQ-PRD-002). */
class CatalogController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Catalog $catalog, private AuditLogger $audit) {}

    public function brands(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return response()->json(['data' => DB::table('brands')->where('organization_id', $organization->id)->orderBy('name')
            ->get(['ulid', 'name', 'status'])->map(fn ($b) => ['id' => $b->ulid, 'name' => $b->name, 'status' => $b->status,
                'products' => DB::table('products')->join('brands', 'brands.id', '=', 'products.brand_id')->where('brands.ulid', $b->ulid)->count()])]);
    }

    public function storeBrand(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'catalog.manage');
        $b = $this->catalog->brand($organization->id, $request->validate(['name' => ['required', 'string', 'max:150']])['name']);

        return response()->json(['id' => $b->ulid, 'name' => $b->name], 201);
    }

    public function categories(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return response()->json(['data' => DB::table('product_categories as c')->leftJoin('product_categories as p', 'p.id', '=', 'c.parent_id')
            ->where('c.organization_id', $organization->id)->orderBy('c.name')->get(['c.ulid as id', 'c.name', 'p.ulid as parent_id'])]);
    }

    public function storeCategory(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'catalog.manage');
        $d = $request->validate(['name' => ['required', 'string', 'max:150'], 'parent_id' => ['nullable', 'string']]);
        $c = $this->catalog->category($organization->id, $d['name'], $d['parent_id'] ?? null);

        return response()->json(['id' => $c->ulid, 'name' => $c->name], 201);
    }

    public function products(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'brand_id' => ['nullable', 'string'], 'barcode' => ['nullable', 'string', 'max:32'], 'status' => ['nullable', 'string']]);
        $q = DB::table('products')->where('organization_id', $organization->id)->orderBy('name');
        if (! empty($f['q'])) {
            $q->where(fn ($x) => $x->where('name', 'like', '%'.$f['q'].'%')->orWhere('sku', 'like', $f['q'].'%'));
        }
        if (! empty($f['barcode'])) {   // barcode lookup (scanning on mobile arrives with the shelf audit forms)
            $q->where('barcode', $f['barcode']);
        }
        if (! empty($f['brand_id'])) {
            $q->where('brand_id', DB::table('brands')->where(['ulid' => $f['brand_id'], 'organization_id' => $organization->id])->value('id') ?? -1);
        }
        $q->where('status', $f['status'] ?? 'active');
        $page = $q->paginate(50);

        return response()->json(['data' => collect($page->items())->map(fn ($p) => $this->present($p))->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    public function storeProduct(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'catalog.manage');
        $p = $this->catalog->saveProduct($organization->id, $request->validate($this->productRules(true)));

        return response()->json($this->present($p), 201);
    }

    public function updateProduct(Request $request, Organization $organization, string $product): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'catalog.manage');
        $p = $this->product($organization, $product);

        return response()->json($this->present($this->catalog->saveProduct($organization->id, $request->validate($this->productRules(false)), $p)));
    }

    public function productImage(Request $request, Organization $organization, string $product): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'catalog.manage');
        $p = $this->product($organization, $product);
        $d = $request->validate(['file' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:4096'], 'kind' => ['nullable', Rule::in(['image', 'planogram'])]]);
        // The product photo is shown openly; a shelf plan is the company's own material and stays on the private disk.
        [$col, $disk] = ($d['kind'] ?? 'image') === 'planogram' ? ['planogram_path', 'local'] : ['image_path', 'public'];
        $path = $request->file('file')->store("catalog/{$organization->ulid}", $disk);
        $old = $p->{$col};
        $p->update([$col => $path]);
        if ($old) {
            Storage::disk($disk)->delete($old);
        }
        $this->audit->record('product.'.($d['kind'] ?? 'image').'_uploaded', $p, null, ['sku' => $p->sku]);

        return response()->json($this->present($p->fresh()));
    }

    public function planogram(Organization $organization, string $product): StreamedResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');

        return Catalog::planogramResponse($this->product($organization, $product)->planogram_path);
    }

    /** The company's own view of a product: the public fields, and whether a private shelf plan exists. */
    private function present(object $p): array
    {
        return $this->catalog->presentProduct($p) + ['has_planogram' => (bool) $p->planogram_path];
    }

    // ---- API keys (REQ-PRD-002) -----------------------------------------------------------------------

    public function apiKeys(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');

        return response()->json(['data' => ApiKey::where('organization_id', $organization->id)->orderByDesc('id')->get()->map(fn ($k) => [
            'id' => $k->ulid, 'name' => $k->name, 'prefix' => $k->prefix, 'scopes' => $k->scopes,
            'last_used_at' => $k->last_used_at?->toIso8601String(), 'revoked_at' => $k->revoked_at?->toIso8601String(), 'created_at' => $k->created_at->toIso8601String(),
        ])]);
    }

    /** The secret is shown once; only its SHA-256 is stored. */
    public function storeApiKey(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');
        $d = $request->validate(['name' => ['required', 'string', 'max:100'], 'scopes' => ['required', 'array', 'min:1'], 'scopes.*' => [Rule::in(['catalog.read'])]]);
        $prefix = 'rgk_'.Str::lower(Str::random(10));
        $secret = Str::random(40);
        $k = ApiKey::create(['organization_id' => $organization->id, 'name' => $d['name'], 'prefix' => $prefix, 'secret_hash' => hash('sha256', $secret),
            'scopes' => array_values(array_unique($d['scopes'])), 'created_by' => $request->user()->id]);
        $this->audit->record('api_key.created', $k, null, ['name' => $k->name, 'prefix' => $prefix, 'scopes' => $k->scopes]);

        return response()->json(['id' => $k->ulid, 'name' => $k->name, 'token' => $prefix.'.'.$secret], 201);
    }

    public function revokeApiKey(Organization $organization, string $key): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');
        $k = ApiKey::where(['ulid' => $key, 'organization_id' => $organization->id])->firstOrFail();
        $k->update(['revoked_at' => $k->revoked_at ?? now()]);
        $this->audit->record('api_key.revoked', $k, null, ['prefix' => $k->prefix]);

        return response()->json(['revoked' => true]);
    }

    /** Public read API: GET /public/v1/products with `Authorization: Bearer rgk_….<secret>`. */
    public function publicProducts(Request $request): JsonResponse
    {
        $orgId = (int) $request->attributes->get('api_org_id');
        $f = $request->validate(['sku' => ['nullable', 'string', 'max:80'], 'barcode' => ['nullable', 'string', 'max:32'], 'page' => ['nullable', 'integer', 'min:1']]);
        $q = DB::table('products')->where(['organization_id' => $orgId, 'status' => 'active'])->orderBy('id');
        foreach (['sku', 'barcode'] as $k) {
            if (! empty($f[$k])) {
                $q->where($k, $f[$k]);
            }
        }
        $page = $q->paginate(100);

        return response()->json(['data' => collect($page->items())->map(fn ($p) => $this->catalog->presentProduct($p))->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()]]);
    }

    private function productRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'sku' => [$req, 'string', 'max:80'], 'name' => [$req, 'string', 'max:200'], 'barcode' => ['nullable', 'regex:/^[0-9]{6,14}$/'],
            'brand_id' => ['nullable', 'string'], 'category_id' => ['nullable', 'string'], 'packaging' => ['nullable', 'string', 'max:120'],
            'unit_of_measure' => ['nullable', 'string', 'max:30'], 'reference_price_iqd' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'display_instructions' => ['nullable', 'string', 'max:2000'], 'storage_instructions' => ['nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(['active', 'archived'])],
        ];
    }

    private function product(Organization $organization, string $ulid): Product
    {
        return Product::where(['ulid' => $ulid, 'organization_id' => $organization->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }
}
