<?php

namespace App\Http\Controllers;

use App\Models\AttendanceMonthClose;
use App\Services\Attendance\Insights;
use App\Services\Attendance\MonthClose;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Administrators: month closing, the payroll files and the attendance insights. Routes are admin-only. */
class AttendanceExtrasController extends Controller
{
    public function __construct(private MonthClose $months) {}

    public function insights(Insights $insights): JsonResponse
    {
        return response()->json($insights->build());
    }

    /** The last twelve months, with what blocks closing the open ones. */
    public function months(): JsonResponse
    {
        $closes = AttendanceMonthClose::query()->with('closer:id,name')->get()->keyBy('month');
        $now = CarbonImmutable::now(config('attendance.defaults.timezone', 'Asia/Karachi'))->startOfMonth();
        $rows = [];
        for ($i = 0; $i < 12; $i++) {
            $month = $now->subMonths($i)->format('Y-m');
            $close = $closes->get($month);
            $closed = $close?->closed_at !== null;
            $rows[] = [
                'month' => $month, 'closed' => $closed, 'closed_at' => $close?->closed_at?->toIso8601String(), 'closed_by' => $closed ? $close->closer?->name : null,
                'reopen_reason' => $closed ? null : $close?->reopen_reason,
                // Only worked out for the recent months: older ones are looked at when someone tries to close them.
                'blockers' => $closed || $i > 2 ? [] : $this->months->blockers($month),
            ];
        }

        return response()->json(['months' => $rows]);
    }

    public function close(Request $request, string $month): JsonResponse
    {
        $this->months->close($month, $request->user());

        return $this->months();
    }

    public function reopen(Request $request, string $month): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $this->months->reopen($month, $request->user(), $data['reason']);

        return $this->months();
    }

    public function export(string $month, string $format): Response
    {
        $close = AttendanceMonthClose::query()->where('month', $month)->whereNotNull('closed_at')->firstOrFail();
        $name = "payroll-attendance-{$month}.{$format}";
        if ($format === 'pdf') {
            return response($this->months->pdf($close), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\"", 'Cache-Control' => 'private, no-store']);
        }
        [$head, $body] = $this->months->table($close);

        return response()->streamDownload(function () use ($head, $body): void {
            $out = fopen('php://output', 'w');
            $cell = fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value; // spreadsheet formulas are not run
            fputcsv($out, $head);
            foreach ($body as $line) {
                fputcsv($out, array_map($cell, $line));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
