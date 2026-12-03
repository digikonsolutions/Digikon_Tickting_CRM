<?php

namespace App\Http\Controllers;

use App\Models\DeskThread;
use App\Services\Assistant\Chat;
use App\Services\AwayDesk\Availability;
use App\Services\AwayDesk\Desk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A client's side of the away desk: their own conversation with their agency, and nothing else. */
class DeskClientController extends Controller
{
    public function __construct(private Desk $desk, private Availability $availability, private Chat $chat) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->payload($request));
    }

    public function store(Request $request): JsonResponse
    {
        $message = $request->validate(['message' => ['required', 'string', 'max:'.config('away_desk.max_length')]])['message'];
        abort_unless($this->availability->settings($request->user()->agency_id)->enabled, 403, 'Messages are not switched on for your agency.');
        $this->desk->receive($request->user(), $message);

        return response()->json($this->payload($request), 201);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $user = $request->user();
        $settings = $this->availability->settings($user->agency_id);
        $thread = DeskThread::query()->where('agency_id', $user->agency_id)->where('client_id', $user->id)->first();

        return [
            'enabled' => $settings->enabled,
            'away' => $settings->enabled && $this->availability->isAway($settings),
            'team' => $this->desk->teamName($user),
            'retention_days' => (int) config('away_desk.retention_days'),
            'starters' => $this->chat->starters($user),
            'messages' => $thread === null ? [] : $this->desk->messages($thread),
        ];
    }
}
