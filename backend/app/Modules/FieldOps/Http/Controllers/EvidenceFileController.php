<?php

namespace App\Modules\FieldOps\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Streams a private evidence photo behind a 5-minute signed URL (REQ-EVD-010). The signature is the authorization. */
class EvidenceFileController extends Controller
{
    public function __invoke(string $evidence): StreamedResponse
    {
        $e = DB::table('task_evidence')->where('ulid', $evidence)->first();
        abort_unless($e, 404);

        return Storage::disk($e->disk)->response($e->storage_path, null, [
            'Content-Type' => $e->mime, 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
