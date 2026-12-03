<?php

namespace App\Http\Controllers;

use App\Services\Ai\EmailTickets;
use App\Services\Ai\TicketDrafts;
use App\Support\ServiceCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** "Help me fill this ticket": whether the helper is offered and how much is left, and one draft. No ticket is created here. */
class TicketDraftController extends Controller
{
    public function status(Request $request, TicketDrafts $drafts, EmailTickets $emails): JsonResponse
    {
        $available = $drafts->available($request->user());

        // Only counts are read here: asking this never calls the AI.
        return response()->json([
            'available' => $available,
            'email' => $emails->available($request->user()),
            'test_mode' => $available && $drafts->testMode(),
            'usage' => $available ? $drafts->allowance($request->user()) : null,
        ]);
    }

    /** "Paste an email, get the work": whether it is offered, and what a pasted email turns into. No ticket is created. */
    public function email(Request $request, EmailTickets $emails): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'min:10', 'max:'.config('ai.email.max_chars')]]);
        $result = $emails->split($request->user(), $data['email']);

        return response()->json($result + ['usage' => $emails->allowance($request->user())]);
    }

    public function store(Request $request, TicketDrafts $drafts): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'service_type' => ['nullable', 'string', Rule::in(ServiceCatalog::keys())],
        ]);

        $result = $drafts->draft($request->user(), $data);

        return response()->json($result + ['test_mode' => $drafts->testMode(), 'usage' => $drafts->allowance($request->user())]);
    }
}
