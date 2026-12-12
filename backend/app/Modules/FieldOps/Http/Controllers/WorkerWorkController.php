<?php

namespace App\Modules\FieldOps\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Enterprise\Services\Catalog;
use App\Modules\FieldOps\Services\Attendance;
use App\Modules\FieldOps\Services\Evidence;
use App\Modules\FieldOps\Services\Extensions;
use App\Modules\FieldOps\Services\FormSchema;
use App\Modules\FieldOps\Services\Work;
use App\Modules\FieldOps\Support\WorkPresenter;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Shared\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The worker's side of a booking on the day: check in, fill the SOP form, add photos, submit (Phase 3). */
class WorkerWorkController extends Controller
{
    public function __construct(private WorkPresenter $presenter) {}

    public function show(Request $request, string $assignment): JsonResponse
    {
        return response()->json($this->presenter->present($this->mine($request, $assignment), requester: false));
    }

    /** The shelf plan of a product in this booking's task; gone once the booking is cancelled (REQ-PRD-001). */
    public function planogram(Request $request, string $assignment, string $product): StreamedResponse
    {
        $a = $this->mine($request, $assignment);
        $path = in_array($a->status, ['active', 'completed'], true) ? DB::table('task_products as tp')->join('products as p', 'p.id', '=', 'tp.product_id')
            ->where(['tp.task_id' => $a->task_id, 'p.ulid' => $product])->value('p.planogram_path') : null;

        return Catalog::planogramResponse($path);
    }

    public function checkIn(Request $request, string $assignment, Attendance $attendance): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(['gps', 'qr'])],
            'lat' => ['nullable', 'required_if:method,gps', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'required_if:method,gps', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'required_if:method,gps', 'integer', 'between:0,100000'],
            'qr_token' => ['nullable', 'required_if:method,qr', 'string', 'max:120'],
            'device_time' => ['nullable', 'date'], 'client_uuid' => ['required', 'uuid'], 'mock_location' => ['sometimes', 'boolean'], 'offline' => ['sometimes', 'boolean'],
        ]);
        $r = $attendance->checkIn($this->mine($request, $assignment), $data);

        return response()->json($r, empty($r['replayed']) ? 201 : 200);
    }

    public function uploadPhoto(Request $request, string $assignment, Evidence $evidence): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:10240'],
            'category' => ['required', Rule::in(FormSchema::PHOTO_CATEGORIES)], 'form_field_key' => ['nullable', 'string', 'max:60'],
            'client_uuid' => ['required', 'uuid'], 'captured_at' => ['nullable', 'date'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180'], 'accuracy_m' => ['nullable', 'integer', 'min:0'],
            'replaces' => ['nullable', 'string', 'size:26'],
        ]);
        [$photo, $created] = $evidence->store($this->mine($request, $assignment), $data['file'], $data);

        return response()->json($photo, $created ? 201 : 200);
    }

    public function saveDraft(Request $request, string $assignment, Work $work): JsonResponse
    {
        $data = $request->validate(['answers' => ['present', 'array']]);
        $work->saveDraft($this->mine($request, $assignment), $data['answers']);

        return response()->json(['status' => 'draft_saved']);
    }

    public function submit(Request $request, string $assignment, Work $work): JsonResponse
    {
        $data = $request->validate(['answers' => ['present', 'array']]);

        return response()->json($work->submit($this->mine($request, $assignment), $data['answers']));
    }

    public function requestExtension(Request $request, string $assignment, Extensions $extensions): JsonResponse
    {
        $data = $request->validate(['additional_minutes' => ['required', 'integer', 'between:15,480'], 'additional_pay_iqd' => ['required', 'integer', 'between:0,100000000']]);

        return response()->json($extensions->propose($this->mine($request, $assignment), 'worker', $data['additional_minutes'], $data['additional_pay_iqd']), 201);
    }

    public function decideExtension(Request $request, string $assignment, string $extension, Extensions $extensions): JsonResponse
    {
        $accept = $request->validate(['accept' => ['required', 'boolean']])['accept'];

        return response()->json($extensions->decide($this->mine($request, $assignment), $extension, 'worker', $accept));
    }

    private function mine(Request $request, string $ulid): Assignment
    {
        $worker = $request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 403);

        return Assignment::where(['ulid' => $ulid, 'worker_profile_id' => $worker->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }
}
