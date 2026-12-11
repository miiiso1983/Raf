<?php

namespace App\Modules\Academy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Academy\Services\Academy;
use App\Modules\Academy\Services\Passport;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** RafGo Academy for workers, organizations (company courses) and platform staff; Passport; public certificate check. */
class AcademyController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Academy $academy, private Passport $passport) {}

    // ---- Worker ----

    public function catalog(Request $request): JsonResponse
    {
        $w = $this->worker($request);
        $rows = DB::table('courses')->where('status', 'published')->orderByRaw("FIELD(kind, 'orientation', 'professional', 'company')")->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->academy->presentCourse($c, $w))->all()]);
    }

    public function course(Request $request, string $course): JsonResponse
    {
        $w = $this->worker($request);
        $c = DB::table('courses')->where(['ulid' => $course, 'status' => 'published'])->first() ?? throw DomainError::make('resource.not_found', 404);

        return response()->json($this->academy->presentCourse($c, $w, true));
    }

    public function completeLesson(Request $request, string $course, string $lesson): JsonResponse
    {
        $w = $this->worker($request);
        $c = DB::table('courses')->where(['ulid' => $course, 'status' => 'published'])->first() ?? throw DomainError::make('resource.not_found', 404);
        $this->academy->completeLesson($c, $w, $lesson);

        return response()->json($this->academy->presentCourse($c, $w));
    }

    public function attempt(Request $request, string $course): JsonResponse
    {
        $w = $this->worker($request);
        $c = DB::table('courses')->where(['ulid' => $course, 'status' => 'published'])->first() ?? throw DomainError::make('resource.not_found', 404);
        $answers = $request->validate(['answers' => ['required', 'array']])['answers'];

        return response()->json($this->academy->attempt($c, $w, $answers), 201);
    }

    public function myCertificates(Request $request): JsonResponse
    {
        $w = $this->worker($request);

        return response()->json(['data' => DB::table('certificates')->where('worker_profile_id', $w)->orderByDesc('issued_at')->get()->map(fn ($c) => $this->academy->presentCertificate($c))->all()]);
    }

    public function myPassport(Request $request): JsonResponse
    {
        return response()->json($this->passport->build($this->worker($request), 'self'));
    }

    public function updatePassport(Request $request): JsonResponse
    {
        $w = $this->worker($request);
        $d = $request->validate(['gamification_enabled' => ['required', 'boolean']]);
        DB::table('worker_profiles')->where('id', $w)->update(['gamification_enabled' => $d['gamification_enabled']]);

        return response()->json($this->passport->build($w, 'self'));
    }

    public function addPortfolio(Request $request): JsonResponse
    {
        $w = $this->worker($request);
        $d = $request->validate(['title' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:1000'],
            'photo' => ['required', 'file', 'max:5120', 'mimetypes:image/jpeg,image/png,image/webp']]);
        if (DB::table('portfolio_items')->where('worker_profile_id', $w)->whereIn('status', ['pending', 'approved'])->count() >= 30) {
            throw DomainError::make('portfolio.limit', 422);
        }
        $ulid = (string) Str::ulid();
        $path = $request->file('photo')->storeAs('portfolio/'.$w, $ulid.'.'.$request->file('photo')->extension(), 'local');
        DB::table('portfolio_items')->insert(['ulid' => $ulid, 'worker_profile_id' => $w, 'title' => $d['title'], 'description' => $d['description'] ?? null,
            'photo_path' => $path, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['id' => $ulid, 'status' => 'pending'], 201);
    }

    public function portfolioPhoto(string $item)
    {
        $p = DB::table('portfolio_items')->where('ulid', $item)->first() ?? abort(404);

        return Storage::disk('local')->response($p->photo_path, null, ['Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---- Organization ----

    public function orgPassport(Organization $organization, string $worker): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        $wid = DB::table('worker_profiles')->where('ulid', $worker)->value('id');
        if (! $wid || ! $this->passport->orgMayView($organization->id, (int) $wid)) {
            throw DomainError::make('resource.not_found', 404);
        }

        return response()->json($this->passport->build((int) $wid, 'organization'));
    }

    public function passportVisibility(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'org.profile.update');
        $v = $request->validate(['show_in_worker_passport' => ['required', 'boolean']])['show_in_worker_passport'];
        DB::table('organizations')->where('id', $organization->id)->update(['show_in_worker_passport' => $v]);

        return response()->json(['show_in_worker_passport' => $v]);
    }

    public function orgCourses(Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'tasks.view');
        // Own courses plus published platform professional courses (both can be required by a task).
        $rows = DB::table('courses')->where(fn ($q) => $q->where('organization_id', $organization->id)->orWhere(fn ($q) => $q->whereNull('organization_id')->where('kind', 'professional')->where('status', 'published')))
            ->where('status', '!=', 'archived')->orderByDesc('id')->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->academy->presentCourse($c) + ['own' => (int) $c->organization_id === $organization->id])->all()]);
    }

    public function orgCreate(Request $request, Organization $organization): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'training.manage');
        $c = $this->academy->create($this->courseRules($request, true), $request->user()->id, $organization->id);

        return response()->json($this->academy->presentCourse($c, null, true, true), 201);
    }

    public function orgShow(Organization $organization, string $course): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'training.manage');

        return response()->json($this->academy->presentCourse($this->orgCourse($organization, $course), null, true, true) + ['stats' => $this->stats($this->orgCourse($organization, $course))]);
    }

    public function orgUpdate(Request $request, Organization $organization, string $course): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'training.manage');

        return response()->json($this->academy->presentCourse($this->academy->update($this->orgCourse($organization, $course), $this->courseRules($request, false)), null, true, true));
    }

    public function orgStatus(Request $request, Organization $organization, string $course): JsonResponse
    {
        $this->authz->authorizeMembership($this->ctx->membership(), 'training.manage');
        $to = $request->validate(['status' => ['required', Rule::in(['published', 'archived'])]])['status'];
        $c = $this->orgCourse($organization, $course);

        return response()->json($this->academy->presentCourse($to === 'published' ? $this->academy->publish($c) : $this->academy->archive($c)));
    }

    // ---- Platform staff ----

    public function adminCourses(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.academy.manage');
        $rows = DB::table('courses')->whereNull('organization_id')->orderByRaw("FIELD(status, 'published', 'draft', 'archived')")->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->academy->presentCourse($c) + ['stats' => $this->stats($c)])->all()]);
    }

    public function adminCreate(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.academy.manage');

        return response()->json($this->academy->presentCourse($this->academy->create($this->courseRules($request, true, true), $request->user()->id, null), null, true, true), 201);
    }

    public function adminShow(Request $request, string $course): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.academy.manage');
        $c = $this->platformCourse($course);

        return response()->json($this->academy->presentCourse($c, null, true, true) + ['stats' => $this->stats($c)]);
    }

    public function adminUpdate(Request $request, string $course): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.academy.manage');

        return response()->json($this->academy->presentCourse($this->academy->update($this->platformCourse($course), $this->courseRules($request, false)), null, true, true));
    }

    public function adminStatus(Request $request, string $course): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.academy.manage');
        $to = $request->validate(['status' => ['required', Rule::in(['published', 'archived'])]])['status'];
        $c = $this->platformCourse($course);

        return response()->json($this->academy->presentCourse($to === 'published' ? $this->academy->publish($c) : $this->academy->archive($c)));
    }

    public function revoke(Request $request, string $code): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.academy.manage');
        $this->academy->revoke($code, $request->validate(['reason' => ['required', 'string', 'max:500']])['reason']);

        return response()->json(['revoked' => true]);
    }

    /** Anyone can check a certificate code; the answer says it is internal RafGo training, not an accredited qualification. */
    public function verify(string $code): JsonResponse
    {
        $cert = DB::table('certificates')->where('code', strtoupper($code))->first();
        if (! $cert) {
            return response()->json(['valid' => false], 404);
        }
        $w = DB::table('worker_profiles')->find($cert->worker_profile_id);

        return response()->json(['valid' => $cert->revoked_at === null, 'holder' => $w->first_name.' '.mb_substr($w->family_name, 0, 1).'.']
            + $this->academy->presentCertificate($cert) + ['notice' => __('academy.certificate_notice')]);
    }

    private function stats(object $c): array
    {
        return ['enrolled' => DB::table('enrollments')->where('course_id', $c->id)->count(), 'passed' => DB::table('certificates')->where('course_id', $c->id)->whereNull('revoked_at')->count(),
            'average_score' => ($v = DB::table('enrollments')->where('course_id', $c->id)->avg('best_score')) !== null ? round((float) $v) : null];
    }

    private function courseRules(Request $request, bool $create, bool $platform = false): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $request->validate([
            'kind' => [$platform ? 'required' : 'prohibited', Rule::in(['orientation', 'professional'])],
            'title' => [$req, 'array'], 'title.ar' => ['required_with:title', 'string', 'max:200'], 'title.en' => ['nullable', 'string', 'max:200'],
            'summary' => ['sometimes', 'nullable', 'array'], 'summary.ar' => ['nullable', 'string', 'max:1000'], 'summary.en' => ['nullable', 'string', 'max:1000'],
            'passing_score' => ['sometimes', 'integer', 'between:50,100'], 'estimated_minutes' => ['sometimes', 'integer', 'between:1,600'],
            'lessons' => [$req, 'array', 'min:1', 'max:40'], 'lessons.*.kind' => ['required', Rule::in(['text', 'video', 'document'])],
            'lessons.*.title' => ['required', 'array'], 'lessons.*.title.ar' => ['required', 'string', 'max:200'], 'lessons.*.title.en' => ['nullable', 'string', 'max:200'],
            'lessons.*.body' => ['nullable', 'array'], 'lessons.*.body.ar' => ['nullable', 'string', 'max:20000'], 'lessons.*.body.en' => ['nullable', 'string', 'max:20000'],
            'lessons.*.video_url' => ['nullable', 'url:https', 'max:500'], 'lessons.*.duration_min' => ['nullable', 'integer', 'between:1,180'],
            'questions' => [$req, 'array', 'min:1', 'max:50'], 'questions.*.prompt' => ['required', 'array'], 'questions.*.prompt.ar' => ['required', 'string', 'max:500'],
            'questions.*.options' => ['required', 'array', 'min:2', 'max:6'], 'questions.*.options.*.ar' => ['required', 'string', 'max:300'],
            'questions.*.correct' => ['required', 'array', 'min:1'], 'questions.*.correct.*' => ['integer', 'min:0'],
        ]);
    }

    private function orgCourse(Organization $org, string $ulid): object
    {
        return DB::table('courses')->where(['ulid' => $ulid, 'organization_id' => $org->id])->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function platformCourse(string $ulid): object
    {
        return DB::table('courses')->where('ulid', $ulid)->whereNull('organization_id')->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function worker(Request $request): int
    {
        return ($request->user()->workerProfile ?? throw DomainError::make('worker.profile_required', 403))->id;
    }
}
