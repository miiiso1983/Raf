<?php

namespace App\Modules\Workers\Models;

use App\Models\User;
use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class WorkerProfile extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id', 'ulid', 'user_id', 'home_location', 'verification_status', 'level', 'reliability_score', 'rating_avg', 'rating_count', 'completed_slots'];

    /** Private fields are hidden from any serialization; resources use explicit allow-lists. */
    protected $hidden = ['id', 'user_id', 'home_location'];

    protected function casts(): array
    {
        return ['birth_date' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function setHomeLocation(float $lat, float $lng): void
    {
        $this->attributes['home_location'] = DB::raw(sprintf("ST_GeomFromText('POINT(%F %F)', 4326, 'axis-order=long-lat')", $lng, $lat));
    }

    public function fullName(): string
    {
        return trim("{$this->first_name} {$this->father_name} {$this->grandfather_name} {$this->family_name}");
    }

    public function ageOn(\DateTimeInterface $date): int
    {
        return $this->birth_date->diffInYears($date);
    }
}
