<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRequest;
use App\Services\Reports\ReportInsights;
use App\Services\Reports\ReportScope;
use App\Services\Reports\ReportSummaries;
use Illuminate\Http\JsonResponse;

/**
 * What an agency report means: its numbers against the period before, forecasts, the facts that stand out, and (owners,
 * when switched on) the AI's wording of those facts. Same filters and scope as the report itself (ReportRequest).
 */
class ReportInsightsController extends Controller
{
    public function show(ReportRequest $request, string $type, ReportInsights $insights, ReportSummaries $summaries): JsonResponse
    {
        $data = $this->insights($request, $type, $insights);

        return response()->json(['insights' => $this->present($data, $request, $summaries, $summaries->saved($request->user(), $data))]);
    }

    public function summarize(ReportRequest $request, string $type, ReportInsights $insights, ReportSummaries $summaries): JsonResponse
    {
        $data = $this->insights($request, $type, $insights);
        $result = $summaries->write($request->user(), $data);

        return response()->json(['insights' => $this->present($data, $request, $summaries, $result['summary'], $result['message'])]);
    }

    private function insights(ReportRequest $request, string $type, ReportInsights $insights): array
    {
        abort_unless(in_array($type, ReportInsights::TABS, true), 404);
        $request->report();

        return $insights->build($type, $request->filters(), ReportScope::fromUser($request->user()));
    }

    private function present(array $data, ReportRequest $request, ReportSummaries $summaries, ?array $summary, ?string $message = null): array
    {
        return [
            ...$data,
            // Names stay on the server side of the facts list only as written; the "people" lists are not needed here.
            'facts' => array_map(fn (array $f): array => ['key' => $f['key'], 'severity' => $f['severity'], 'text' => $f['text']], $data['facts']),
            'ai' => ['available' => $summaries->available($request->user()), 'summary' => $summary, 'message' => $message],
        ];
    }
}
