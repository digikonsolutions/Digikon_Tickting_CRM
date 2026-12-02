<?php

namespace App\Http\Controllers;

use App\Models\AssistantTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What people typed in the Ask panel and how the answers were rated, so weak answers can be found and fixed. Admins only. */
class AdminAssistantTurnController extends Controller
{
    private const DAYS = 30;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter' => ['sometimes', Rule::in(['all', 'down', 'up', 'missed'])],
            'role' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);
        $since = now()->subDays(self::DAYS);
        $recent = AssistantTurn::query()->where('created_at', '>=', $since);

        $rows = (clone $recent)->with(['user:id,name', 'agency:id,name'])
            ->when(($data['filter'] ?? 'all') === 'down', fn ($q) => $q->where('rating', 'down'))
            ->when(($data['filter'] ?? 'all') === 'up', fn ($q) => $q->where('rating', 'up'))
            ->when(($data['filter'] ?? 'all') === 'missed', fn ($q) => $q->where('understood', false))
            ->when(! empty($data['role']), fn ($q) => $q->where('role', $data['role']))
            ->latest('id')->limit(100)->get();

        return response()->json([
            'days' => self::DAYS,
            'counts' => [
                'total' => (clone $recent)->count(),
                'missed' => (clone $recent)->where('understood', false)->count(),
                'up' => (clone $recent)->where('rating', 'up')->count(),
                'down' => (clone $recent)->where('rating', 'down')->count(),
            ],
            'turns' => $rows->map(fn (AssistantTurn $t) => [
                'id' => $t->id, 'at' => $t->created_at, 'role' => $t->role, 'channel' => $t->channel,
                'person' => $t->user?->name, 'agency' => $t->agency?->name,
                'message' => $t->message, 'understood' => $t->understood, 'used_ai' => $t->used_ai,
                'answer_title' => $t->answer_title, 'rating' => $t->rating, 'comment' => $t->comment,
            ])->values(),
        ]);
    }
}
