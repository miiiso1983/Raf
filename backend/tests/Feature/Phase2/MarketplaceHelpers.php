<?php

namespace Tests\Feature\Phase2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Builds verified requesters and workers through the real endpoints, then marks verification done directly
 * (the verification flow itself is covered in Phase 1 tests).
 */
trait MarketplaceHelpers
{
    /** @return array{0: string, 1: string, 2: object} [orgUlid, ownerToken, ownerUser] */
    protected function verifiedOrg(): array
    {
        [$org, $user, $token] = $this->createOrg();
        DB::table('organizations')->where('ulid', $org)->update(['verification_status' => 'verified', 'verified_at' => now()]);

        return [$org, $token, $user];
    }

    /** @return array{0: string, 1: string, 2: string} [token, workerUlid, userId] */
    protected function verifiedWorker(float $lat = 33.3128, float $lng = 44.4211, array $over = []): array
    {
        [$user, $token] = $this->loginViaOtp();
        $this->as($token)->putJson('/api/v1/me/worker-profile', array_merge([
            'first_name' => 'علي', 'father_name' => 'حسن', 'grandfather_name' => 'كاظم', 'family_name' => 'الربيعي',
            'birth_date' => now()->subYears(25)->toDateString(), 'governorate_code' => 'BGD',
            'home_location' => ['lat' => $lat, 'lng' => $lng], 'transport_mode' => 'motorbike', 'experience_years' => 2,
            'skills' => ['shelf_merchandising'],
        ], $over))->assertSuccessful();
        DB::table('worker_profiles')->where('user_id', $user->id)->update(['verification_status' => 'verified']);

        return [$token, DB::table('worker_profiles')->where('user_id', $user->id)->value('ulid'), $user->id];
    }

    protected function taskPayload(array $over = []): array
    {
        return array_merge([
            'title' => 'ترتيب رفوف المشروبات', 'service_type' => 'shelf_merchandising',
            'location' => ['lat' => 33.3120, 'lng' => 44.4200], 'governorate_code' => 'BGD', 'address' => 'الكرادة داخل',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(2)->setTime(13, 0)->toIso8601String(),
            'required_workers' => 1, 'pay_per_worker_iqd' => 25000, 'assignment_method' => 'instant', 'payment_term' => 'end_of_day',
        ], $over);
    }

    protected function key(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }

    /** Creates and publishes a task; returns its ulid. */
    protected function publishedTask(string $org, string $token, array $over = []): string
    {
        $id = $this->as($token, 'org:'.$org)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload($over))->assertCreated()->json('id');
        $this->as($token, 'org:'.$org)->postJson("/api/v1/organizations/{$org}/tasks/{$id}/publish")->assertOk();

        return $id;
    }

    protected function book(string $workerToken, string $task): TestResponse
    {
        $hash = $this->as($workerToken, 'worker')->getJson("/api/v1/tasks/{$task}/terms")->assertOk()->json('terms_hash');

        return $this->as($workerToken, 'worker')->withHeaders($this->key())->postJson("/api/v1/tasks/{$task}/bookings", ['terms_hash' => $hash]);
    }
}
