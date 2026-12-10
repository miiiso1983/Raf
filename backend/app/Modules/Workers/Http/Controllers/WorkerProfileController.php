<?php

namespace App\Modules\Workers\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Verification\Services\VerificationService;
use App\Modules\Workers\Http\Resources\OwnWorkerProfileResource;
use App\Modules\Workers\Models\WorkerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Worker self-service profile (REQ-VER-001..003). */
class WorkerProfileController
{
    public function show(Request $request): OwnWorkerProfileResource
    {
        $p = $request->user()->workerProfile ?? throw DomainError::make('resource.not_found', 404);

        return new OwnWorkerProfileResource($p);
    }

    public function upsert(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:60'],
            'father_name' => ['required', 'string', 'max:60'],
            'grandfather_name' => ['required', 'string', 'max:60'],
            'family_name' => ['required', 'string', 'max:60'],
            'birth_date' => ['required', 'date', 'before:today', 'after:1940-01-01'],
            'gender' => ['nullable', 'in:male,female'],
            'governorate_code' => ['required', 'exists:governorates,code'],
            'district_code' => ['nullable', 'exists:districts,code'],
            'home_location.lat' => ['required', 'numeric', 'between:29,38'],
            'home_location.lng' => ['required', 'numeric', 'between:38,49'],
            'transport_mode' => ['required', 'in:none,motorbike,car,public'],
            'experience_years' => ['required', 'integer', 'between:0,50'],
            'past_experience' => ['nullable', 'string', 'max:2000'],
            'bio' => ['nullable', 'string', 'max:1000'],
            'skills' => ['nullable', 'array', 'max:30'],
            'skills.*' => ['string', 'exists:skills,key'],
            'preferred_areas' => ['nullable', 'array', 'max:20'],
            'preferred_areas.*.governorate_code' => ['required', 'exists:governorates,code'],
            'preferred_areas.*.district_code' => ['nullable', 'exists:districts,code'],
            'availability' => ['nullable', 'array', 'max:21'],
            'availability.*.weekday' => ['required', 'integer', 'between:0,6'],
            'availability.*.start' => ['required', 'date_format:H:i'],
            'availability.*.end' => ['required', 'date_format:H:i', 'after:availability.*.start'],
        ]);
        $user = $request->user();

        $profile = DB::transaction(function () use ($user, $data) {
            $p = WorkerProfile::where('user_id', $user->id)->lockForUpdate()->first() ?? new WorkerProfile();
            $isNew = ! $p->exists;
            $identityChanged = ! $isNew && ($p->birth_date?->toDateString() !== $data['birth_date']
                || $p->fullName() !== trim("{$data['first_name']} {$data['father_name']} {$data['grandfather_name']} {$data['family_name']}"));

            $p->fill(collect($data)->only(['first_name', 'father_name', 'grandfather_name', 'family_name', 'birth_date', 'gender', 'transport_mode', 'experience_years', 'past_experience', 'bio'])->all());
            $p->governorate_id = DB::table('governorates')->where('code', $data['governorate_code'])->value('id');
            $p->district_id = isset($data['district_code']) ? DB::table('districts')->where('code', $data['district_code'])->value('id') : null;
            $p->setHomeLocation($data['home_location']['lat'], $data['home_location']['lng']);
            if ($isNew) {
                $p->user_id = $user->id;
            }
            // REQ-VER-009: identity change on a verified profile sends it back to review.
            if ($identityChanged && in_array($p->verification_status, ['verified', 'verification_pending', 'under_review'], true)) {
                $p->verification_status = 'under_review';
            }
            $p->save();

            if (array_key_exists('skills', $data)) {
                DB::table('worker_skills')->where('worker_profile_id', $p->id)->delete();
                $ids = DB::table('skills')->whereIn('key', $data['skills'] ?? [])->pluck('id');
                DB::table('worker_skills')->insert($ids->map(fn ($id) => ['worker_profile_id' => $p->id, 'skill_id' => $id, 'level' => 'basic'])->all());
            }
            if (array_key_exists('preferred_areas', $data)) {
                DB::table('worker_areas')->where('worker_profile_id', $p->id)->delete();
                foreach ($data['preferred_areas'] ?? [] as $a) {
                    DB::table('worker_areas')->insertOrIgnore([
                        'worker_profile_id' => $p->id,
                        'governorate_id' => DB::table('governorates')->where('code', $a['governorate_code'])->value('id'),
                        'district_id' => isset($a['district_code']) ? DB::table('districts')->where('code', $a['district_code'])->value('id') : null,
                    ]);
                }
            }
            if (array_key_exists('availability', $data)) {
                DB::table('worker_availability')->where('worker_profile_id', $p->id)->delete();
                DB::table('worker_availability')->insert(array_map(fn ($a) => [
                    'worker_profile_id' => $p->id, 'weekday' => $a['weekday'], 'start_time' => $a['start'], 'end_time' => $a['end'],
                ], $data['availability'] ?? []));
            }

            return [$p, $isNew];
        });
        [$p, $isNew] = $profile;
        $audit->record($isNew ? 'worker.profile_created' : 'worker.profile_updated', $p);

        return (new OwnWorkerProfileResource($p->fresh()))->response()->setStatusCode($isNew ? 201 : 200);
    }

    /** Private ID upload (REQ-VER-003). Stored on the private disk, never publicly addressable. */
    public function uploadDocument(Request $request, AuditLogger $audit): JsonResponse
    {
        $p = $request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 422);
        $data = $request->validate([
            'doc_type' => ['required', 'in:national_id_front,national_id_back,passport,residence_card'],
            'file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,application/pdf', 'max:8192'],
            'id_number' => ['nullable', 'string', 'max:40'],
        ]);
        $file = $data['file'];
        $disk = config('filesystems.private_disk', 'local');
        $path = 'verification/'.$p->ulid.'/'.Str::ulid().'.'.($file->extension() ?: 'bin');
        Storage::disk($disk)->put($path, file_get_contents($file->getRealPath()));
        $hmacKey = config('rafgo.hmac_key') ?: config('app.key');
        $ulid = (string) Str::ulid();
        DB::table('verification_documents')->insert([
            'ulid' => $ulid, 'subject_type' => 'worker_profile', 'subject_id' => $p->id, 'owner_user_id' => $request->user()->id,
            'doc_type' => $data['doc_type'], 'disk' => $disk, 'storage_path' => $path, 'sha256' => hash_file('sha256', $file->getRealPath()),
            'mime' => $file->getMimeType(), 'bytes' => $file->getSize(),
            'id_number_hash' => isset($data['id_number']) ? hash_hmac('sha256', preg_replace('/\s+/', '', $data['id_number']), $hmacKey) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $audit->record('verification.document_uploaded', $p, null, ['doc_type' => $data['doc_type'], 'document' => $ulid]);

        return response()->json(['id' => $ulid, 'doc_type' => $data['doc_type']], 201);
    }

    public function submitVerification(Request $request, VerificationService $verification): JsonResponse
    {
        $p = $request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 422);
        $case = $verification->submit($p, $request->user());

        return response()->json(['status' => $p->fresh()->verification_status, 'case_id' => $case->ulid], 202);
    }

    public function verificationStatus(Request $request): JsonResponse
    {
        $p = $request->user()->workerProfile;
        $docs = $p ? DB::table('verification_documents')->where(['subject_type' => 'worker_profile', 'subject_id' => $p->id])->whereNull('purged_at')->pluck('doc_type') : collect();
        $case = $p ? DB::table('verification_cases')->where(['subject_type' => 'worker_profile', 'subject_id' => $p->id])->orderByDesc('id')->first() : null;

        return response()->json([
            'status' => $p?->verification_status ?? 'registered',
            'documents' => $docs->values(),
            'can_book' => $p?->verification_status === 'verified',
            'last_decision' => $case ? ['status' => $case->status, 'reason_code' => $case->decision_reason_code] : null,
        ]);
    }
}
