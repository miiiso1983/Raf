<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Marketplace\Models\TaskSlot;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Photo evidence (REQ-EVD-002…010). Originals are stored unmodified on the private disk with SHA-256 and a 64-bit
 * difference hash; uploads are idempotent per (assignment, client UUID) so a retried upload never duplicates.
 * Exact or near-duplicate photos from another booking become risk signals for review, never automatic rejection.
 */
class Evidence
{
    /** Execution states in which the worker may add evidence. */
    public const OPEN_STATES = ['arrived', 'start_approval_pending', 'in_progress'];

    private const SIMILAR_MAX_BITS = 6;

    /** @param array{category:string, form_field_key?:?string, client_uuid:string, captured_at?:?string, lat?:?float, lng?:?float, accuracy_m?:?int, replaces?:?string} $meta */
    public function store(Assignment $a, UploadedFile $file, array $meta): array
    {
        $existing = DB::table('task_evidence')->where(['assignment_id' => $a->id, 'client_uuid' => $meta['client_uuid']])->first();
        if ($existing) {
            return [$this->present($existing), false];
        }
        $slot = TaskSlot::whereKey($a->task_slot_id)->firstOrFail();
        if ($a->status !== 'active' || ! in_array($slot->execution_status, self::OPEN_STATES, true)) {
            throw DomainError::make('evidence.invalid_state', 409, [], ['execution_status' => $slot->execution_status]);
        }

        $bytes = file_get_contents($file->getRealPath());
        $sha = hash('sha256', $bytes);
        $phash = $this->dHash($bytes);
        [$w, $h] = @getimagesizefromstring($bytes) ?: [null, null];
        $disk = config('filesystems.private_disk', 'local');
        $ulid = (string) Str::ulid();
        $path = 'evidence/'.$a->ulid.'/'.$ulid.'.'.($file->extension() ?: 'jpg');
        Storage::disk($disk)->put($path, $bytes);

        $row = DB::transaction(function () use ($a, $slot, $meta, $file, $bytes, $sha, $phash, $w, $h, $disk, $path, $ulid) {
            $point = isset($meta['lat'], $meta['lng']) ? DB::raw(sprintf("ST_GeomFromText('POINT(%F %F)', 4326, 'axis-order=long-lat')", (float) $meta['lng'], (float) $meta['lat'])) : null;
            $id = DB::table('task_evidence')->insertGetId([
                'ulid' => $ulid, 'task_slot_id' => $slot->id, 'assignment_id' => $a->id, 'form_field_key' => $meta['form_field_key'] ?? null,
                'category' => $meta['category'], 'disk' => $disk, 'storage_path' => $path, 'mime' => $file->getMimeType(), 'bytes' => strlen($bytes),
                'width' => $w, 'height' => $h, 'sha256' => $sha, 'phash' => $phash,
                'captured_at_device' => isset($meta['captured_at']) ? now()->parse($meta['captured_at'])->utc() : null, 'received_at' => now(),
                'location' => $point, 'accuracy_m' => $meta['accuracy_m'] ?? null, 'client_uuid' => $meta['client_uuid'],
            ]);
            if (! empty($meta['replaces'])) {
                DB::table('task_evidence')->where(['assignment_id' => $a->id, 'ulid' => $meta['replaces']])->whereNull('superseded_by_id')->update(['superseded_by_id' => $id]);
            }
            $this->duplicateSignals($a, $id, $sha, $phash);

            return DB::table('task_evidence')->find($id);
        });

        return [$this->present($row), true];
    }

    /** Current photo count per form field (superseded photos excluded). */
    public function counts(Assignment $a): array
    {
        return DB::table('task_evidence')->where('assignment_id', $a->id)->whereNull('superseded_by_id')
            ->selectRaw("COALESCE(form_field_key, CONCAT('_', category)) AS k, COUNT(*) AS n")->groupBy('k')->pluck('n', 'k')->map(fn ($n) => (int) $n)->all();
    }

    public function list(Assignment $a, bool $withUrls): array
    {
        return DB::table('task_evidence')->where('assignment_id', $a->id)->whereNull('superseded_by_id')->orderBy('id')->get()
            ->map(fn ($e) => $this->present($e) + ($withUrls ? ['url' => $this->signedUrl($e->ulid)] : []))->all();
    }

    /** Short-lived signed link (REQ-EVD-010); the route streams the private file. */
    public function signedUrl(string $ulid): string
    {
        return URL::temporarySignedRoute('evidence.file', now()->addMinutes(5), ['evidence' => $ulid]);
    }

    /** 64-bit difference hash of a 9×8 greyscale thumbnail; tolerant of resizing and recompression. */
    public function dHash(string $bytes): ?string
    {
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            return null;
        }
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= $this->grey($small, $x, $y) > $this->grey($small, $x + 1, $y) ? '1' : '0';
            }
        }
        imagedestroy($small);
        imagedestroy($img);

        return str_pad(base_convert(substr($bits, 0, 32), 2, 16), 8, '0', STR_PAD_LEFT).str_pad(base_convert(substr($bits, 32), 2, 16), 8, '0', STR_PAD_LEFT);
    }

    private function grey(\GdImage $img, int $x, int $y): float
    {
        $c = imagecolorat($img, $x, $y);

        return 0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF);
    }

    /** REQ-EVD-004: the same or a near-identical photo used for another booking is flagged for review. */
    private function duplicateSignals(Assignment $a, int $evidenceId, string $sha, ?string $phash): void
    {
        $exact = DB::table('task_evidence')->where('sha256', $sha)->where('assignment_id', '!=', $a->id)->value('ulid');
        $similar = null;
        if (! $exact && $phash) {
            $similar = DB::table('task_evidence')->where('assignment_id', '!=', $a->id)->whereNotNull('phash')
                ->whereRaw('BIT_COUNT(CAST(CONV(phash, 16, 10) AS UNSIGNED) ^ CAST(CONV(?, 16, 10) AS UNSIGNED)) <= ?', [$phash, self::SIMILAR_MAX_BITS])
                ->orderByDesc('id')->value('ulid');
        }
        if ($exact || $similar) {
            DB::table('risk_signals')->insert([
                'subject_type' => 'evidence', 'subject_id' => $evidenceId, 'kind' => $exact ? 'duplicate_photo' : 'similar_photo',
                'severity' => $exact ? 'high' : 'medium', 'data' => json_encode(['matches' => $exact ?? $similar]), 'created_at' => now(),
            ]);
        }
    }

    private function present(object $e): array
    {
        return [
            'id' => $e->ulid, 'category' => $e->category, 'form_field_key' => $e->form_field_key, 'mime' => $e->mime, 'bytes' => (int) $e->bytes,
            'width' => $e->width, 'height' => $e->height, 'sha256' => $e->sha256, 'client_uuid' => $e->client_uuid,
            'captured_at' => $e->captured_at_device ? now()->parse($e->captured_at_device)->toIso8601String() : null,
            'received_at' => now()->parse($e->received_at)->toIso8601String(),
        ];
    }
}
