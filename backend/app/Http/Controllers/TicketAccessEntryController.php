<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\TicketAccessEntry;
use App\Models\User;
use App\Services\Conversation\ClientConversation;
use App\Services\Conversation\ContactGuard;
use App\Services\TicketAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "Share access": logins for one project ticket, in set fields. Only the agency (or the admin) adds them, so an employee
 * cannot use it to pass on their own address.
 */
class TicketAccessEntryController extends Controller
{
    public function __construct(private TicketAccess $access, private ClientConversation $conversation) {}

    public function index(Request $request, Ticket $ticket): JsonResponse
    {
        $user = $request->user();
        $this->authorizeRead($user, $ticket);

        return response()->json([
            'entries' => TicketAccessEntry::query()->where('ticket_id', $ticket->id)->orderBy('id')->get()->map(fn (TicketAccessEntry $entry): array => $this->payload($entry))->values(),
            'can_edit' => $this->mayEdit($user, $ticket),
        ]);
    }

    public function store(Request $request, Ticket $ticket, ContactGuard $guard): JsonResponse
    {
        $user = $request->user();
        $this->authorizeRead($user, $ticket);
        abort_unless($this->mayEdit($user, $ticket), 403, 'Only the agency can add access details.');
        abort_if(in_array($ticket->status, ['done', 'cancelled'], true), 422, 'This ticket is closed.');
        $data = $request->validate([
            'service' => ['required', 'string', 'max:120'],
            'login' => ['nullable', 'string', 'max:190', 'required_without:secret'],
            'secret' => ['nullable', 'string', 'max:500', 'required_without:login'],
            'url' => ['nullable', 'string', 'url:http,https', 'max:500'],
        ]);
        // A login may well be an email address; the name and the web address have no reason to hold contact details.
        foreach (['service', 'url'] as $field) {
            if ($guard->check($data[$field] ?? null)['level'] !== 'clear') {
                throw ValidationException::withMessages([$field => ClientConversation::BLOCKED_MESSAGE]);
            }
        }
        $entry = TicketAccessEntry::create([...$data, 'ticket_id' => $ticket->id, 'added_by' => $user->id]);

        return response()->json(['entry' => $this->payload($entry)], 201);
    }

    public function destroy(Request $request, Ticket $ticket, TicketAccessEntry $entry): JsonResponse
    {
        $user = $request->user();
        $this->authorizeRead($user, $ticket);
        abort_unless($this->mayEdit($user, $ticket), 403);
        abort_unless($entry->ticket_id === $ticket->id, 404);
        $entry->delete();

        return response()->json(['deleted' => true]);
    }

    private function authorizeRead(User $user, Ticket $ticket): void
    {
        abort_if($ticket->usesLifecycle(), 404);
        abort_unless($this->access->canView($user, $ticket) || $this->conversation->isManager($user, $ticket), 404);
    }

    private function mayEdit(User $user, Ticket $ticket): bool
    {
        return $user->role === Role::Admin || $this->access->isAgencyParticipant($user, $ticket);
    }

    private function payload(TicketAccessEntry $entry): array
    {
        return ['id' => $entry->id, 'service' => $entry->service, 'login' => $entry->login, 'secret' => $entry->secret, 'url' => $entry->url, 'added_at' => $entry->created_at?->toISOString()];
    }
}
