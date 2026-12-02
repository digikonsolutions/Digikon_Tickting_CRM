<?php

namespace App\Http\Controllers;

use App\Models\WorkItem;
use App\Services\Ai\ProjectUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Write the update for my client": a draft for the owner to read and change. Sends nothing to the client. */
class ProjectUpdateController extends Controller
{
    public function status(Request $request, ProjectUpdates $updates): JsonResponse
    {
        $available = $updates->available($request->user());

        return response()->json(['available' => $available, 'usage' => $available ? $updates->allowance($request->user()) : null]);
    }

    public function draft(Request $request, int $workItem, ProjectUpdates $updates): JsonResponse
    {
        $project = WorkItem::query()->where('agency_id', $request->user()->agency_id)->findOrFail($workItem);

        return response()->json($updates->write($request->user(), $project) + ['usage' => $updates->allowance($request->user())]);
    }
}
