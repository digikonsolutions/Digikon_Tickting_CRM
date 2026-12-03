<?php

namespace App\Http\Controllers;

use App\Models\DeskMessage;
use App\Models\DeskSetting;
use App\Models\DeskThread;
use App\Services\Ai\ReplySuggestions;
use App\Services\AwayDesk\Availability;
use App\Services\AwayDesk\Desk;
use App\Services\AwayDesk\SupportHandover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The owner's side of the away desk: settings, what is waiting, and replies. Always the owner's own agency. */
class DeskOwnerController extends Controller
{
    public function __construct(private Desk $desk, private Availability $availability) {}

    /** Urgent conversations first, then those waiting, then the rest by latest message. */
    public function index(Request $request): JsonResponse
    {
        $agencyId = $request->user()->agency_id;
        $threads = DeskThread::query()->with(['client:id,name', 'supportTicket:id,ref,status'])->where('agency_id', $agencyId)->whereNotNull('last_message_at')
            ->orderByDesc('urgent')->orderByDesc('needs_owner')->orderByDesc('last_message_at')->orderByDesc('id')->limit(100)->get();
        $latest = DeskMessage::query()->whereIn('id', DeskMessage::query()->whereIn('desk_thread_id', $threads->pluck('id'))->where('sender', 'client')
            ->selectRaw('max(id)')->groupBy('desk_thread_id'))->pluck('body', 'desk_thread_id');
        $day = DeskMessage::query()->whereHas('thread', fn ($q) => $q->where('agency_id', $agencyId))->where('created_at', '>=', now()->subDay());

        return response()->json([
            'settings' => $this->present($this->availability->settings($agencyId)),
            'report' => [
                'waiting' => $threads->where('needs_owner', true)->count(),
                'urgent' => $threads->where('urgent', true)->count(),
                'messages_24h' => (clone $day)->where('sender', 'client')->count(),
                'answered_24h' => (clone $day)->where('kind', 'answer')->count(),
            ],
            'threads' => $threads->map(fn (DeskThread $t): array => $this->summary($t) + ['last_text' => $latest[$t->id] ?? null])->values(),
        ]);
    }

    public function show(Request $request, int $thread): JsonResponse
    {
        return $this->conversation($this->find($request, $thread));
    }

    public function reply(Request $request, int $thread): JsonResponse
    {
        $message = $request->validate(['message' => ['required', 'string', 'max:'.config('away_desk.max_length')]])['message'];
        $found = $this->find($request, $thread);
        $this->desk->ownerReply($request->user(), $found, $message);

        return $this->conversation($found->refresh());
    }

    /** What the support form would start with for this conversation. Creates nothing. */
    public function supportDraft(Request $request, int $thread, SupportHandover $handover): JsonResponse
    {
        return response()->json($handover->draft($this->find($request, $thread)));
    }

    /** "Ask support about this": the owner's checked draft becomes a support ticket of their own agency. */
    public function askSupport(Request $request, int $thread, SupportHandover $handover): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:10000'],
            'expected_result' => ['required', 'string', 'max:5000'],
            'urgent' => ['sometimes', 'boolean'],
        ]);
        $found = $this->find($request, $thread);
        $ticket = $handover->send($request->user(), $found, $data);

        return response()->json(['ticket' => ['ref' => $ticket->ref, 'title' => $ticket->title, 'link' => "/agency/support/{$ticket->ref}"]] + $this->conversation($found->refresh())->getData(true), 201);
    }

    /** A draft reply for the owner to read and change. One press is one AI use; nothing is sent to the client. */
    public function suggestReply(Request $request, int $thread, ReplySuggestions $suggestions): JsonResponse
    {
        $found = $this->find($request, $thread);
        $result = $suggestions->suggest($request->user(), $found);

        return response()->json($result + ['usage' => $suggestions->allowance($request->user())]);
    }

    public function done(Request $request, int $thread): JsonResponse
    {
        $found = $this->find($request, $thread);
        $this->desk->done($found);

        return $this->conversation($found->refresh());
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'away_now' => ['required', 'boolean'],
            'email_urgent' => ['required', 'boolean'],
            'work_days' => ['present', 'array', 'max:7'],
            'work_days.*' => ['integer', 'between:1,7', 'distinct'],
            'work_start' => ['required', 'date_format:H:i'],
            'work_end' => ['required', 'date_format:H:i', 'different:work_start'],
            'timezone' => ['required', 'timezone:all'],
        ]);
        $data['work_days'] = array_values(array_map('intval', $data['work_days']));
        sort($data['work_days']);
        $saved = DeskSetting::query()->updateOrCreate(['agency_id' => $request->user()->agency_id], $data);

        return response()->json(['settings' => $this->present($saved)]);
    }

    private function find(Request $request, int $id): DeskThread
    {
        return DeskThread::query()->with(['client:id,name', 'supportTicket:id,ref,status'])->where('agency_id', $request->user()->agency_id)->findOrFail($id);
    }

    private function conversation(DeskThread $thread): JsonResponse
    {
        $suggestions = app(ReplySuggestions::class);
        $user = request()->user();
        $available = $suggestions->available($user);

        return response()->json([
            'thread' => $this->summary($thread), 'messages' => $this->desk->messages($thread),
            'suggest' => ['available' => $available, 'usage' => $available ? $suggestions->allowance($user) : null],
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(DeskThread $t): array
    {
        return [
            'id' => $t->id,
            'client' => $t->client?->name ?? 'Former client',
            'needs_owner' => $t->needs_owner,
            'urgent' => $t->urgent,
            'bot_quiet_until' => $t->bot_quiet_until?->isFuture() ? $t->bot_quiet_until->toIso8601String() : null,
            'last_message_at' => $t->last_message_at?->toIso8601String(),
            // Where it stands: the assistant answered, waiting for the owner, waiting for support, or answered.
            'handover' => app(SupportHandover::class)->state($t),
            'support' => $t->supportTicket ? ['ref' => $t->supportTicket->ref, 'link' => "/agency/support/{$t->supportTicket->ref}", 'status' => $t->supportTicket->status] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function present(DeskSetting $s): array
    {
        return [
            'enabled' => $s->enabled, 'away_now' => $s->away_now, 'email_urgent' => $s->email_urgent,
            'work_days' => $s->work_days, 'work_start' => $s->work_start, 'work_end' => $s->work_end,
            'timezone' => $s->timezone, 'saved' => $s->exists,
            'away' => $s->enabled && $this->availability->isAway($s),
        ];
    }
}
