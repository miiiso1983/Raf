<?php

namespace Tests\Feature\Phase6;

use App\Modules\Settings\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Phase5\EnterpriseHelpers;
use Tests\TestCase;

/** Phase 6 Academy (REQ-ACD-001..004, AT-44, AT-45) and Passport (REQ-PSP-001/002). */
class AcademyPassportTest extends TestCase
{
    use EnterpriseHelpers, RefreshDatabase;

    private function course(array $over = []): array
    {
        return array_merge([
            'title' => ['ar' => 'معايير عرض منتجاتنا', 'en' => 'Our display standards'], 'passing_score' => 80,
            'lessons' => [
                ['kind' => 'text', 'title' => ['ar' => 'ترتيب الواجهة'], 'body' => ['ar' => 'ضع المنتج الأكثر مبيعاً في مستوى النظر.']],
                ['kind' => 'video', 'title' => ['ar' => 'فيديو توضيحي'], 'video_url' => 'https://videos.example/display.mp4'],
            ],
            'questions' => [
                ['prompt' => ['ar' => 'أين يوضع المنتج الأكثر مبيعاً؟'], 'options' => [['ar' => 'في الأسفل'], ['ar' => 'بمستوى النظر']], 'correct' => [1]],
                ['prompt' => ['ar' => 'اختر الصحيح'], 'options' => [['ar' => 'تنظيف الرف'], ['ar' => 'إخفاء السعر'], ['ar' => 'تدوير المنتج']], 'correct' => [0, 2]],
            ],
        ], $over);
    }

    public function test_company_course_gates_a_task_and_passing_issues_a_verifiable_certificate(): void
    {
        [$org, $token] = $this->verifiedOrg();
        // AT-44: a company creates and publishes its own course.
        $created = $this->api($token, $org, 'POST', '/courses', $this->course())->assertCreated()->assertJsonPath('kind', 'company')->assertJsonPath('status', 'draft');
        $course = $created->json('id');
        $this->assertSame([1], $created->json('questions.0.correct'));   // editors see answers
        $this->api($token, $org, 'POST', '/courses', ['title' => ['ar' => 'x'], 'lessons' => [['kind' => 'text', 'title' => ['ar' => 'x']]], 'questions' => [['prompt' => ['ar' => 'x'], 'options' => [['ar' => 'a'], ['ar' => 'b']], 'correct' => [5]]]])
            ->assertStatus(422)->assertJsonPath('code', 'academy.invalid_question');
        $this->api($token, $org, 'POST', "/courses/$course/status", ['status' => 'published'])->assertOk()->assertJsonPath('status', 'published');
        $this->api($token, $org, 'PATCH', "/courses/$course", ['passing_score' => 50])->assertStatus(409)->assertJsonPath('code', 'academy.course_frozen');

        // A task requires the course (REQ-ACD-002); a worker without it is not eligible.
        $task = $this->publishedTask($org, $token, ['required_course_ids' => [$course]]);
        [$w] = $this->verifiedWorker();
        $this->book($w, $task)->assertStatus(422)->assertJsonPath('reason', 'training_required');
        $this->as($w, 'worker')->getJson("/api/v1/tasks/$task")->assertOk()->assertJsonPath('missing_courses.0.id', $course);

        // The worker sees the course without answers, must finish lessons before the quiz, and can fail.
        $view = $this->as($w, 'worker')->getJson("/api/v1/academy/courses/$course")->assertOk();
        $this->assertArrayNotHasKey('correct', $view->json('questions.0'));
        $this->assertTrue($view->json('questions.1.multiple'));
        [$q1, $q2] = array_column($view->json('questions'), 'id');
        $this->as($w, 'worker')->postJson("/api/v1/academy/courses/$course/attempts", ['answers' => [$q1 => 1, $q2 => [0, 2]]])->assertStatus(422)->assertJsonPath('code', 'academy.lessons_incomplete');
        foreach (array_column($view->json('lessons'), 'id') as $l) {
            $this->as($w, 'worker')->postJson("/api/v1/academy/courses/$course/lessons/$l/complete")->assertOk();
        }
        $this->as($w, 'worker')->postJson("/api/v1/academy/courses/$course/attempts", ['answers' => [$q1 => 1, $q2 => [0]]])->assertCreated()
            ->assertJsonPath('score', 50)->assertJsonPath('passed', false)->assertJsonPath('certificate', null)->assertJsonPath('review.1.correct', false);

        // AT-45: passing issues a certificate with a code anyone can verify, marked as internal training.
        $pass = $this->as($w, 'worker')->postJson("/api/v1/academy/courses/$course/attempts", ['answers' => [$q1 => 1, $q2 => [2, 0]]])->assertCreated()
            ->assertJsonPath('score', 100)->assertJsonPath('passed', true)->assertJsonPath('certificate.accreditation', 'internal');
        $code = $pass->json('certificate.code');
        $this->getJson("/api/v1/public/certificates/$code")->assertOk()->assertJsonPath('valid', true)->assertJsonPath('holder', 'علي ا.');
        $this->getJson('/api/v1/public/certificates/RG-NOPE-NOPE-NOPE')->assertNotFound()->assertJsonPath('valid', false);
        $this->book($w, $task)->assertCreated();

        // Attempts are limited per day (3 by default).
        $this->as($w, 'worker')->postJson("/api/v1/academy/courses/$course/attempts", ['answers' => [$q1 => 0]])->assertCreated();
        $this->as($w, 'worker')->postJson("/api/v1/academy/courses/$course/attempts", ['answers' => [$q1 => 0]])->assertStatus(429)->assertJsonPath('code', 'academy.attempts_exhausted');
    }

    /** REQ-ACD-003 orientation, REQ-ACD-004 levels. */
    public function test_orientation_is_required_only_once_published_and_levels_go_up(): void
    {
        [, $staff] = $this->platformStaff('quality_manager');
        $c = $this->as($staff)->postJson('/api/v1/admin/academy/courses', $this->course(['kind' => 'orientation', 'title' => ['ar' => 'التعريف بالتطبيق والسلامة']]))->assertCreated()->json('id');
        $work = $this->bookedWork();   // booking works while the orientation is still a draft
        $this->as($staff)->postJson("/api/v1/admin/academy/courses/$c/status", ['status' => 'published'])->assertOk();
        [$org, $token] = [$work['org'], $work['token']];
        $task = $this->publishedTask($org, $token, ['starts_at' => now()->addDays(4)->setTime(9, 0)->toIso8601String(), 'ends_at' => now()->addDays(4)->setTime(12, 0)->toIso8601String()]);
        [$newbie] = $this->verifiedWorker();
        $this->book($newbie, $task)->assertStatus(422)->assertJsonPath('reason', 'training_required');

        // Levels: Bronze needs 5 approved tasks and the orientation; with thresholds lowered (a setting), the worker moves up.
        DB::table('settings')->where('key', 'academy.levels')->update(['value' => json_encode(['bronze' => ['tasks' => 1, 'orientation' => true], 'silver' => ['tasks' => 50, 'reliability' => 85]])]);
        app(Settings::class)->flush();
        $done = $this->approvedWork([], null, $work);
        $wid = (int) DB::table('assignments')->where('ulid', $done['assignment'])->value('worker_profile_id');
        $this->assertSame('trainee', DB::table('worker_profiles')->where('id', $wid)->value('level'));   // orientation missing
        $view = $this->as($done['worker'], 'worker')->getJson("/api/v1/academy/courses/$c")->assertOk();
        foreach (array_column($view->json('lessons'), 'id') as $l) {
            $this->as($done['worker'], 'worker')->postJson("/api/v1/academy/courses/$c/lessons/$l/complete")->assertOk();
        }
        [$q1, $q2] = array_column($view->json('questions'), 'id');
        $this->as($done['worker'], 'worker')->postJson("/api/v1/academy/courses/$c/attempts", ['answers' => [$q1 => 1, $q2 => [0, 2]]])->assertCreated();
        $this->assertSame('bronze', DB::table('worker_profiles')->where('id', $wid)->value('level'));
        $this->assertDatabaseHas('worker_level_history', ['worker_profile_id' => $wid, 'from_level' => 'trainee', 'to_level' => 'bronze']);
    }

    public function test_passport_shows_facts_and_hides_company_names_without_consent(): void
    {
        $c = $this->approvedWork();
        $me = $this->as($c['worker'], 'worker')->getJson('/api/v1/me/passport')->assertOk()
            ->assertJsonPath('completed_tasks', 1)->assertJsonPath('reliability.score', 87.5)->assertJsonPath('recent_work.0.company', null)
            ->assertJsonPath('achievements', ['first_task']);
        $this->assertNotNull($me->json('next_level'));
        // The company allows its name; an organization that knows the worker can see the passport, others cannot.
        $this->orgApi($c, 'PUT', '/passport-visibility', ['show_in_worker_passport' => true])->assertOk();
        $worker = DB::table('worker_profiles')->where('id', DB::table('assignments')->where('ulid', $c['assignment'])->value('worker_profile_id'))->value('ulid');
        $this->orgApi($c, 'GET', "/workers/$worker/passport")->assertOk()->assertJsonPath('recent_work.0.company', DB::table('organizations')->where('ulid', $c['org'])->value('legal_name'))->assertJsonPath('next_level', null);
        [$org2, $token2] = $this->verifiedOrg();
        $this->api($token2, $org2, 'GET', "/workers/$worker/passport")->assertNotFound();
        // Gamification is optional (REQ-PSP-002).
        $this->as($c['worker'], 'worker')->patchJson('/api/v1/me/passport', ['gamification_enabled' => false])->assertOk()->assertJsonPath('achievements', []);
        // Portfolio items wait for review before others see them.
        $this->as($c['worker'], 'worker')->post('/api/v1/me/portfolio', ['title' => 'واجهة عرض', 'photo' => $this->photo(3)], ['Accept' => 'application/json'])->assertCreated();
        $this->orgApi($c, 'GET', "/workers/$worker/passport")->assertOk()->assertJsonCount(0, 'portfolio');
    }
}
