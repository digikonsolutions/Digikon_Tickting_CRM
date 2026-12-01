<?php

namespace App\Http\Controllers;

use App\Services\SuggestionOutcomes;
use App\Services\TicketSuggestions;
use App\Services\TicketTemplateRegistry;
use App\Support\ServiceCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** "Who should do this?" for a ticket that is about to be written. No ticket or project is created or changed. */
class TicketSuggestionController extends Controller
{
    public function __invoke(Request $request, TicketSuggestions $suggestions, SuggestionOutcomes $outcomes): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'service_type' => ['nullable', 'string', Rule::in(ServiceCatalog::keys())],
            'work_type' => ['nullable', 'string', Rule::in(TicketTemplateRegistry::types())],
            'estimated_hours' => ['nullable', 'numeric', 'min:0.01', 'max:'.config('scheduling.max_project_hours', 180)],
        ]);

        $user = $request->user();
        $answer = $suggestions->suggest($user, $data);
        // Noted so that, once the ticket is made, we know whether the first choice was taken.
        $first = collect($answer['suggestions'])->firstWhere('can_create', true);

        return response()->json($answer + [
            'suggestion_id' => rescue(fn () => $outcomes->offered($user, $first['project']['id'] ?? null)),
            'record' => $outcomes->record((int) $user->agency_id)['projects'],
        ]);
    }
}
