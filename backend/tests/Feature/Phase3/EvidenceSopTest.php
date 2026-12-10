<?php

namespace Tests\Feature\Phase3;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Scenarios: AT-50 AT-58 AT-59 */
class EvidenceSopTest extends TestCase
{
    use FieldOpsHelpers, RefreshDatabase;

    /** Covers REQ-EVD-002, REQ-EVD-003, REQ-EVD-007, REQ-EVD-010. */
    public function test_photo_upload_is_bound_hashed_idempotent_and_served_by_signed_url_only(): void
    {
        $c = $this->bookedWork();
        $this->upload($c, 'before', null, 1)->assertStatus(409)->assertJsonPath('code', 'evidence.invalid_state');   // not on site yet
        $this->travelTo($c['starts']->copy()->subMinutes(5));
        $this->checkIn($c)->assertCreated();

        $uuid = (string) Str::uuid();
        $first = $this->upload($c, 'before', null, 1, $uuid)->assertCreated();
        $again = $this->upload($c, 'before', null, 1, $uuid)->assertOk();   // retried upload, same client UUID
        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, DB::table('task_evidence')->count());

        $row = DB::table('task_evidence')->first();
        $this->assertSame(hash_file('sha256', storage_path('app/private/'.$row->storage_path)), $row->sha256);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $row->phash);
        $this->assertNotNull($row->captured_at_device);

        $url = $this->as($c['token'], 'org:'.$c['org'])->getJson("/api/v1/organizations/{$c['org']}/tasks/{$c['task']}/assignments/{$c['assignment']}")
            ->assertOk()->json('evidence.0.url');
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("/api/v1/evidence/{$row->ulid}/file")->assertStatus(403);
        $this->travel(6)->minutes();
        $this->get($url)->assertStatus(403);   // signed link expired
    }

    /** Covers REQ-EVD-004. Reused photos across bookings become risk signals (exact and near-duplicate). */
    public function test_duplicate_and_similar_photos_raise_risk_signals(): void
    {
        $a = $this->bookedWork();
        $b = $this->bookedWork();
        $this->travelTo($a['starts']->copy()->subMinutes(5));
        $this->checkIn($a)->assertCreated();
        $this->checkIn($b)->assertCreated();

        $this->upload($a, 'after', null, 9)->assertCreated();
        $this->upload($b, 'after', null, 9)->assertCreated();   // the identical file
        $this->assertSame(['duplicate_photo'], DB::table('risk_signals')->pluck('kind')->all());

        // Same picture recompressed at another quality: different bytes, near-identical difference hash.
        $src = $this->photo(9)->getRealPath();
        $img = imagecreatefromjpeg($src);
        $path = tempnam(sys_get_temp_dir(), 'ev').'.jpg';
        imagejpeg($img, $path, 55);
        $this->as($b['worker'], 'worker')->post("/api/v1/me/assignments/{$b['assignment']}/photos", [
            'file' => new UploadedFile($path, 'r.jpg', 'image/jpeg', null, true), 'category' => 'after', 'client_uuid' => (string) Str::uuid(),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(['duplicate_photo', 'similar_photo'], DB::table('risk_signals')->orderBy('id')->pluck('kind')->all());

        $view = $this->as($b['token'], 'org:'.$b['org'])->getJson("/api/v1/organizations/{$b['org']}/tasks/{$b['task']}/assignments/{$b['assignment']}")->assertOk();
        $this->assertSame(['duplicate_photo', 'similar_photo'], array_column($view->json('risk_signals'), 'kind'));
        $this->assertNull($this->work($b)->json('risk_signals'));   // the worker view does not expose risk data
    }

    /** Covers REQ-SOP-003, REQ-SOP-007, REQ-SOP-001, REQ-SOP-002. */
    public function test_template_library_copy_edit_publish_and_use(): void
    {
        [$org, $token] = $this->verifiedOrg();
        $api = fn () => $this->as($token, 'org:'.$org);
        $list = $api()->getJson("/api/v1/organizations/{$org}/sop-templates")->assertOk();
        $this->assertCount(12, $list->json('data'));
        $this->assertSame(['platform'], array_values(array_unique(array_column($list->json('data'), 'scope'))));

        $copy = $api()->postJson("/api/v1/organizations/{$org}/sop-templates", ['name' => ['ar' => 'ترتيب رفوف شركتنا'], 'copy_from' => $this->templateId('merchandising')])->assertCreated();
        $id = $copy->json('id');
        $this->assertSame('draft', $copy->json('versions.0.status'));
        $schema = $copy->json('versions.0.schema');

        $bad = $schema;
        $bad['sections'][1]['fields'][] = ['key' => 'facings', 'type' => 'video', 'label' => ['ar' => 'x']];
        $api()->putJson("/api/v1/organizations/{$org}/sop-templates/{$id}/draft", ['schema' => $bad])->assertStatus(422)
            ->assertJsonPath('code', 'sop.invalid_schema')->assertJsonPath('problems', ['sections.1.fields.3.key: duplicate key facings', 'sections.1.fields.3.type: unsupported']);

        $schema['sections'][1]['fields'][] = ['key' => 'cooler_ok', 'type' => 'yes_no', 'label' => ['ar' => 'هل الثلاجة نظيفة؟'], 'required' => true];
        $api()->putJson("/api/v1/organizations/{$org}/sop-templates/{$id}/draft", ['schema' => $schema])->assertOk();
        $api()->postJson("/api/v1/organizations/{$org}/sop-templates/{$id}/publish")->assertOk()->assertJsonPath('versions.0.status', 'published');
        $api()->postJson("/api/v1/organizations/{$org}/sop-templates/{$id}/publish")->assertStatus(409)->assertJsonPath('code', 'sop.no_draft');
        $api()->putJson("/api/v1/organizations/{$org}/sop-templates/{$id}/draft", ['schema' => $schema])->assertOk()->assertJsonPath('versions.0.version', 2);

        $task = $api()->withHeaders($this->key())->postJson("/api/v1/organizations/{$org}/tasks", $this->taskPayload(['sop_template_id' => $id]))->assertCreated();
        $task->assertJsonPath('sop_template.version', 1)->assertJsonPath('sop_template.name.ar', 'ترتيب رفوف شركتنا');

        // Another organization cannot use or see this template.
        [$org2, $token2] = $this->verifiedOrg();
        $this->as($token2, 'org:'.$org2)->withHeaders($this->key())->postJson("/api/v1/organizations/{$org2}/tasks", $this->taskPayload(['sop_template_id' => $id]))
            ->assertStatus(422)->assertJsonPath('code', 'sop.not_found');
        $this->as($token2, 'org:'.$org2)->getJson("/api/v1/organizations/{$org2}/sop-templates/{$id}")->assertNotFound();
    }
}
