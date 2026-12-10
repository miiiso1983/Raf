<?php

namespace App\Modules\Verification\Http\Controllers;

use App\Modules\Access\Services\Authorizer;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Verification\Models\VerificationCase;
use App\Modules\Verification\Services\VerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Admin Verification Center (REQ-VER-008). */
class AdminVerificationController
{
    public function __construct(private Authorizer $authz) {}

    public function index(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.verification.view');
        $q = VerificationCase::query()->orderBy('sla_due_at');
        $status = $request->query('status', 'open');
        $status === 'open' ? $q->whereIn('status', VerificationCase::OPEN) : $q->where('status', $status);
        if ($type = $request->query('subject_type')) {
            $q->where('subject_type', $type);
        }
        $page = $q->cursorPaginate(min((int) $request->query('limit', 25), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn ($c) => $this->summary($c)),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    public function show(Request $request, string $case): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.verification.view');
        $c = VerificationCase::where('ulid', $case)->firstOrFail();
        $canSeeDocs = $this->authz->platformCan($request->user(), 'admin.verification.documents.view');
        $docs = DB::table('verification_documents')->where(['subject_type' => $c->subject_type, 'subject_id' => $c->subject_id])->whereNull('purged_at')->get();

        return response()->json($this->summary($c) + [
            'subject' => $this->subjectDetails($c),
            'documents' => $docs->map(fn ($d) => ['id' => $d->ulid, 'doc_type' => $d->doc_type, 'mime' => $d->mime, 'viewable' => $canSeeDocs, 'uploaded_at' => $d->created_at]),
            'history' => DB::table('verification_events')->where('case_id', $c->id)->orderBy('id')->get(['from_status', 'to_status', 'reason_code', 'note', 'created_at']),
        ]);
    }

    /** Every view of an identity document is logged (REQ-VER-003). */
    public function document(Request $request, string $case, string $document, AuditLogger $audit): StreamedResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.verification.documents.view');
        $c = VerificationCase::where('ulid', $case)->firstOrFail();
        $d = DB::table('verification_documents')->where(['ulid' => $document, 'subject_type' => $c->subject_type, 'subject_id' => $c->subject_id])->whereNull('purged_at')->first();
        abort_if(! $d, 404);
        DB::table('document_access_log')->insert([
            'document_id' => $d->id, 'viewer_user_id' => $request->user()->id, 'purpose' => 'verification_review',
            'ip' => $request->ip(), 'created_at' => now()->format('Y-m-d H:i:s.v'),
        ]);
        $audit->record('verification.document_viewed', $c, null, ['document' => $d->ulid]);

        return Storage::disk($d->disk)->response($d->storage_path, null, [
            'Content-Type' => $d->mime, 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function decide(Request $request, string $case, VerificationService $service): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.verification.decide');
        $data = $request->validate([
            'decision' => ['required', 'in:under_review,verified,rejected,info_requested'],
            'reason_code' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $c = VerificationCase::where('ulid', $case)->firstOrFail();
        if ($c->submitted_by === $request->user()->id) {
            throw DomainError::make('verification.self_review', 403); // REQ-TEN-006
        }
        $c = $service->decide($c, $request->user(), $data['decision'], $data['reason_code'] ?? null, $data['note'] ?? null);

        return response()->json($this->summary($c));
    }

    private function summary(VerificationCase $c): array
    {
        return [
            'id' => $c->ulid, 'subject_type' => $c->subject_type, 'status' => $c->status,
            'submitted_at' => $c->submitted_at, 'sla_due_at' => $c->sla_due_at, 'overdue' => $c->sla_due_at->isPast() && in_array($c->status, VerificationCase::OPEN, true),
            'decided_at' => $c->decided_at, 'decision_reason_code' => $c->decision_reason_code,
        ];
    }

    private function subjectDetails(VerificationCase $c): array
    {
        $s = $c->subjectModel();
        if ($c->subject_type === 'worker_profile') {
            return [
                'id' => $s->ulid, 'full_name' => $s->fullName(), 'birth_date' => $s->birth_date->toDateString(), 'age' => $s->ageOn(now()),
                'governorate_code' => DB::table('governorates')->where('id', $s->governorate_id)->value('code'),
                'phone' => $s->user->phone_e164, 'experience_years' => $s->experience_years,
            ];
        }

        return ['id' => $s->ulid, 'type' => $s->type, 'legal_name' => $s->legal_name, 'trade_name' => $s->trade_name, 'registration_number' => $s->registration_number, 'address' => $s->address];
    }
}
