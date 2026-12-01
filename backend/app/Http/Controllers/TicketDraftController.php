<?php

namespace App\Http\Controllers;

use App\Services\Ai\TicketDrafts;
use App\Support\ServiceCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** "Help me fill this ticket": whether the helper is offered and how much is left, and one draft. No ticket is created here. */
class TicketDraftController extends Controller
{
    public function status(Request $request, TicketDrafts $drafts): JsonResponse
    {
        $available = $drafts->available($request->user());

        // Only counts are read here: asking this never calls the AI.
        return response()->json([
            'available' => $available,
            'test_mode' => $available && $drafts->testMode(),
            'usage' => $available ? $drafts->allowance($request->user()) : null,
        ]);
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
