<?php

namespace App\Modules\Academy\Services;

use App\Modules\Trust\Services\Levels;
use App\Modules\Trust\Services\Ratings;
use App\Modules\Trust\Services\Reliability;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * RafGo Passport (REQ-PSP-001/002, MDP §29): the worker's professional record built only from facts in RafGo.
 * Past work names a company only when that company allowed it (`show_in_worker_passport`); otherwise the work is described
 * by service type and governorate. Achievements are optional (the worker can hide them) and never create obligations.
 */
class Passport
{
    public function __construct(private Academy $academy, private Ratings $ratings, private Reliability $reliability, private Levels $levels) {}

    public function build(int $workerId, string $viewer = 'self'): array
    {
        $w = DB::table('worker_profiles as w')->join('governorates as g', 'g.id', '=', 'w.governorate_id')->where('w.id', $workerId)
            ->first(['w.*', 'g.name as gov_name']);
        $approved = DB::table('assignments as a')->join('task_slots as s', 's.id', '=', 'a.task_slot_id')
            ->where('a.worker_profile_id', $workerId)->where('s.review_status', 'approved')->whereColumn('s.current_assignment_id', 'a.id');
        $minutes = (int) (clone $approved)->selectRaw('COALESCE(SUM(TIMESTAMPDIFF(MINUTE, COALESCE(a.work_started_at, a.starts_at), COALESCE(a.work_ended_at, a.ends_at))), 0) as m')->value('m');
        $recent = (clone $approved)->join('tasks as t', 't.id', '=', 'a.task_id')->join('organizations as o', 'o.id', '=', 't.organization_id')
            ->join('service_types as st', 'st.id', '=', 't.service_type_id')->leftJoin('retail_locations as rl', 'rl.id', '=', 't.retail_location_id')
            ->leftJoin('governorates as rg', 'rg.id', '=', 'rl.governorate_id')
            ->orderByDesc('s.approved_at')->limit(10)
            ->get(['o.legal_name', 'o.show_in_worker_passport', 'st.name as service', 'rg.name as gov', 's.approved_at'])
            ->map(fn ($r) => [
                'company' => $r->show_in_worker_passport ? $r->legal_name : null,
                'service' => json_decode($r->service, true), 'governorate' => $r->gov ? json_decode($r->gov, true) : null,
                'month' => substr((string) $r->approved_at, 0, 7),
            ])->all();
        $facts = $this->levels->facts($workerId);
        $certs = DB::table('certificates')->where('worker_profile_id', $workerId)->whereNull('revoked_at')->orderByDesc('issued_at')->get()
            ->map(fn ($c) => $this->academy->presentCertificate($c))->all();
        $skills = DB::table('worker_skills as ws')->join('skills as s', 's.id', '=', 'ws.skill_id')->where('ws.worker_profile_id', $workerId)
            ->get(['s.key', 's.name', 'ws.level', 'ws.verified_at'])
            ->map(fn ($s) => ['key' => $s->key, 'name' => json_decode($s->name, true), 'level' => $s->level, 'verified' => $s->verified_at !== null])->all();
        $portfolio = DB::table('portfolio_items')->where('worker_profile_id', $workerId)
            ->when($viewer !== 'self', fn ($q) => $q->where('status', 'approved'))->orderByDesc('id')->limit(30)->get()
            ->map(fn ($p) => ['id' => $p->ulid, 'title' => $p->title, 'description' => $p->description, 'status' => $p->status,
                'reject_reason' => $viewer === 'self' ? $p->reject_reason : null,
                'photo_url' => URL::temporarySignedRoute('portfolio.photo', now()->addMinutes(10), ['item' => $p->ulid])])->all();
        $showAchievements = $viewer === 'self' || (bool) $w->gamification_enabled;

        return [
            'worker' => ['id' => $w->ulid, 'name' => $w->first_name.' '.$w->family_name, 'governorate' => json_decode($w->gov_name, true),
                'experience_years' => (int) $w->experience_years, 'verified' => $w->verification_status === 'verified', 'member_since' => substr((string) $w->created_at, 0, 7)],
            'level' => $w->level, 'next_level' => $viewer === 'self' ? $this->levels->next($w->level, $facts) : null,
            'completed_tasks' => (int) $w->completed_slots, 'hours_worked' => round($minutes / 60, 1),
            'rating' => ['average' => $w->rating_avg !== null ? (float) $w->rating_avg : null, 'count' => (int) $w->rating_count,
                'criteria' => $this->ratings->breakdown('requester', 'worker_profile_id', $workerId)],
            'reliability' => ['score' => $w->reliability_score !== null ? (float) $w->reliability_score : null,
                'counted' => $viewer === 'self' ? $this->reliability->explain($workerId) : null],
            'skills' => $skills, 'certificates' => $certs, 'recent_work' => $recent, 'portfolio' => $portfolio,
            'gamification_enabled' => (bool) $w->gamification_enabled,
            'achievements' => $showAchievements && $w->gamification_enabled ? $this->achievements($w, $minutes, count($certs)) : [],
        ];
    }

    /** Badges from facts only. Nothing here expires or asks the worker to keep a streak (REQ-PSP-002). */
    public function achievements(object $w, int $minutes, int $certs): array
    {
        $done = (int) $w->completed_slots;
        $list = [
            'first_task' => $done >= 1, 'tasks_10' => $done >= 10, 'tasks_50' => $done >= 50, 'tasks_100' => $done >= 100,
            'hours_100' => $minutes >= 6000, 'first_certificate' => $certs >= 1, 'certificates_3' => $certs >= 3,
            'top_rated' => $w->rating_count >= 10 && (float) $w->rating_avg >= 4.8,
            'reliable' => $w->reliability_score !== null && (float) $w->reliability_score >= 95 && $done >= 20,
        ];

        return collect($list)->filter()->keys()->values()->all();
    }

    /** An organization may view the passport of a worker who applied to, was offered, or worked on its tasks, or a favorite. */
    public function orgMayView(int $orgId, int $workerId): bool
    {
        return DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->where(['t.organization_id' => $orgId, 'a.worker_profile_id' => $workerId])->exists()
            || DB::table('applications as ap')->join('tasks as t', 't.id', '=', 'ap.task_id')->where(['t.organization_id' => $orgId, 'ap.worker_profile_id' => $workerId])->exists()
            || DB::table('favorite_workers')->where(['organization_id' => $orgId, 'worker_profile_id' => $workerId])->exists();
    }
}
