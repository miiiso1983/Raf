<?php

namespace Tests\Feature\Phase3;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Phase2\MarketplaceHelpers;

trait FieldOpsHelpers
{
    use MarketplaceHelpers;

    /** Task location used by taskPayload(). */
    protected const SITE = ['lat' => 33.3120, 'lng' => 44.4200];

    protected function templateId(string $key): string
    {
        return DB::table('sop_templates')->whereNull('organization_id')->where('key', $key)->value('ulid');
    }

    /**
     * A verified org, a published task (optionally with a SOP), and one booked worker.
     *
     * @return array{org:string, token:string, task:string, worker:string, assignment:string, starts:Carbon}
     */
    protected function bookedWork(array $taskOver = []): array
    {
        [$org, $token] = $this->verifiedOrg();
        $task = $this->publishedTask($org, $token, $taskOver);
        [$w] = $this->verifiedWorker();
        $assignment = $this->book($w, $task)->assertCreated()->json('id');
        $starts = Carbon::parse(DB::table('tasks')->where('ulid', $task)->value('starts_at'), 'UTC');

        return compact('org', 'token', 'task', 'w', 'assignment', 'starts') + ['worker' => $w];
    }

    protected function checkIn(array $c, array $over = []): TestResponse
    {
        return $this->as($c['worker'], 'worker')->postJson("/api/v1/me/assignments/{$c['assignment']}/check-in", array_merge([
            'method' => 'gps', 'lat' => self::SITE['lat'], 'lng' => self::SITE['lng'], 'accuracy_m' => 8,
            'device_time' => now()->toIso8601String(), 'client_uuid' => (string) Str::uuid(),
        ], $over));
    }

    /** A distinct JPEG per seed (different content, so different hashes). */
    protected function photo(int $seed = 1): UploadedFile
    {
        $img = imagecreatetruecolor(320, 240);
        mt_srand($seed);
        for ($i = 0; $i < 40; $i++) {
            imagefilledrectangle($img, mt_rand(0, 300), mt_rand(0, 220), mt_rand(0, 320), mt_rand(0, 240), imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
        $path = tempnam(sys_get_temp_dir(), 'ev').'.jpg';
        imagejpeg($img, $path, 90);
        imagedestroy($img);

        return new UploadedFile($path, "photo{$seed}.jpg", 'image/jpeg', null, true);
    }

    protected function upload(array $c, string $category, ?string $field, int $seed, ?string $uuid = null): TestResponse
    {
        return $this->as($c['worker'], 'worker')->post("/api/v1/me/assignments/{$c['assignment']}/photos", [
            'file' => $this->photo($seed), 'category' => $category, 'form_field_key' => $field, 'client_uuid' => $uuid ?? (string) Str::uuid(),
            'captured_at' => now()->toIso8601String(), 'lat' => self::SITE['lat'], 'lng' => self::SITE['lng'], 'accuracy_m' => 10,
        ], ['Accept' => 'application/json']);
    }

    protected function requester(array $c, string $method, string $suffix, array $body = []): TestResponse
    {
        return $this->as($c['token'], 'org:'.$c['org'])->json($method, "/api/v1/organizations/{$c['org']}/tasks/{$c['task']}/assignments/{$c['assignment']}{$suffix}", $body);
    }

    protected function work(array $c): TestResponse
    {
        return $this->as($c['worker'], 'worker')->getJson("/api/v1/me/assignments/{$c['assignment']}")->assertOk();
    }

    protected function merchandisingAnswers(array $over = []): array
    {
        return array_merge(['shelf_checklist' => ['clean', 'face', 'fifo', 'tags'], 'facings' => 12, 'stock_level' => 'full'], $over);
    }
}
