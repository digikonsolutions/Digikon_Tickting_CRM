<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use App\Services\TicketHealth;
use App\Services\TicketNextAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** One click on a ticket's "Next action". Owners only, their own agency's tickets only. Undo and the feed are the projects'. */
class TicketActionController extends Controller
{
    public function store(Request $request, Ticket $ticket, TicketNextAction $actions): JsonResponse
    {
        $owner = $request->user();
        abort_unless((int) $ticket->agency_id === (int) $owner->agency_id, 404);
        $data = $request->validate(['action' => ['required', 'in:ask_update'], 'note' => ['sometimes', 'nullable', 'string', 'max:400']]);
        // The note is written by a person: nothing that looks like a password or key goes to a colleague's inbox or email.
        if (filled($data['note'] ?? null) && app(\App\Services\Support\SecretScanner::class)->scan($data['note']) !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['note' => 'The note seems to hold a password or key. Please take it out.']);
        }
        abort_if(in_array($ticket->status, TicketHealth::CLOSED, true), 422, 'This ticket is no longer open.');
        $ticket->loadMissing('workItem.employee');

        $result = $actions->askForUpdate($ticket, $owner, $data['note'] ?? null);

        return response()->json($result, $result['applied'] ? 201 : 200);
    }

    /** The note for "ask for an update", to read and change before sending: AI's if the owner chose it, else the plain one. */
    public function draft(Request $request, Ticket $ticket, TicketNextAction $actions): JsonResponse
    {
        $owner = $request->user();
        abort_unless((int) $ticket->agency_id === (int) $owner->agency_id, 404);
        abort_if(in_array($ticket->status, TicketHealth::CLOSED, true), 422, 'This ticket is no longer open.');
        $ticket->loadMissing('workItem.employee');

        return response()->json($actions->draftNote($ticket, $owner));
    }
}
