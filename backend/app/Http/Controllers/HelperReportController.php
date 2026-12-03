<?php

namespace App\Http\Controllers;

use App\Services\HelperReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** How the ticket helpers have done for the owner's own agency. Read only. */
class HelperReportController extends Controller
{
    public function __invoke(Request $request, HelperReport $report): JsonResponse
    {
        return response()->json($report->forAgency((int) $request->user()->agency_id));
    }
}
