<?php

namespace App\Modules\Academy\Services;

use App\Modules\Academy\Models\Course;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Shared\Support\Memo;
use App\Modules\Trust\Services\Levels;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * RafGo Academy (REQ-ACD-001..003, AT-44/45). Courses with lessons and a quiz; passing issues a certificate with a
 * verifiable code. Certificates are RafGo internal training records and say so: never presented as externally accredited.
 * Content is edited while a course is a draft; a published course is frozen so every certificate matches what was taught.
 */
class Academy
{
    public function __construct(private Settings $settings, private AuditLogger $audit, private Notifier $notifier, private Levels $levels) {}

    public function create(array $d, int $userId, ?int $orgId): object
    {
        $id = DB::table('courses')->insertGetId([
            'ulid' => (string) Str::ulid(), 'organization_id' => $orgId, 'kind' => $orgId ? 'company' : $d['kind'],
            'title' => json_encode($d['title'], JSON_UNESCAPED_UNICODE), 'summary' => isset($d['summary']) ? json_encode($d['summary'], JSON_UNESCAPED_UNICODE) : null,
            'passing_score' => $d['passing_score'] ?? 70, 'estimated_minutes' => $d['estimated_minutes'] ?? 15, 'status' => 'draft',
            'created_by_user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->saveContent($id, $d);
        $this->audit->record('academy.course_created', Course::find($id), null, ['kind' => $orgId ? 'company' : $d['kind']]);

        return DB::table('courses')->find($id);
    }

    public function update(object $c, array $d): object
    {
        if ($c->status !== 'draft') {
            throw DomainError::make('academy.course_frozen', 409);
        }
        DB::table('courses')->where('id', $c->id)->update(array_filter([
            'title' => isset($d['title']) ? json_encode($d['title'], JSON_UNESCAPED_UNICODE) : null,
            'summary' => isset($d['summary']) ? json_encode($d['summary'], JSON_UNESCAPED_UNICODE) : null,
            'passing_score' => $d['passing_score'] ?? null, 'estimated_minutes' => $d['estimated_minutes'] ?? null,
        ], fn ($v) => $v !== null) + ['updated_at' => now()]);
        $this->saveContent($c->id, $d);

        return DB::table('courses')->find($c->id);
    }

    /** Replace lessons and/or questions (draft only). */
    private function saveContent(int $courseId, array $d): void
    {
        if (isset($d['lessons'])) {
            DB::table('lessons')->where('course_id', $courseId)->delete();
            foreach (array_values($d['lessons']) as $i => $l) {
                DB::table('lessons')->insert([
                    'ulid' => (string) Str::ulid(), 'course_id' => $courseId, 'position' => $i + 1, 'kind' => $l['kind'],
                    'title' => json_encode($l['title'], JSON_UNESCAPED_UNICODE), 'body' => isset($l['body']) ? json_encode($l['body'], JSON_UNESCAPED_UNICODE) : null,
                    'video_url' => $l['video_url'] ?? null, 'duration_min' => $l['duration_min'] ?? 3,
                ]);
            }
        }
        if (isset($d['questions'])) {
            DB::table('quiz_questions')->where('course_id', $courseId)->delete();
            foreach (array_values($d['questions']) as $i => $q) {
                $n = count($q['options']);
                foreach ($q['correct'] as $k) {
                    if (! is_int($k) || $k < 0 || $k >= $n) {
                        throw DomainError::make('academy.invalid_question', 422, ['position' => $i + 1]);
                    }
                }
                DB::table('quiz_questions')->insert([
                    'ulid' => (string) Str::ulid(), 'course_id' => $courseId, 'position' => $i + 1,
                    'prompt' => json_encode($q['prompt'], JSON_UNESCAPED_UNICODE), 'options' => json_encode($q['options'], JSON_UNESCAPED_UNICODE),
                    'correct' => json_encode(array_values(array_unique($q['correct']))),
                ]);
            }
        }
    }

    public function publish(object $c): object
    {
        if ($c->status !== 'draft') {
            throw DomainError::make('academy.course_frozen', 409);
        }
        if (! DB::table('lessons')->where('course_id', $c->id)->exists() || ! DB::table('quiz_questions')->where('course_id', $c->id)->exists()) {
            throw DomainError::make('academy.course_incomplete', 422);
        }
        DB::table('courses')->where('id', $c->id)->update(['status' => 'published', 'published_at' => now(), 'updated_at' => now()]);
        $this->audit->record('academy.course_published', Course::find($c->id), ['status' => 'draft'], ['status' => 'published']);

        return DB::table('courses')->find($c->id);
    }

    public function archive(object $c): object
    {
        DB::table('courses')->where('id', $c->id)->update(['status' => 'archived', 'updated_at' => now()]);
        DB::table('task_required_courses')->where('course_id', $c->id)->whereIn('task_id', DB::table('tasks')->whereIn('posting_status', ['draft'])->pluck('id'))->delete();
        $this->audit->record('academy.course_archived', Course::find($c->id), ['status' => $c->status], ['status' => 'archived']);

        return DB::table('courses')->find($c->id);
    }

    public function enroll(object $c, int $workerId): object
    {
        if ($c->status !== 'published') {
            throw DomainError::make('resource.not_found', 404);
        }
        DB::table('enrollments')->insertOrIgnore(['course_id' => $c->id, 'worker_profile_id' => $workerId, 'completed_lessons' => '[]', 'started_at' => now()]);

        return DB::table('enrollments')->where(['course_id' => $c->id, 'worker_profile_id' => $workerId])->first();
    }

    public function completeLesson(object $c, int $workerId, string $lessonUlid): object
    {
        $e = $this->enroll($c, $workerId);
        $lesson = DB::table('lessons')->where(['course_id' => $c->id, 'ulid' => $lessonUlid])->first() ?? throw DomainError::make('resource.not_found', 404);
        $done = json_decode($e->completed_lessons, true);
        if (! in_array($lesson->ulid, $done, true)) {
            $done[] = $lesson->ulid;
            DB::table('enrollments')->where('id', $e->id)->update(['completed_lessons' => json_encode($done)]);
        }

        return DB::table('enrollments')->find($e->id);
    }

    /** Grade a quiz attempt; passing with all lessons done issues the certificate (AT-45). */
    public function attempt(object $c, int $workerId, array $answers): array
    {
        $e = $this->enroll($c, $workerId);
        $limit = (int) $this->settings->get('academy.quiz_attempts_per_day');
        if (DB::table('quiz_attempts')->where('enrollment_id', $e->id)->where('created_at', '>=', now()->subDay())->count() >= $limit) {
            throw DomainError::make('academy.attempts_exhausted', 429, ['limit' => $limit]);
        }
        $lessons = DB::table('lessons')->where('course_id', $c->id)->pluck('ulid')->all();
        if (array_diff($lessons, json_decode($e->completed_lessons, true))) {
            throw DomainError::make('academy.lessons_incomplete', 422);
        }
        $questions = DB::table('quiz_questions')->where('course_id', $c->id)->orderBy('position')->get();
        $right = 0;
        $review = [];
        foreach ($questions as $q) {
            $given = $answers[$q->ulid] ?? null;
            $given = is_array($given) ? array_values(array_unique(array_map('intval', $given))) : (is_int($given) ? [$given] : []);
            sort($given);
            $correct = json_decode($q->correct, true);
            sort($correct);
            $ok = $given === $correct;
            $right += $ok ? 1 : 0;
            $review[] = ['question_id' => $q->ulid, 'correct' => $ok];   // which ones were wrong, never the right answer
        }
        $score = (int) round(100 * $right / max(1, $questions->count()));
        $passed = $score >= (int) $c->passing_score;

        return DB::transaction(function () use ($c, $e, $workerId, $answers, $score, $passed, $review) {
            DB::table('quiz_attempts')->insert(['enrollment_id' => $e->id, 'answers' => json_encode($answers), 'score' => $score, 'passed' => $passed, 'created_at' => now()]);
            DB::table('enrollments')->where('id', $e->id)->update([
                'attempts' => DB::raw('attempts + 1'), 'best_score' => max((int) $e->best_score, $score),
                'status' => $passed ? 'passed' : $e->status, 'passed_at' => $passed && ! $e->passed_at ? now() : $e->passed_at,
            ]);
            $cert = null;
            if ($passed) {
                $cert = $this->issue($c, $workerId, $score);
            }

            return ['score' => $score, 'passed' => $passed, 'passing_score' => (int) $c->passing_score, 'review' => $review,
                'certificate' => $cert ? $this->presentCertificate($cert) : null];
        });
    }

    private function issue(object $c, int $workerId, int $score): object
    {
        $existing = DB::table('certificates')->where(['worker_profile_id' => $workerId, 'course_id' => $c->id])->first();
        if ($existing) {
            return $existing;
        }
        do {
            $code = 'RG-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));
        } while (DB::table('certificates')->where('code', $code)->exists());
        DB::table('certificates')->insert(['code' => $code, 'worker_profile_id' => $workerId, 'course_id' => $c->id, 'score' => $score, 'issued_at' => now()]);
        $userId = (int) DB::table('worker_profiles')->where('id', $workerId)->value('user_id');
        $this->notifier->notify($userId, 'academy', 'academy.certificate_issued', ['course' => json_decode($c->title, true), 'code' => $code], "cert:$code");
        DB::afterCommit(fn () => $this->levels->evaluate($workerId));

        return DB::table('certificates')->where('code', $code)->first();
    }

    public function revoke(string $code, string $reason): void
    {
        $n = DB::table('certificates')->where('code', $code)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoke_reason' => $reason]);
        if ($n !== 1) {
            throw DomainError::make('resource.not_found', 404);
        }
        $this->audit->record('academy.certificate_revoked', null, null, ['code' => $code, 'reason' => $reason]);
    }

    /** Courses a task requires that the worker has not passed (REQ-ACD-002); orientation when required (BR-ACC-05). */
    /** Loads the required courses of many tasks in one query (feeds and lists call missingFor per task). */
    public static function preloadRequired(array $taskIds): void
    {
        $memo = Memo::get();
        $map = DB::table('task_required_courses')->whereIn('task_id', $taskIds)->get(['task_id', 'course_id'])->groupBy('task_id');
        foreach ($taskIds as $id) {
            $memo->put("task.required_courses.$id", $map->get($id)?->pluck('course_id')->map(fn ($v) => (int) $v)->all() ?? []);
        }
    }

    public function missingFor(int $taskId, int $workerId, ?int $orgId = null): array
    {
        $memo = Memo::get();
        $required = $memo->remember("task.required_courses.$taskId", fn () => DB::table('task_required_courses as r')->join('courses as c', 'c.id', '=', 'r.course_id')->where('r.task_id', $taskId)->pluck('c.id')->all());
        if ($this->settings->get('academy.orientation_required')) {
            $orientation = $memo->remember('academy.orientation_ids', fn () => DB::table('courses')->where(['kind' => 'orientation', 'status' => 'published'])->pluck('id')->all());
            $required = array_merge($required, $orientation);
        }
        if (! $required) {
            return [];
        }
        $passed = $memo->remember("worker.passed_courses.$workerId", fn () => DB::table('certificates')->where('worker_profile_id', $workerId)->whereNull('revoked_at')->pluck('course_id')->all());

        $missing = array_diff(array_unique($required), $passed);
        if (! $missing) {
            return [];
        }

        return DB::table('courses')->whereIn('id', $missing)->get(['ulid', 'title', 'kind'])
            ->map(fn ($c) => ['id' => $c->ulid, 'title' => json_decode($c->title, true), 'kind' => $c->kind])->values()->all();
    }

    public function presentCourse(object $c, ?int $workerId = null, bool $full = false, bool $editor = false): array
    {
        $out = [
            'id' => $c->ulid, 'kind' => $c->kind, 'title' => json_decode($c->title, true), 'summary' => $c->summary ? json_decode($c->summary, true) : null,
            'status' => $c->status, 'passing_score' => (int) $c->passing_score, 'estimated_minutes' => (int) $c->estimated_minutes,
            'organization' => $c->organization_id ? DB::table('organizations')->where('id', $c->organization_id)->value('legal_name') : null,
            'lessons_count' => DB::table('lessons')->where('course_id', $c->id)->count(),
            'questions_count' => DB::table('quiz_questions')->where('course_id', $c->id)->count(),
        ];
        if ($workerId) {
            $e = DB::table('enrollments')->where(['course_id' => $c->id, 'worker_profile_id' => $workerId])->first();
            $cert = DB::table('certificates')->where(['course_id' => $c->id, 'worker_profile_id' => $workerId])->whereNull('revoked_at')->first();
            $out['enrollment'] = $e ? ['status' => $e->status, 'completed_lessons' => json_decode($e->completed_lessons, true), 'best_score' => $e->best_score, 'attempts' => (int) $e->attempts] : null;
            $out['certificate'] = $cert ? $this->presentCertificate($cert) : null;
        }
        if ($full) {
            $out['lessons'] = DB::table('lessons')->where('course_id', $c->id)->orderBy('position')->get()->map(fn ($l) => [
                'id' => $l->ulid, 'position' => (int) $l->position, 'kind' => $l->kind, 'title' => json_decode($l->title, true),
                'body' => $l->body ? json_decode($l->body, true) : null, 'video_url' => $l->video_url, 'duration_min' => (int) $l->duration_min,
            ])->all();
            $out['questions'] = DB::table('quiz_questions')->where('course_id', $c->id)->orderBy('position')->get()->map(fn ($q) => [
                'id' => $q->ulid, 'prompt' => json_decode($q->prompt, true), 'options' => json_decode($q->options, true),
                'multiple' => count(json_decode($q->correct, true)) > 1,
            ] + ($editor ? ['correct' => json_decode($q->correct, true)] : []))->all();
        }

        return $out;
    }

    public function presentCertificate(object $cert): array
    {
        $c = DB::table('courses')->find($cert->course_id);

        return ['code' => $cert->code, 'course' => json_decode($c->title, true), 'course_kind' => $c->kind, 'score' => (int) $cert->score,
            'issued_at' => Carbon::parse($cert->issued_at)->toIso8601String(), 'revoked' => $cert->revoked_at !== null,
            'issuer' => $c->organization_id ? DB::table('organizations')->where('id', $c->organization_id)->value('legal_name') : 'RafGo Academy',
            'accreditation' => 'internal'];
    }
}
