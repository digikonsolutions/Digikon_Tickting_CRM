<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AgencyProfile;
use App\Models\MessageCheck;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketComment;
use App\Models\User;
use App\Services\Conversation\ClientConversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** What the admin and account managers see: every client conversation they are responsible for, and what was stopped. */
class ClientConversationController extends Controller
{
    public function __construct(private ClientConversation $conversation) {}

    public function index(Request $request): JsonResponse
    {
        $agencies = $this->agencies($request->user());
        $mine = fn ($query) => $query->whereNotNull('work_item_id')->when($agencies !== null, fn ($inner) => $inner->whereIn('agency_id', $agencies));

        $latest = TicketComment::query()->where('is_internal', false)->whereHas('ticket', $mine)
            ->selectRaw('max(id) as id')->groupBy('ticket_id')->orderByDesc('id')->limit(50)->pluck('id');
        $threads = TicketComment::query()->whereIn('id', $latest)->with(['user', 'ticket.agency'])->orderByDesc('id')->get()
            ->map(fn (TicketComment $comment): array => [
                ...$this->ticket($comment->ticket),
                'author' => $comment->user?->name,
                'excerpt' => Str::limit($comment->body, 140),
                'topic' => $comment->topic,
                'waiting_on_client' => $comment->user !== null && ! $comment->user->role->isAgencyRole(),
                'at' => $comment->created_at?->toISOString(),
            ])->values();

        $checks = fn () => MessageCheck::query()->whereHas('ticket', $mine)->with(['user', 'ticket.agency'])->orderByDesc('id');

        // Pictures and documents cannot be read by the contact check, so both sides' files are listed for a look.
        $files = TicketAttachment::query()->where('is_internal', false)->whereHas('ticket', $mine)->with(['ticket.agency', 'uploader'])->orderByDesc('id')->limit(50)->get()
            ->map(fn (TicketAttachment $file): array => [
                ...$this->ticket($file->ticket),
                'id' => $file->id,
                'name' => $file->original_name,
                'link' => $file->kind === 'link' ? $file->url : null,
                'author' => $file->uploader?->name ?? $file->uploader_name,
                'from_agency' => (bool) $file->uploader?->role->isAgencyRole(),
                'at' => $file->created_at?->toISOString(),
            ])->values();

        return response()->json([
            'files' => $files,
            'threads' => $threads,
            'held' => $checks()->where('status', 'pending')->get()->map(fn (MessageCheck $check): array => $this->check($check, $request->user()))->values(),
            'blocked' => $checks()->where('outcome', 'blocked')->limit(30)->get()->map(fn (MessageCheck $check): array => $this->check($check, $request->user()))->values(),
        ]);
    }

    public function approve(Request $request, MessageCheck $check): JsonResponse
    {
        return $this->decide($request, $check, true);
    }

    public function reject(Request $request, MessageCheck $check): JsonResponse
    {
        return $this->decide($request, $check, false);
    }

    private function decide(Request $request, MessageCheck $check, bool $approve): JsonResponse
    {
        $agencies = $this->agencies($request->user());
        abort_unless($agencies === null || in_array((int) $check->ticket->agency_id, $agencies, true), 404);
        abort_if($check->user_id === $request->user()->id, 403, 'Someone else has to check your own message.');
        $this->conversation->decide($check, $request->user(), $approve);

        return response()->json(['status' => $check->status]);
    }

    /** @return list<int>|null the agencies this person looks after; null means all of them */
    private function agencies(User $user): ?array
    {
        if ($user->role === Role::Admin) {
            return null;
        }
        $ids = AgencyProfile::query()->where('account_manager_id', $user->id)->pluck('agency_id')->map(fn ($id): int => (int) $id)->all();
        abort_if($ids === [], 403, 'Only an account manager or administrator can see client conversations.');

        return $ids;
    }

    private function ticket(Ticket $ticket): array
    {
        return ['ticket_id' => $ticket->id, 'key' => $ticket->key, 'title' => $ticket->title, 'agency' => $ticket->agency?->name, 'status' => $ticket->status];
    }

    private function check(MessageCheck $check, User $viewer): array
    {
        return [
            ...$this->ticket($check->ticket),
            'id' => $check->id,
            'author' => $check->user?->name,
            'from_agency' => (bool) $check->user?->role->isAgencyRole(),
            'body' => $check->body,
            'reasons' => $check->reasons,
            'own' => $check->user_id === $viewer->id,
            'at' => $check->created_at?->toISOString(),
        ];
    }
}
