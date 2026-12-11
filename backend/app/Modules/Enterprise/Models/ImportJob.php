<?php

namespace App\Modules\Enterprise\Models;

use App\Modules\Shared\Support\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/** Thin model over `import_jobs` (route binding by ulid, audit entity name). Writes go through the Enterprise services. */
class ImportJob extends Model
{
    use HasPublicUlid;

    protected $table = 'import_jobs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['errors' => 'array', 'result' => 'array', 'dry_run' => 'boolean'];
    }
}
