<?php

namespace App\Http\Controllers;

use App\Services\Ai\EmployeeAssistant;
use App\Services\Ai\PromptHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Administrator only (see routes/api.php). It creates nobody: it prepares values for the Create employee form. */
class AdminEmployeeAssistantController extends Controller
{
    public function status(Request $request, PromptHelper $helper): JsonResponse
    {
        $available = $helper->available($request->user());

        return response()->json([
            'available' => $available,
            'test_mode' => $available && $helper->testMode(),
            'usage' => $available ? $helper->allowance($request->user()) : null,
        ]);
    }

    public function prepare(Request $request, EmployeeAssistant $assistant, PromptHelper $helper): JsonResponse
    {
        $prompt = $request->validate(['prompt' => ['required', 'string', 'max:'.config('ai.bot.max_prompt_chars')]])['prompt'];
        $result = $assistant->prepare($request->user(), $prompt);

        return response()->json($result + ['test_mode' => $helper->testMode(), 'usage' => $helper->allowance($request->user())]);
    }
}
