<?php

namespace App\Modules\RetailNetwork\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\RetailNetwork\Models\RetailLocation;
use App\Modules\RetailNetwork\Support\NameNormalizer;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Retail Network directory: create with duplicate detection, merge, claim (REQ-RTL-001..008). */
class RetailDirectory
{
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    public function __construct(private Settings $settings, private AuditLogger $audit) {}

    /**
     * @return array{location: ?RetailLocation, duplicates: Collection}
     */
    public function create(array $data, User $user, ?int $orgId, string $source, bool $confirmNew): array
    {
        $normAr = NameNormalizer::normalize($data['name']['ar']);
        $normEn = isset($data['name']['en']) ? NameNormalizer::normalize($data['name']['en']) : null;
        $candidates = $this->candidates($data['location']['lat'], $data['location']['lng'], (int) $this->settings->get('retail.duplicate_radius_m'));
        $threshold = (float) $this->settings->get('retail.name_similarity_threshold');
        $blockRadius = (int) $this->settings->get('retail.duplicate_block_radius_m');

        $scored = $candidates->map(function ($c) use ($normAr, $normEn) {
            $names = json_decode($c->name, true);
            $sim = NameNormalizer::similarity($normAr, $c->name_normalized);
            if ($normEn && ! empty($names['en'])) {
                $sim = max($sim, NameNormalizer::similarity($normEn, NameNormalizer::normalize($names['en'])));
            }
            $c->similarity = round($sim, 3);

            return $c;
        })->filter(fn ($c) => $c->similarity >= $threshold)->sortByDesc('similarity')->values();

        $exact = $scored->first(fn ($c) => $c->similarity >= 0.999 && $c->distance_m <= $blockRadius);
        if ($exact) {
            throw DomainError::make('retail.duplicate', 409, [], ['existing' => ['id' => $exact->ulid, 'retail_code' => $exact->retail_code]]);
        }
        if ($scored->isNotEmpty() && ! $confirmNew) {
            return ['location' => null, 'duplicates' => $scored];
        }

        $loc = DB::transaction(function () use ($data, $user, $orgId, $source, $normAr) {
            $govCode = DB::table('governorates')->where('id', $data['governorate_id'])->value('code');
            $loc = new RetailLocation(collect($data)->except(['location'])->all());
            $loc->name_normalized = $normAr;
            $loc->retail_code = $this->newCode($govCode);
            $loc->source = $source;
            $loc->created_by_user_id = $user->id;
            $loc->created_by_org_id = $orgId;
            $loc->verification_status = $source === 'admin' ? 'verified' : 'unverified';
            $loc->setPoint($data['location']['lat'], $data['location']['lng']);
            $loc->save();

            return $loc;
        });
        $this->audit->record('retail.created', $loc, null, ['retail_code' => $loc->retail_code, 'source' => $source], [], $user->id, $orgId);

        return ['location' => $loc, 'duplicates' => collect()];
    }

    public function candidates(float $lat, float $lng, int $radiusM): Collection
    {
        $point = RetailLocation::pointExpression($lat, $lng)->getValue(DB::connection()->getQueryGrammar());
        // Bounding-box prefilter uses the spatial index; exact distance via ST_Distance_Sphere.
        $dLat = $radiusM / 111320;
        $dLng = $radiusM / (111320 * max(cos(deg2rad($lat)), 0.01));
        $poly = sprintf("ST_GeomFromText('POLYGON((%F %F, %F %F, %F %F, %F %F, %F %F))', 4326, 'axis-order=long-lat')",
            $lng - $dLng, $lat - $dLat, $lng + $dLng, $lat - $dLat, $lng + $dLng, $lat + $dLat, $lng - $dLng, $lat + $dLat, $lng - $dLng, $lat - $dLat);

        return DB::table('retail_locations')
            ->select(['id', 'ulid', 'retail_code', 'name', 'name_normalized', 'store_type', 'verification_status'])
            ->selectRaw("ST_Distance_Sphere(location, {$point}) as distance_m")
            ->selectRaw('ST_Latitude(location) as lat, ST_Longitude(location) as lng')
            ->whereRaw("MBRContains({$poly}, location)")
            ->whereNotIn('verification_status', ['merged', 'rejected'])
            ->havingRaw('distance_m <= ?', [$radiusM])
            ->orderBy('distance_m')
            ->get();
    }

    /** REQ-RTL-006: merge preserves both IDs; the merged record points at the survivor. */
    public function merge(RetailLocation $survivor, RetailLocation $merged, User $by, string $reason): void
    {
        if ($survivor->id === $merged->id || $merged->verification_status === 'merged' || $survivor->verification_status === 'merged') {
            throw DomainError::make('retail.invalid_merge', 422);
        }
        DB::transaction(function () use ($survivor, $merged, $by, $reason) {
            DB::table('retail_locations')->where('id', $merged->id)->update(['verification_status' => 'merged', 'merged_into_id' => $survivor->id, 'updated_at' => now()]);
            DB::table('retail_locations')->where('merged_into_id', $merged->id)->update(['merged_into_id' => $survivor->id]);
            DB::table('branches')->where('retail_location_id', $merged->id)->update(['retail_location_id' => $survivor->id]);
            DB::table('retail_merges')->insert(['survivor_id' => $survivor->id, 'merged_id' => $merged->id, 'merged_by' => $by->id, 'reason' => $reason, 'created_at' => now()]);
        });
        $this->audit->record('retail.merged', $survivor, null, ['merged' => $merged->retail_code], ['reason' => $reason], $by->id);
    }

    /** Resolve by ULID or Retail ID, following merges. */
    public function find(string $idOrCode): ?RetailLocation
    {
        $loc = RetailLocation::where('ulid', $idOrCode)->orWhere('retail_code', strtoupper($idOrCode))->first();
        $hops = 0;
        while ($loc && $loc->merged_into_id && $hops++ < 5) {
            $loc = RetailLocation::find($loc->merged_into_id);
        }

        return $loc;
    }

    private function newCode(string $govCode): string
    {
        for ($i = 0; $i < 10; $i++) {
            $suffix = '';
            for ($k = 0; $k < 6; $k++) {
                $suffix .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $code = "RG-{$govCode}-{$suffix}";
            if (! DB::table('retail_locations')->where('retail_code', $code)->exists()) {
                return $code;
            }
        }
        throw new \RuntimeException('Could not allocate Retail ID');
    }
}
