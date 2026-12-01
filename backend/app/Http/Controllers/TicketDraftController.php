<?php

namespace App\Http\Controllers;

use App\Services\Ai\TicketDrafts;
use App\Support\ServiceCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** "Help me fill this ticket": whether the helper is offered, and one draft. No ticket is created here. */
class TicketDraftController extends Controller
{
    public function status(Request $request, TicketDrafts $drafts): JsonResponse
    {
        $available = $drafts->available($request->user());

        return response()->json(['available' => $available, 'test_mode' => $available && $drafts->testMode()]);
    }

    public function store(Request $request, TicketDrafts $drafts): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'service_type' => ['nullable', 'string', Rule::in(ServiceCatalog::keys())],
        ]);

        return response()->json($drafts->draft($request->user(), $data) + ['test_mode' => $drafts->testMode()]);
    }
}
