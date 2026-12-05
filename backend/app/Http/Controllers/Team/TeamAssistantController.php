<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\TeamSpace;
use App\Services\Ai\PromptHelper;
use App\Services\Ai\TeamAssistant;
use App\Services\Team\TeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The assistant of Team tasks, for department leads and the admin. It changes nothing: it prepares steps to confirm. */
class TeamAssistantController extends Controller
{
    /** Whether it is offered to this person, and in which departments: those they lead (every one for the admin). */
    public function status(Request $request, TeamAccess $access, PromptHelper $helper): JsonResponse
    {
        $user = $request->user();
        $spaces = $helper->available($user)
            ? TeamSpace::query()->whereIn('id', $access->ledSpaceIds($user))->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])
            : collect();
        $available = $spaces->isNotEmpty();

        return response()->json([
            'available' => $available,
            'test_mode' => $available && $helper->testMode(),
            'usage' => $available ? $helper->allowance($user) : null,
            'spaces' => $spaces->map(fn (TeamSpace $space): array => ['id' => $space->id, 'name' => $space->name])->values()->all(),
        ]);
    }

    public function prepare(Request $request, TeamSpace $space, TeamAssistant $assistant, PromptHelper $helper): JsonResponse
    {
        $prompt = $request->validate(['prompt' => ['required', 'string', 'max:'.config('ai.bot.max_prompt_chars')]])['prompt'];
        $result = $assistant->prepare($request->user(), $space, $prompt);

        return response()->json($result + ['test_mode' => $helper->testMode(), 'usage' => $helper->allowance($request->user())]);
    }
}
