<?php

namespace App\Modules\FieldOps\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SOP / form templates (REQ-SOP-003): drafts are editable, published versions are immutable, and a booking keeps the
 * version it was booked with. Organizations start from a platform template or from scratch.
 */
class Sops
{
    public function __construct(private FormSchema $forms, private AuditLogger $audit) {}

    public function list(int $orgId): array
    {
        return DB::table('sop_templates as t')->leftJoin('sop_versions as v', 'v.id', '=', 't.latest_version_id')
            ->where(fn ($q) => $q->whereNull('t.organization_id')->orWhere('t.organization_id', $orgId))->where('t.status', 'active')
            ->orderByRaw('t.organization_id IS NULL')->orderBy('t.id')
            ->get(['t.ulid', 't.key', 't.name', 't.organization_id', 'v.version', 'v.ulid as version_id', 'v.published_at'])
            ->map(fn ($t) => ['id' => $t->ulid, 'key' => $t->key, 'name' => json_decode($t->name, true), 'scope' => $t->organization_id ? 'organization' : 'platform',
                'latest_version' => $t->version ? ['id' => $t->version_id, 'version' => (int) $t->version, 'published_at' => $t->published_at] : null])->all();
    }

    public function show(int $orgId, string $ulid): array
    {
        $t = $this->template($orgId, $ulid);
        $versions = DB::table('sop_versions')->where('sop_template_id', $t->id)->orderByDesc('version')->get();

        return ['id' => $t->ulid, 'key' => $t->key, 'name' => json_decode($t->name, true), 'scope' => $t->organization_id ? 'organization' : 'platform',
            'versions' => $versions->map(fn ($v) => ['id' => $v->ulid, 'version' => (int) $v->version, 'status' => $v->status, 'published_at' => $v->published_at, 'schema' => json_decode($v->schema, true)])->all()];
    }

    /** New organization template, optionally copied from a platform or own template's latest version. */
    public function create(int $orgId, array $name, ?string $copyFrom, ?array $schema): array
    {
        if ($copyFrom) {
            $src = $this->template($orgId, $copyFrom);
            $schema = json_decode(DB::table('sop_versions')->where('id', $src->latest_version_id)->value('schema'), true);
        }
        $schema ??= ['sections' => [['key' => 'work', 'title' => ['ar' => 'العمل', 'en' => 'Work'], 'fields' => [['key' => 'notes', 'type' => 'text', 'label' => ['ar' => 'ملاحظات', 'en' => 'Notes']]]]]];
        $this->assertSchema($schema);

        return DB::transaction(function () use ($orgId, $name, $schema) {
            $ulid = (string) Str::ulid();
            $id = DB::table('sop_templates')->insertGetId(['ulid' => $ulid, 'organization_id' => $orgId, 'key' => 'org_'.strtolower(Str::random(10)),
                'name' => json_encode($name, JSON_UNESCAPED_UNICODE), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('sop_versions')->insert(['ulid' => (string) Str::ulid(), 'sop_template_id' => $id, 'version' => 1, 'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE),
                'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

            return $this->show($orgId, $ulid);
        });
    }

    /** Saves the draft (creating the next draft version if the latest is published). Published versions never change. */
    public function saveDraft(int $orgId, string $ulid, array $schema): array
    {
        $t = $this->template($orgId, $ulid, ownOnly: true);
        $this->assertSchema($schema);
        $draft = DB::table('sop_versions')->where(['sop_template_id' => $t->id, 'status' => 'draft'])->first();
        if ($draft) {
            DB::table('sop_versions')->where('id', $draft->id)->update(['schema' => json_encode($schema, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        } else {
            DB::table('sop_versions')->insert(['ulid' => (string) Str::ulid(), 'sop_template_id' => $t->id, 'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE),
                'version' => (int) DB::table('sop_versions')->where('sop_template_id', $t->id)->max('version') + 1, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $this->show($orgId, $ulid);
    }

    public function publish(int $orgId, string $ulid): array
    {
        $t = $this->template($orgId, $ulid, ownOnly: true);
        $draft = DB::table('sop_versions')->where(['sop_template_id' => $t->id, 'status' => 'draft'])->first() ?? throw DomainError::make('sop.no_draft', 409);
        $this->assertSchema(json_decode($draft->schema, true));
        DB::transaction(function () use ($t, $draft) {
            DB::table('sop_versions')->where('id', $draft->id)->update(['status' => 'published', 'published_at' => now(), 'published_by' => auth()->id(), 'schema_hash' => hash('sha256', $draft->schema), 'updated_at' => now()]);
            DB::table('sop_templates')->where('id', $t->id)->update(['latest_version_id' => $draft->id, 'updated_at' => now()]);
        });
        $this->audit->record('sop.published', null, null, ['template' => $ulid, 'version' => (int) $draft->version]);

        return $this->show($orgId, $ulid);
    }

    private function template(int $orgId, string $ulid, bool $ownOnly = false): object
    {
        $q = DB::table('sop_templates')->where('ulid', $ulid)->where('status', 'active');
        $ownOnly ? $q->where('organization_id', $orgId) : $q->where(fn ($w) => $w->whereNull('organization_id')->orWhere('organization_id', $orgId));

        return $q->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function assertSchema(array $schema): void
    {
        if ($errors = $this->forms->schemaErrors($schema)) {
            throw DomainError::make('sop.invalid_schema', 422, [], ['problems' => $errors]);
        }
    }
}
