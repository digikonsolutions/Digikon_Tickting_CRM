<?php

namespace App\Http\Controllers;

use App\Services\Brief\AgencyBriefs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Today's brief" on the owner dashboard. Reading costs nothing; writing with the AI is one use, once a day unless refreshed. */
class AgencyBriefController extends Controller
{
    public function show(Request $request, AgencyBriefs $briefs): JsonResponse
    {
        return response()->json(['brief' => $briefs->show($request->user())]);
    }

    public function write(Request $request, AgencyBriefs $briefs): JsonResponse
    {
        $data = $request->validate(['refresh' => ['sometimes', 'boolean']]);

        return response()->json(['brief' => $briefs->write($request->user(), (bool) ($data['refresh'] ?? false))]);
    }
}
