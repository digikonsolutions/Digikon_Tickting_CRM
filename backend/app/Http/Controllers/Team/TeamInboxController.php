<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The Team inbox: what needs the person's attention on team work, apart from the company's other notices. It reads the
 * person's own notifications (assigned, mentioned, blocked, ready for review) and sorts them for reading.
 */
class TeamInboxController extends Controller
{
    private const LIMIT = 60;

    /** Team notices are stored with this type; the JSON column is plain text, so it is matched as text. */
    private function notices($user)
    {
        return $user->notifications()->where('data', 'like', '%"type":"team_task"%');
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['filter' => ['sometimes', 'in:all,unread,mentions']]);
        $user = $request->user();
        $filter = $request->query('filter', 'all');

        $items = $this->notices($user)
            ->when($filter === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when($filter === 'mentions', fn ($q) => $q->where('data', 'like', '%mentioned%'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)->get();

        return response()->json([
            'items' => $items->map(fn (DatabaseNotification $n): array => $this->payload($n))->values()->all(),
            'unread' => $this->notices($user)->whereNull('read_at')->count(),
        ]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $this->notices($request->user())->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }

    /** @return array<string, mixed> */
    private function payload(DatabaseNotification $n): array
    {
        $title = (string) ($n->data['title'] ?? '');

        return [
            'id' => $n->id,
            'kind' => match (true) {
                str_contains($title, 'mentioned') => 'mention',
                str_contains($title, 'blocked') => 'blocked',
                str_contains($title, 'review') => 'review',
                str_contains($title, 'assigned') || str_contains($title, 'given') => 'assigned',
                default => 'update',
            },
            'title' => $title, 'body' => $n->data['body'] ?? null, 'actor' => $n->data['actor_name'] ?? null,
            'url' => $n->data['url_path'] ?? null, 'read' => $n->read_at !== null, 'at' => $n->created_at?->toIso8601String(),
        ];
    }
}
