<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** In-app Notification Center and per-category channel preferences (REQ-NTF-001/002). */
class NotificationController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['unread' => ['nullable', 'boolean'], 'before' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'between:1,100']]);
        $q = DB::table('user_notifications')->where('user_id', $request->user()->id)->orderByDesc('id');
        if ($request->boolean('unread')) {
            $q->whereNull('read_at');
        }
        if (! empty($data['before'])) {
            $q->where('id', '<', DB::table('user_notifications')->where('ulid', $data['before'])->value('id') ?? PHP_INT_MAX);
        }
        $rows = $q->limit($data['limit'] ?? 30)->get();

        return response()->json([
            'data' => $rows->map(fn ($n) => ['id' => $n->ulid, 'category' => $n->category, 'type' => $n->type, 'data' => json_decode($n->data, true), 'read_at' => $n->read_at, 'created_at' => $n->created_at]),
            'meta' => ['unread' => DB::table('user_notifications')->where('user_id', $request->user()->id)->whereNull('read_at')->count()],
        ]);
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        DB::table('user_notifications')->where(['user_id' => $request->user()->id, 'ulid' => $notification])->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(null, 204);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        DB::table('user_notifications')->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(null, 204);
    }

    public function preferences(Request $request, Notifier $notifier): JsonResponse
    {
        $uid = $request->user()->id;

        return response()->json(['data' => collect(Notifier::CATEGORIES)->map(fn ($c) => [
            'category' => $c, 'mandatory' => in_array($c, Notifier::MANDATORY, true),
            'push' => $notifier->channelEnabled($uid, $c, 'push'),
        ])]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preferences' => ['required', 'array', 'min:1'],
            'preferences.*.category' => ['required', Rule::in(Notifier::CATEGORIES)],
            'preferences.*.push' => ['required', 'boolean'],
        ]);
        foreach ($data['preferences'] as $p) {
            if (in_array($p['category'], Notifier::MANDATORY, true) && ! $p['push']) {
                continue;   // transactional categories cannot be switched off (REQ-NTF-002)
            }
            DB::table('notification_preferences')->updateOrInsert(
                ['user_id' => $request->user()->id, 'category' => $p['category'], 'channel' => 'push'],
                ['enabled' => $p['push'], 'updated_at' => now(), 'created_at' => now()],
            );
        }

        return $this->preferences($request, app(Notifier::class));
    }
}
