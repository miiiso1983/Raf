<?php

namespace App\Modules\Enterprise\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Enterprise\Models\Brand;
use App\Modules\Enterprise\Models\Product;
use App\Modules\Enterprise\Models\ProductCategory;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Optional product catalog per organization (REQ-PRD-001, MDP §24). Reference data for tasks and audits only:
 * no stock levels, purchasing or warehouse features (not an ERP).
 */
class Catalog
{
    public const PRODUCT_FIELDS = ['sku', 'barcode', 'name', 'packaging', 'unit_of_measure', 'reference_price_iqd', 'display_instructions', 'storage_instructions', 'status'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function brand(int $orgId, string $name): Brand
    {
        try {
            $b = Brand::create(['organization_id' => $orgId, 'name' => trim($name)]);
        } catch (UniqueConstraintViolationException) {
            throw DomainError::make('catalog.duplicate', 409, ['field' => 'name']);
        }
        $this->audit->record('brand.created', $b, null, ['name' => $b->name]);

        return $b;
    }

    public function category(int $orgId, string $name, ?string $parentUlid = null): ProductCategory
    {
        $parent = $parentUlid ? ProductCategory::where(['ulid' => $parentUlid, 'organization_id' => $orgId])->value('id') ?? throw DomainError::make('catalog.invalid_category', 422) : null;
        try {
            return ProductCategory::create(['organization_id' => $orgId, 'name' => trim($name), 'parent_id' => $parent]);
        } catch (UniqueConstraintViolationException) {
            throw DomainError::make('catalog.duplicate', 409, ['field' => 'name']);
        }
    }

    public function saveProduct(int $orgId, array $d, ?Product $existing = null): Product
    {
        $attrs = array_intersect_key($d, array_flip(self::PRODUCT_FIELDS));
        if (array_key_exists('brand_id', $d)) {
            $attrs['brand_id'] = $d['brand_id'] ? (Brand::where(['ulid' => $d['brand_id'], 'organization_id' => $orgId])->value('id') ?? throw DomainError::make('catalog.invalid_brand', 422)) : null;
        }
        if (array_key_exists('category_id', $d)) {
            $attrs['category_id'] = $d['category_id'] ? (ProductCategory::where(['ulid' => $d['category_id'], 'organization_id' => $orgId])->value('id') ?? throw DomainError::make('catalog.invalid_category', 422)) : null;
        }
        try {
            if ($existing) {
                $before = $existing->only(array_keys($attrs));
                $existing->update($attrs);
                $this->audit->record('product.updated', $existing, $before, $attrs);

                return $existing;
            }
            $p = Product::create($attrs + ['organization_id' => $orgId]);
        } catch (UniqueConstraintViolationException) {
            throw DomainError::make('catalog.duplicate', 409, ['field' => 'sku']);
        }
        $this->audit->record('product.created', $p, null, ['sku' => $p->sku, 'name' => $p->name]);

        return $p;
    }

    /** Shelf plans stay on the private disk (REQ-PRD-001); callers check first that the person may see this product's plan. */
    public static function planogramResponse(?string $path): StreamedResponse
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            throw DomainError::make('resource.not_found', 404);
        }

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public static function imageUrl(object $p): ?string
    {
        return $p->image_path ? url('/storage/'.$p->image_path) : null;
    }

    public function presentProduct(object $p): array
    {
        return [
            'id' => $p->ulid, 'sku' => $p->sku, 'barcode' => $p->barcode, 'name' => $p->name, 'packaging' => $p->packaging,
            'unit_of_measure' => $p->unit_of_measure, 'reference_price_iqd' => $p->reference_price_iqd !== null ? (int) $p->reference_price_iqd : null,
            'display_instructions' => $p->display_instructions, 'storage_instructions' => $p->storage_instructions, 'status' => $p->status,
            'brand' => $p->brand_id ? DB::table('brands')->where('id', $p->brand_id)->first(['ulid as id', 'name']) : null,
            'category' => $p->category_id ? DB::table('product_categories')->where('id', $p->category_id)->first(['ulid as id', 'name']) : null,
            'image_url' => self::imageUrl($p),
        ];
    }
}
