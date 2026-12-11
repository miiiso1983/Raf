<?php

namespace App\Modules\Growth\Services;

use App\Models\User;
use App\Modules\Shared\Support\DomainError;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Simple platform CRM (REQ-CRM-001, MDP §36): leads, contacts, pipeline stages, follow-ups, notes, commercial offers and
 * conversion tracking (a won lead links to the organization that registered). Contact phone and email are encrypted.
 * Every stage change and offer is an activity row, so the history of a deal is never rewritten.
 */
class Crm
{
    public const STAGES = ['new', 'contacted', 'qualified', 'proposal', 'negotiation', 'won', 'lost'];

    public function create(array $d, User $by): object
    {
        $id = DB::table('crm_leads')->insertGetId([
            'ulid' => (string) Str::ulid(), 'company_name' => $d['company_name'], 'sector' => $d['sector'] ?? null,
            'governorate_id' => isset($d['governorate']) ? DB::table('governorates')->where('code', $d['governorate'])->value('id') : null,
            'source' => $d['source'] ?? null, 'owner_user_id' => $by->id, 'expected_monthly_tasks' => $d['expected_monthly_tasks'] ?? null,
            'next_follow_up_on' => $d['next_follow_up_on'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->activity($id, 'stage', null, ['to' => 'new'], $by->id);
        foreach ($d['contacts'] ?? [] as $c) {
            $this->addContact($id, $c);
        }

        return DB::table('crm_leads')->find($id);
    }

    public function update(object $lead, array $d, User $by): object
    {
        if ((int) $d['lock_version'] !== (int) $lead->lock_version) {
            throw DomainError::make('resource.version_conflict', 409);
        }
        $changes = array_intersect_key($d, array_flip(['company_name', 'sector', 'source', 'expected_monthly_tasks', 'next_follow_up_on', 'lost_reason']));
        if (array_key_exists('owner', $d)) {
            $changes['owner_user_id'] = $d['owner'] ? DB::table('users')->where('ulid', $d['owner'])->value('id') : null;
        }
        if (isset($d['stage']) && $d['stage'] !== $lead->stage) {
            if ($d['stage'] === 'lost' && empty($d['lost_reason'])) {
                throw DomainError::make('crm.lost_reason_required', 422);
            }
            $changes['stage'] = $d['stage'];
            if ($d['stage'] === 'won') {
                $changes['won_at'] = now();
            }
            $this->activity($lead->id, 'stage', $d['lost_reason'] ?? null, ['from' => $lead->stage, 'to' => $d['stage']], $by->id);
        }
        if (array_key_exists('converted_organization', $d)) {
            $changes['converted_organization_id'] = $d['converted_organization'] ? (DB::table('organizations')->where('ulid', $d['converted_organization'])->value('id')
                ?? throw DomainError::make('resource.not_found', 404)) : null;
        }
        $n = DB::table('crm_leads')->where(['id' => $lead->id, 'lock_version' => $lead->lock_version])->update($changes + ['lock_version' => $lead->lock_version + 1, 'updated_at' => now()]);
        if ($n !== 1) {
            throw DomainError::make('resource.version_conflict', 409);
        }

        return DB::table('crm_leads')->find($lead->id);
    }

    public function addContact(int $leadId, array $c): void
    {
        DB::table('crm_contacts')->insert([
            'ulid' => (string) Str::ulid(), 'crm_lead_id' => $leadId, 'name' => $c['name'], 'role' => $c['role'] ?? null,
            'phone_enc' => ! empty($c['phone']) ? Crypt::encryptString($c['phone']) : null, 'email_enc' => ! empty($c['email']) ? Crypt::encryptString($c['email']) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function activity(int $leadId, string $kind, ?string $body, ?array $data, int $by): void
    {
        DB::table('crm_activities')->insert(['crm_lead_id' => $leadId, 'kind' => $kind, 'body' => $body, 'data' => $data ? json_encode($data) : null, 'actor_user_id' => $by, 'created_at' => now()]);
    }

    public function offer(object $lead, array $d, User $by): object
    {
        $id = DB::table('crm_offers')->insertGetId([
            'ulid' => (string) Str::ulid(), 'crm_lead_id' => $lead->id, 'title' => $d['title'], 'commission_pct' => $d['commission_pct'] ?? null,
            'free_tasks' => $d['free_tasks'] ?? null, 'terms' => $d['terms'] ?? null, 'valid_until' => $d['valid_until'] ?? null,
            'status' => 'draft', 'created_by_user_id' => $by->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->activity($lead->id, 'offer', $d['title'], ['offer' => DB::table('crm_offers')->where('id', $id)->value('ulid'), 'status' => 'draft'], $by->id);

        return DB::table('crm_offers')->find($id);
    }

    public function setOfferStatus(object $offer, string $status, User $by): object
    {
        $allowed = ['draft' => ['sent'], 'sent' => ['accepted', 'rejected', 'expired']];
        if (! in_array($status, $allowed[$offer->status] ?? [], true)) {
            throw DomainError::make('crm.invalid_offer_state', 409);
        }
        DB::table('crm_offers')->where('id', $offer->id)->update(['status' => $status, 'updated_at' => now()]);
        $this->activity($offer->crm_lead_id, 'offer', $offer->title, ['offer' => $offer->ulid, 'status' => $status], $by->id);

        return DB::table('crm_offers')->find($offer->id);
    }

    /** Pipeline counts and conversion: won ÷ (won + lost); plus how many won leads actually registered. */
    public function pipeline(): array
    {
        $by = DB::table('crm_leads')->groupBy('stage')->selectRaw('stage, COUNT(*) as n')->pluck('n', 'stage');
        $won = (int) ($by['won'] ?? 0);
        $lost = (int) ($by['lost'] ?? 0);

        return [
            'stages' => collect(self::STAGES)->mapWithKeys(fn ($s) => [$s => (int) ($by[$s] ?? 0)])->all(),
            'conversion_rate' => $won + $lost > 0 ? round(100 * $won / ($won + $lost), 1) : null,
            'converted_registered' => DB::table('crm_leads')->where('stage', 'won')->whereNotNull('converted_organization_id')->count(),
            'follow_ups_due' => DB::table('crm_leads')->whereNotIn('stage', ['won', 'lost'])->whereNotNull('next_follow_up_on')->where('next_follow_up_on', '<=', today())->count(),
        ];
    }

    public function present(object $l, bool $full = false): array
    {
        $out = [
            'id' => $l->ulid, 'company_name' => $l->company_name, 'sector' => $l->sector, 'source' => $l->source, 'stage' => $l->stage,
            'governorate' => $l->governorate_id ? DB::table('governorates')->where('id', $l->governorate_id)->value('code') : null,
            'owner' => $l->owner_user_id ? DB::table('users')->where('id', $l->owner_user_id)->selectRaw('COALESCE(full_name_ar, full_name_en) as n')->value('n') : null,
            'expected_monthly_tasks' => $l->expected_monthly_tasks !== null ? (int) $l->expected_monthly_tasks : null,
            'next_follow_up_on' => $l->next_follow_up_on, 'follow_up_due' => $l->next_follow_up_on && ! in_array($l->stage, ['won', 'lost'], true) && $l->next_follow_up_on <= today()->toDateString(),
            'converted_organization' => $l->converted_organization_id ? DB::table('organizations')->where('id', $l->converted_organization_id)->first(['ulid', 'legal_name']) : null,
            'lost_reason' => $l->lost_reason, 'lock_version' => (int) $l->lock_version,
            'updated_at' => Carbon::parse($l->updated_at)->toIso8601String(),
        ];
        if ($full) {
            $out['contacts'] = DB::table('crm_contacts')->where('crm_lead_id', $l->id)->get()->map(fn ($c) => [
                'id' => $c->ulid, 'name' => $c->name, 'role' => $c->role,
                'phone' => $c->phone_enc ? Crypt::decryptString($c->phone_enc) : null, 'email' => $c->email_enc ? Crypt::decryptString($c->email_enc) : null,
            ])->all();
            $out['activities'] = DB::table('crm_activities as a')->join('users as u', 'u.id', '=', 'a.actor_user_id')->where('a.crm_lead_id', $l->id)->orderByDesc('a.id')->limit(100)
                ->get(['a.kind', 'a.body', 'a.data', 'a.created_at', DB::raw('COALESCE(u.full_name_ar, u.full_name_en) as by_name')])
                ->map(fn ($a) => ['kind' => $a->kind, 'body' => $a->body, 'data' => $a->data ? json_decode($a->data, true) : null, 'by' => $a->by_name,
                    'at' => Carbon::parse($a->created_at)->toIso8601String()])->all();
            $out['offers'] = DB::table('crm_offers')->where('crm_lead_id', $l->id)->orderByDesc('id')->get()->map(fn ($o) => [
                'id' => $o->ulid, 'title' => $o->title, 'commission_pct' => $o->commission_pct !== null ? (float) $o->commission_pct : null,
                'free_tasks' => $o->free_tasks, 'terms' => $o->terms, 'valid_until' => $o->valid_until, 'status' => $o->status,
            ])->all();
        }

        return $out;
    }
}
