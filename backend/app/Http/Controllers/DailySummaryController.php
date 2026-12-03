<?php

namespace App\Http\Controllers;

use App\Services\DailySummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Today": what needs the caller's agency (or, for a client, their own work). Read only. */
class DailySummaryController extends Controller
{
    public function __invoke(Request $request, DailySummary $summary): JsonResponse
    {
        return response()->json($summary->build($request->user()));
    }
}
