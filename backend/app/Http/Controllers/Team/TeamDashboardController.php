<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Reports\CsvExport;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamDashboard;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TeamDashboardController extends Controller
{
    public function __construct(private TeamDashboard $dashboard, private TeamAccess $access) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->dashboard->overview($request->user(), ...$this->when($request)));
    }

    /** Tasks across every department the person can open, for the Tasks page. */
    public function tasks(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'view' => ['sometimes', Rule::in(array_keys(TeamDashboard::VIEWS))],
            'space' => ['sometimes', 'integer'],
            'assignee' => ['sometimes', 'regex:/^(me|\d+)$/'],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'led' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', Rule::in(['newest', 'due'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json($this->dashboard->tasks($request->user(), $filters));
    }

    public function person(Request $request, User $person): JsonResponse
    {
        return response()->json($this->dashboard->person($request->user(), $person, ...$this->when($request)));
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($this->access->isAdmin($request->user()), 403, 'Only the administrator can export hours.');
        [$period, $date] = $this->when($request);
        [$from, $to] = $this->dashboard->range($period, $date);
        $rows = $this->dashboard->exportRows($period, $date);

        return CsvExport::response(
            "team-hours-{$from->toDateString()}-{$to->toDateString()}.csv",
            ['Date', 'Employee', 'Department', 'List', 'Task', 'Hours', 'Task estimate (hours)', 'Note'],
            array_slice($rows, 0, CsvExport::MAX_ROWS),
            count($rows) > CsvExport::MAX_ROWS,
        );
    }

    /** @return array{0: string, 1: CarbonImmutable} the period and the day it is counted around */
    private function when(Request $request): array
    {
        $data = $request->validate([
            'period' => ['sometimes', Rule::in(TeamDashboard::PERIODS)],
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $date = isset($data['date']) ? CarbonImmutable::parse($data['date'], config('app.timezone'))->startOfDay() : $this->dashboard->today();

        return [$data['period'] ?? 'week', $date];
    }
}
