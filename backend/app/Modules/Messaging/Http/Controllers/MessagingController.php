<?php

namespace App\Modules\Messaging\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Messaging\Services\Messaging;
use App\Modules\Messaging\Services\Realtime;
use App\Modules\Shared\Support\DomainError;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Conversations in the active context (worker or organization), support for everyone, and the support desk for staff. */
class MessagingController extends Controller
{
    public function __construct(private TenantContext $ctx, private Authorizer $authz, private Messaging $messaging, private Realtime $realtime) {}

    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        $m = $this->ctx->membership();
        $q = DB::table('conversations')->orderByDesc(DB::raw('COALESCE(last_message_at, created_at)'))->limit(100);
        if ($m) {
            $this->authz->authorizeMembership($m, 'messages.task');
            $q->where(fn ($q) => $q->where('organization_id', $m->organization_id)->orWhere(fn ($q) => $q->where('type', 'support')->where('user_id', $u->id)));
        } else {
            $wid = $u->workerProfile?->id ?? 0;
            $campaigns = DB::table('assignments as a')->join('tasks as t', 't.id', '=', 'a.task_id')->where('a.worker_profile_id', $wid)
                ->whereIn('a.status', ['active', 'completed'])->whereNotNull('t.campaign_id')->distinct()->pluck('t.campaign_id');
            $q->where(fn ($q) => $q->where('worker_profile_id', $wid)->orWhere(fn ($q) => $q->where('type', 'campaign')->whereIn('campaign_id', $campaigns))
                ->orWhere(fn ($q) => $q->where('type', 'support')->where('user_id', $u->id)));
        }
        $rows = $q->get()->map(function ($c) use ($u, $m) {
            $side = $this->messaging->side($c, $u, $c->type === 'support' ? null : $m);

            return $side ? $this->messaging->summary($c, $u, $side) : null;
        })->filter()->values();

        return response()->json(['data' => $rows, 'unread' => $rows->sum('unread')]);
    }

    public function store(Request $request): JsonResponse
    {
        $u = $request->user();
        $m = $this->ctx->membership();
        $d = $request->validate([
            'type' => ['required', Rule::in(['task', 'campaign', 'direct', 'support'])],
            'task_id' => ['required_if:type,task', 'nullable', 'string', 'size:26'], 'worker_id' => ['nullable', 'string', 'size:26'],
            'campaign_id' => ['required_if:type,campaign', 'nullable', 'string', 'size:26'], 'subject' => ['required_if:type,support', 'nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:4000'],
        ]);
        if ($d['type'] === 'support') {
            $c = $this->messaging->startSupport($u, $d['subject']);
            if (! empty($d['body'])) {
                $this->messaging->send($c, $u, 'user', $d['body'], null, null);
            }

            return response()->json($this->messaging->summary($c, $u, 'user'), 201);
        }
        if ($m) {
            $this->authz->authorizeMembership($m, 'messages.task');
            $orgId = (int) $m->organization_id;
            $worker = ! empty($d['worker_id']) ? (DB::table('worker_profiles')->where('ulid', $d['worker_id'])->value('id') ?? throw DomainError::make('resource.not_found', 404)) : null;
            $c = match ($d['type']) {
                'task' => $this->messaging->startTask($this->orgTask($orgId, $d['task_id']), (int) ($worker ?? throw DomainError::make('validation.failed', 422, [], ['errors' => ['worker_id' => ['required']]])), $u),
                'campaign' => $this->messaging->startCampaign((int) (DB::table('campaigns')->where(['ulid' => $d['campaign_id'], 'organization_id' => $orgId])->value('id') ?? throw DomainError::make('resource.not_found', 404)), $orgId, $u),
                'direct' => $this->messaging->startDirect($orgId, (int) ($worker ?? throw DomainError::make('validation.failed', 422, [], ['errors' => ['worker_id' => ['required']]])), $u),
            };
            $side = 'organization';
        } else {
            $wid = $u->workerProfile?->id ?? throw DomainError::make('worker.profile_required', 403);
            if ($d['type'] !== 'task') {
                throw DomainError::make('messages.worker_task_only', 403);   // workers reach organizations through their bookings
            }
            $taskId = DB::table('tasks')->where('ulid', $d['task_id'])->value('id') ?? throw DomainError::make('resource.not_found', 404);
            $c = $this->messaging->startTask((int) $taskId, $wid, $u);
            $side = 'worker';
        }
        if (! empty($d['body'])) {
            $this->messaging->send($c, $u, $side, $d['body'], null, null);
        }

        return response()->json($this->messaging->summary($c, $u, $side), 201);
    }

    public function messages(Request $request, string $conversation): JsonResponse
    {
        [$c, $side] = $this->open($request, $conversation);
        $list = $this->messaging->messages($c, $request->user(), $request->query('after'), $request->query('before'));

        return response()->json(['conversation' => $this->messaging->summary($c, $request->user(), $side), 'data' => $list]);
    }

    public function send(Request $request, string $conversation): JsonResponse
    {
        [$c, $side] = $this->open($request, $conversation);
        $d = $request->validate(['body' => ['required_without:file', 'nullable', 'string', 'max:4000'], 'file' => ['nullable', 'file', 'max:10240'],
            'client_uuid' => ['nullable', 'string', 'max:40']]);

        return response()->json($this->messaging->send($c, $request->user(), $side, $d['body'] ?? null, $request->file('file'), $d['client_uuid'] ?? null), 201);
    }

    public function read(Request $request, string $conversation): JsonResponse
    {
        [$c, $side] = $this->open($request, $conversation);
        $upTo = $request->validate(['message_id' => ['required', 'string', 'size:26']])['message_id'];
        $id = DB::table('messages')->where(['conversation_id' => $c->id, 'ulid' => $upTo])->value('id') ?? throw DomainError::make('resource.not_found', 404);
        $this->messaging->markRead($c, $request->user(), $side, (int) $id);

        return response()->json(['read' => true]);
    }

    public function report(Request $request, string $conversation): JsonResponse
    {
        [$c, $side] = $this->open($request, $conversation);
        $d = $request->validate(['reason' => ['required', Rule::in(['abuse', 'spam', 'fraud', 'inappropriate', 'other'])],
            'details' => ['nullable', 'string', 'max:2000'], 'message_id' => ['nullable', 'string', 'size:26']]);
        $s = $this->messaging->report($c, $request->user(), $side, $d['reason'], $d['details'] ?? null, $d['message_id'] ?? null);

        return response()->json(['reported' => true, 'support_conversation' => $s->ulid], 201);
    }

    public function block(Request $request, string $conversation): JsonResponse
    {
        [$c, $side] = $this->open($request, $conversation);
        $this->messaging->setBlocked($c, $request->user(), $side, $request->isMethod('put'));

        return response()->json($this->messaging->summary($c, $request->user(), $side));
    }

    /** Pusher-protocol private channel authorization (REQ-MSG-003): only a participant gets a signature. */
    public function realtimeAuth(Request $request): JsonResponse
    {
        $d = $request->validate(['socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/'], 'channel_name' => ['required', 'string', 'regex:/^private-conversation\.[0-9A-Z]{26}$/']]);
        $c = DB::table('conversations')->where('ulid', substr($d['channel_name'], strlen('private-conversation.')))->first();
        $staff = $request->user()->tokenCan('admin');
        if (! $c || ! $this->messaging->side($c, $request->user(), $c->type === 'support' ? null : $this->ctx->membership(), $staff && $c->type === 'support' && (int) $c->user_id !== $request->user()->id)) {
            throw DomainError::make('auth.forbidden', 403);
        }
        $auth = $this->realtime->sign($d['socket_id'], $d['channel_name']) ?? throw DomainError::make('realtime.unavailable', 503);

        return response()->json(['auth' => $auth]);
    }

    public function file(string $message)
    {
        $m = DB::table('messages')->where('ulid', $message)->whereNotNull('attachment_path')->first() ?? abort(404);

        return Storage::disk('local')->response($m->attachment_path, null, ['Content-Type' => $m->attachment_mime, 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---- Support desk (admin.support.manage) ----

    public function supportIndex(Request $request): JsonResponse
    {
        $this->authz->authorizePlatform($request->user(), 'admin.support.manage');
        $rows = DB::table('conversations')->where('type', 'support')->where('status', $request->input('status', 'open'))
            ->orderByDesc(DB::raw('COALESCE(last_message_at, created_at)'))->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->messaging->summary($c, $request->user(), 'staff') + [
            'from' => DB::table('users')->where('id', $c->user_id)->selectRaw('COALESCE(full_name_ar, full_name_en, phone_e164) as n')->value('n')])->all()]);
    }

    public function supportMessages(Request $request, string $conversation): JsonResponse
    {
        $c = $this->support($request, $conversation);

        return response()->json(['conversation' => $this->messaging->summary($c, $request->user(), 'staff'), 'data' => $this->messaging->messages($c, $request->user(), $request->query('after'), null)]);
    }

    public function supportSend(Request $request, string $conversation): JsonResponse
    {
        $c = $this->support($request, $conversation);
        $body = $request->validate(['body' => ['required', 'string', 'max:4000']])['body'];

        return response()->json($this->messaging->send($c, $request->user(), 'staff', $body, null, null), 201);
    }

    public function supportClose(Request $request, string $conversation): JsonResponse
    {
        $c = $this->support($request, $conversation);
        DB::table('conversations')->where('id', $c->id)->update(['status' => 'closed', 'updated_at' => now()]);

        return response()->json(['status' => 'closed']);
    }

    private function support(Request $request, string $ulid): object
    {
        $this->authz->authorizePlatform($request->user(), 'admin.support.manage');

        return DB::table('conversations')->where(['ulid' => $ulid, 'type' => 'support'])->first() ?? throw DomainError::make('resource.not_found', 404);
    }

    private function open(Request $request, string $ulid): array
    {
        $c = DB::table('conversations')->where('ulid', $ulid)->first();
        $side = $c ? $this->messaging->side($c, $request->user(), $c->type === 'support' ? null : $this->ctx->membership()) : null;
        if (! $side) {
            throw DomainError::make('resource.not_found', 404);
        }

        return [$c, $side];
    }

    private function orgTask(int $orgId, string $ulid): int
    {
        $t = DB::table('tasks')->where(['ulid' => $ulid, 'organization_id' => $orgId])->first(['id', 'branch_id']) ?? throw DomainError::make('resource.not_found', 404);
        $this->authz->authorizeMembership($this->ctx->membership(), 'messages.task', $t->branch_id);

        return (int) $t->id;
    }
}
