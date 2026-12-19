<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\ClientReportShare;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Reports\ReportSummaries;
use App\Services\Reports\SingleProjectReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * One project's status report. Owners and clients of the agency can open and print it; only the owner can add an AI
 * summary and share it as a link (shown through ClientReportController::shared, frozen as it was when shared).
 */
class ProjectReportController extends Controller
{
    public function __construct(private SingleProjectReport $reports, private ReportSummaries $summaries) {}

    public function show(Request $request, WorkItem $workItem): JsonResponse
    {
        $report = $this->report($request, $workItem);
        $owner = $request->user()->role === Role::AgencyOwner;

        return response()->json($this->present($request->user(), $workItem, $report, $owner ? $this->summaries->savedForProject($request->user(), $report) : null));
    }

    public function summarize(Request $request, WorkItem $workItem): JsonResponse
    {
        $report = $this->report($request, $workItem);
        $result = $this->summaries->writeForProject($request->user(), $report);

        return response()->json($this->present($request->user(), $workItem, $report, $result['summary'], $result['message']));
    }

    public function share(Request $request, WorkItem $workItem): JsonResponse
    {
        $report = $this->report($request, $workItem);
        $owner = $request->user();
        $token = Str::random(48);
        $share = ClientReportShare::create([
            'agency_id' => $owner->agency_id, 'client_id' => $workItem->client_id, 'work_item_id' => $workItem->id, 'created_by' => $owner->id, 'month' => null,
            'token_hash' => hash('sha256', $token), 'token' => $token,
            'payload' => [...$this->public($report), 'summary' => $this->summaries->savedForProject($owner, $report)],
            'expires_at' => now()->addDays(ClientReportController::SHARE_DAYS),
        ]);

        return response()->json(['share' => ClientReportController::shareRow($share)], 201);
    }

    private function report(Request $request, WorkItem $workItem): array
    {
        abort_unless((int) $workItem->agency_id === (int) $request->user()->agency_id, 404);

        return $this->reports->build($workItem);
    }

    private function present(User $user, WorkItem $workItem, array $report, ?array $summary, ?string $message = null): array
    {
        $owner = $user->role === Role::AgencyOwner;

        return [
            'report' => [...$this->public($report), 'summary' => $summary],
            'ai' => ['available' => $owner && $this->summaries->available($user), 'message' => $message],
            'shares' => $owner ? ClientReportShare::query()->where('agency_id', $user->agency_id)->where('work_item_id', $workItem->id)
                ->latest('id')->get()->map(fn (ClientReportShare $s): array => ClientReportController::shareRow($s))->all() : [],
        ];
    }

    private function public(array $report): array
    {
        return [...$report, 'facts' => array_map(fn (array $f): array => ['key' => $f['key'], 'text' => $f['text']], $report['facts'])];
    }
}
