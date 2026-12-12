<?php

namespace App\Modules\Messaging\Services;

use App\Models\User;
use App\Modules\Academy\Services\Passport;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Settings\Services\Settings;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Messaging (REQ-MSG-001..003, MDP §26).
 * - task: the organization and one booked worker of that task; campaign: the organization and every worker booked in it;
 *   direct: an organization and a worker it already knows (applied, booked or favorite); support: a person and platform support.
 * - Phone numbers are masked wherever the two sides have no confirmed booking together, and always in campaign groups,
 *   where other workers are not parties to each booking (REQ-MSG-002).
 * - Bodies are encrypted at rest; files are private and served by short signed links. Live delivery goes to
 *   `private-conversation.{id}` channels that only participants can join (RealtimeAuth); the app falls back to polling.
 */
class Messaging
{
    public const MIME = [
        'image' => ['image/jpeg', 'image/png', 'image/webp'],
        'document' => ['application/pdf'],
        'voice' => ['audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/mpeg', 'audio/ogg', 'audio/webm', 'video/mp4'],
    ];

    private const PHONE = '/(?:\+|00)?(?:964[\s\-]?)?0?7\d(?:[\s\-]?\d){8}|\d(?:[\s\-]?\d){9,}/u';

    public function __construct(private Authorizer $authz, private Notifier $notifier, private Settings $settings, private Passport $passport, private Realtime $realtime) {}

    /** @return string|null the user's side in this conversation: worker | organization | user | staff */
    public function side(object $c, User $u, ?OrganizationMembership $m, bool $staff = false): ?string
    {
        if ($c->type === 'support') {
            if ((int) $c->user_id === $u->id && ! $staff) {
                return 'user';
            }

            return $staff && $this->authz->platformCan($u, 'admin.support.manage') ? 'staff' : null;
        }
        if ($m) {
            if ((int) $c->organization_id !== (int) $m->organization_id) {
                return null;
            }
            $branch = $c->task_id ? DB::table('tasks')->where('id', $c->task_id)->value('branch_id') : null;

            return $this->authz->membershipCan($m, 'messages.task', $branch) ? 'organization' : null;
        }
        $wid = $u->workerProfile?->id;
        if (! $wid) {
            return null;
        }
        if ($c->type === 'campaign') {
            return $this->bookedInCampaign((int) $c->campaign_id, $wid) ? 'worker' : null;
        }

        return (int) $c->worker_profile_id === $wid ? 'worker' : null;
    }

    public function startTask(int $taskId, int $workerId, User $by): object
    {
        $ok = DB::table('assignments')->where(['task_id' => $taskId, 'worker_profile_id' => $workerId])->whereIn('status', ['active', 'completed'])->exists();
        if (! $ok) {
            throw DomainError::make('messages.not_booked', 403);
        }
        $orgId = (int) DB::table('tasks')->where('id', $taskId)->value('organization_id');

        return $this->firstOrCreate(['type' => 'task', 'task_id' => $taskId, 'worker_profile_id' => $workerId, 'organization_id' => $orgId], $by->id);
    }

    public function startCampaign(int $campaignId, int $orgId, User $by): object
    {
        return $this->firstOrCreate(['type' => 'campaign', 'campaign_id' => $campaignId, 'organization_id' => $orgId], $by->id);
    }

    public function startDirect(int $orgId, int $workerId, User $by): object
    {
        if (! $this->passport->orgMayView($orgId, $workerId)) {
            throw DomainError::make('messages.no_relationship', 403);
        }

        return $this->firstOrCreate(['type' => 'direct', 'organization_id' => $orgId, 'worker_profile_id' => $workerId], $by->id);
    }

    public function startSupport(User $u, string $subject): object
    {
        $id = DB::table('conversations')->insertGetId(['ulid' => (string) Str::ulid(), 'type' => 'support', 'user_id' => $u->id, 'subject' => $subject,
            'created_by_user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('conversations')->find($id);
    }

    private function firstOrCreate(array $keys, int $by): object
    {
        DB::table('conversations')->insertOrIgnore($keys + ['ulid' => (string) Str::ulid(), 'created_by_user_id' => $by, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('conversations')->where($keys)->first();
    }

    public function send(object $c, User $u, string $side, ?string $body, ?UploadedFile $file, ?string $clientUuid): array
    {
        if ($c->status === 'closed') {
            throw DomainError::make('messages.closed', 409);
        }
        if ($this->blockedBy($c) !== []) {
            throw DomainError::make('messages.blocked', 403);
        }
        if ($clientUuid && ($dup = DB::table('messages')->where(['conversation_id' => $c->id, 'sender_user_id' => $u->id, 'client_uuid' => $clientUuid])->first())) {
            return $this->present($dup, $u->id, $c);   // offline retry
        }
        $kind = 'text';
        $path = $mime = $size = null;
        if ($file) {
            $mime = $file->getMimeType();
            $kind = collect(self::MIME)->search(fn ($list) => in_array($mime, $list, true));
            if (! $kind) {
                throw DomainError::make('messages.unsupported_file', 422);
            }
            $size = (int) $file->getSize();
            if ($size > (int) $this->settings->get('messages.attachment_max_kb') * 1024) {
                throw DomainError::make('messages.file_too_large', 422);
            }
            $path = $file->storeAs('messages/'.$c->ulid, Str::ulid().'.'.($file->extension() ?: 'bin'), 'local');
        } elseif ($body === null || trim($body) === '') {
            throw DomainError::make('messages.empty', 422);
        }
        $masked = false;
        if ($body !== null && $this->mustMask($c)) {
            $clean = preg_replace(self::PHONE, '[•••]', $body);
            $masked = $clean !== $body;
            $body = $clean;
        }
        $ulid = (string) Str::ulid();
        DB::table('messages')->insert([
            'ulid' => $ulid, 'conversation_id' => $c->id, 'sender_user_id' => $u->id, 'sender_side' => $side, 'kind' => $kind,
            'body_enc' => $body !== null && $body !== '' ? Crypt::encryptString($body) : null, 'masked' => $masked,
            'attachment_path' => $path, 'attachment_mime' => $mime, 'attachment_size' => $size, 'client_uuid' => $clientUuid, 'created_at' => now(),
        ]);
        $msg = DB::table('messages')->where('ulid', $ulid)->first();
        DB::table('conversations')->where('id', $c->id)->update(['last_message_at' => now(), 'updated_at' => now()]);
        $this->markRead($c, $u, $side, (int) $msg->id);
        $this->realtime->publish('private-conversation.'.$c->ulid, 'message.created', ['message_id' => $ulid]);
        foreach ($this->recipients($c, $u->id, $side) as $uid) {
            $this->notifier->notify($uid, 'messages', 'message.received', ['conversation_id' => $c->ulid, 'type' => $c->type], 'msg:'.$ulid);
        }

        return $this->present($msg, $u->id, $c);
    }

    /** Blocking is between one organization and one worker; campaign groups and support cannot be blocked, only reported. */
    public function blockable(object $c): bool
    {
        return in_array($c->type, ['task', 'direct'], true);
    }

    /** @return list<string> sides that blocked the other one; it covers every conversation of the same organization and worker */
    public function blockedBy(object $c): array
    {
        return $this->blockable($c) ? DB::table('conversation_blocks')
            ->where(['organization_id' => $c->organization_id, 'worker_profile_id' => $c->worker_profile_id])->pluck('blocker_side')->all() : [];
    }

    public function setBlocked(object $c, User $u, string $side, bool $blocked): void
    {
        if (! $this->blockable($c)) {
            throw DomainError::make('messages.not_blockable', 422);
        }
        $keys = ['organization_id' => $c->organization_id, 'worker_profile_id' => $c->worker_profile_id, 'blocker_side' => $side];
        $blocked
            ? DB::table('conversation_blocks')->insertOrIgnore($keys + ['blocked_by_user_id' => $u->id, 'created_at' => now()])
            : DB::table('conversation_blocks')->where($keys)->delete();
    }

    /** A report opens a support conversation, so staff handle it in the same desk and the reporter sees the answer. */
    public function report(object $c, User $u, string $side, string $reason, ?string $details, ?string $messageUlid): object
    {
        if ($c->type === 'support') {
            throw DomainError::make('messages.not_reportable', 422);
        }
        if ($messageUlid && ! DB::table('messages')->where(['conversation_id' => $c->id, 'ulid' => $messageUlid])->exists()) {
            throw DomainError::make('resource.not_found', 404);
        }
        $s = $this->startSupport($u, mb_substr('بلاغ عن محادثة: '.$this->title($c, $side), 0, 200));
        $this->send($s, $u, 'user', implode("\n", array_filter(['السبب: '.$reason, $details, 'المحادثة: '.$c->ulid, $messageUlid ? 'الرسالة: '.$messageUlid : null])), null, null);

        return $s;
    }

    public function markRead(object $c, User $u, string $side, int $upTo): void
    {
        DB::statement('INSERT INTO conversation_reads (conversation_id, user_id, side, last_read_message_id, updated_at) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(last_read_message_id, VALUES(last_read_message_id)), updated_at = VALUES(updated_at)',
            [$c->id, $u->id, $side, $upTo, now()]);
    }

    public function messages(object $c, User $u, ?string $afterUlid, ?string $beforeUlid, int $limit = 50): array
    {
        $q = DB::table('messages')->where('conversation_id', $c->id);
        if ($afterUlid) {
            $q->where('id', '>', (int) DB::table('messages')->where(['conversation_id' => $c->id, 'ulid' => $afterUlid])->value('id'))->orderBy('id');
        } else {
            if ($beforeUlid) {
                $q->where('id', '<', (int) DB::table('messages')->where(['conversation_id' => $c->id, 'ulid' => $beforeUlid])->value('id'));
            }
            $q->orderByDesc('id');
        }
        $rows = $q->limit($limit)->get();
        $rows = $afterUlid ? $rows : $rows->reverse()->values();

        return $rows->map(fn ($m) => $this->present($m, $u->id, $c))->all();
    }

    public function present(object $m, int $viewerId, object $c): array
    {
        $readUpTo = $this->otherSideRead($c, $m->sender_side);

        return [
            'id' => $m->ulid, 'kind' => $m->kind, 'mine' => (int) $m->sender_user_id === $viewerId, 'side' => $m->sender_side,
            'sender' => $m->sender_user_id ? DB::table('users')->where('id', $m->sender_user_id)->selectRaw('COALESCE(full_name_ar, full_name_en) as n')->value('n') : null,
            'body' => $m->body_enc ? Crypt::decryptString($m->body_enc) : null, 'masked' => (bool) $m->masked,
            'attachment' => $m->attachment_path ? ['mime' => $m->attachment_mime, 'size' => (int) $m->attachment_size,
                'url' => URL::temporarySignedRoute('messages.file', now()->addMinutes(10), ['message' => $m->ulid])] : null,
            'read' => $readUpTo >= (int) $m->id, 'created_at' => Carbon::parse($m->created_at)->toIso8601String(),
        ];
    }

    /** Highest message id the other side has read (read receipts are per side: any member of the organization counts). */
    private function otherSideRead(object $c, string $senderSide): int
    {
        return (int) DB::table('conversation_reads')->where('conversation_id', $c->id)->where('side', '!=', $senderSide)->max('last_read_message_id');
    }

    public function summary(object $c, User $u, string $side): array
    {
        $last = DB::table('messages')->where('conversation_id', $c->id)->orderByDesc('id')->first();
        $read = (int) DB::table('conversation_reads')->where(['conversation_id' => $c->id, 'user_id' => $u->id])->value('last_read_message_id');

        return [
            'id' => $c->ulid, 'type' => $c->type, 'status' => $c->status, 'subject' => $c->subject, 'title' => $this->title($c, $side),
            'task' => $c->task_id ? DB::table('tasks')->where('id', $c->task_id)->value('ulid') : null,
            'unread' => DB::table('messages')->where('conversation_id', $c->id)->where('id', '>', $read)->where(fn ($q) => $q->whereNull('sender_user_id')->orWhere('sender_user_id', '!=', $u->id))->count(),
            'last_message' => $last ? ['kind' => $last->kind, 'preview' => $last->body_enc ? mb_substr(Crypt::decryptString($last->body_enc), 0, 80) : null,
                'at' => Carbon::parse($last->created_at)->toIso8601String(), 'mine' => (int) $last->sender_user_id === $u->id] : null,
            'phones_hidden' => $this->mustMask($c),
            'can_block' => $this->blockable($c), 'blocked' => $this->blockedBy($c) !== [], 'blocked_by_me' => in_array($side, $this->blockedBy($c), true),
            'channel' => 'private-conversation.'.$c->ulid,
        ];
    }

    private function title(object $c, string $side): string
    {
        return match ($c->type) {
            'task' => (string) DB::table('tasks')->where('id', $c->task_id)->value('title').($side !== 'worker' ? ' · '.$this->workerName((int) $c->worker_profile_id) : ''),
            'campaign' => (string) DB::table('campaigns')->where('id', $c->campaign_id)->value('name'),
            'direct' => $side === 'worker' ? (string) DB::table('organizations')->where('id', $c->organization_id)->value('legal_name') : $this->workerName((int) $c->worker_profile_id),
            default => (string) $c->subject,
        };
    }

    private function workerName(int $id): string
    {
        return (string) DB::table('worker_profiles')->where('id', $id)->selectRaw("CONCAT(first_name, ' ', family_name) as n")->value('n');
    }

    public function mustMask(object $c): bool
    {
        return match ($c->type) {
            'campaign' => true,
            'task', 'direct' => ! DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')
                ->where(['t.organization_id' => $c->organization_id, 'a.worker_profile_id' => $c->worker_profile_id])->whereIn('a.status', ['active', 'completed'])->exists(),
            default => false,
        };
    }

    public function bookedInCampaign(int $campaignId, int $workerId): bool
    {
        return DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->where(['t.campaign_id' => $campaignId, 'a.worker_profile_id' => $workerId])
            ->whereIn('a.status', ['active', 'completed'])->exists();
    }

    /** @return list<int> */
    private function recipients(object $c, int $senderId, string $side): array
    {
        $users = [];
        if ($side !== 'worker' && $c->worker_profile_id) {
            $users[] = (int) DB::table('worker_profiles')->where('id', $c->worker_profile_id)->value('user_id');
        }
        if ($c->type === 'campaign' && $side !== 'worker') {
            $users = array_merge($users, DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->join('worker_profiles as w', 'w.id', '=', 'a.worker_profile_id')
                ->where('t.campaign_id', $c->campaign_id)->whereIn('a.status', ['active', 'completed'])->distinct()->limit(200)->pluck('w.user_id')->map(fn ($v) => (int) $v)->all());
        }
        if ($side !== 'organization' && $c->organization_id) {
            $branch = $c->task_id ? DB::table('tasks')->where('id', $c->task_id)->value('branch_id') : null;
            foreach (OrganizationMembership::where(['organization_id' => $c->organization_id, 'status' => 'active'])->limit(50)->get() as $m) {
                if ($this->authz->membershipCan($m, 'messages.task', $branch)) {
                    $users[] = (int) $m->user_id;
                }
            }
        }
        if ($c->type === 'support' && $side === 'staff') {
            $users[] = (int) $c->user_id;
        }

        return array_values(array_diff(array_unique($users), [$senderId]));
    }
}
