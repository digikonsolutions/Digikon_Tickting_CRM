<?php

namespace App\Services\Attendance;

use App\Models\AttendanceEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Early warnings, attendance beside ticket time, and weekly trends. Everything here is information: nothing changes a
 * record, and every alert says what it was drawn from.
 */
class Insights
{
    public function __construct(private AttendanceService $attendance, private AttendanceAdminService $admin) {}

    /**
     * @return array{from: string, to: string, alerts: list<array<string, mixed>>, comparison: list<array<string, mixed>>, trends: list<array<string, mixed>>}
     */
    public function build(int $weeks = 8): array
    {
        $today = CarbonImmutable::now(AttendancePolicy::validTimezone(\App\Models\AttendanceSetting::current()->timezone))->startOfDay();
        $from = $today->startOfWeek()->subWeeks($weeks - 1);
        $recent = $today->subDays(13)->toDateString(); // alerts look at the last two weeks
        $alerts = [];
        $comparison = [];
        $buckets = [];

        foreach ($this->admin->employees() as $employee) {
            $days = $this->attendance->days($employee, $from->toDateString(), $today->toDateString());
            $policy = $this->attendance->policy($employee);

            $last = array_values(array_filter($days, fn ($d) => $d['date'] >= $recent));
            $this->personal($alerts, $employee, $last);
            $sum = $this->attendance->summarize($last, $policy);
            $comparison[] = [
                'employee' => ['id' => $employee->id, 'name' => $employee->name],
                'worked_minutes' => $sum['worked_minutes'], 'tracked_minutes' => $sum['tracked_minutes'],
                'tracked_percent' => $sum['worked_minutes'] > 0 ? (int) round($sum['tracked_minutes'] * 100 / $sum['worked_minutes']) : null,
            ];

            foreach ($days as $day) {
                $week = CarbonImmutable::parse($day['date'])->startOfWeek()->toDateString();
                $buckets[$week] ??= ['week' => $week, 'scheduled' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'worked_minutes' => 0, 'tracked_minutes' => 0];
                $status = $day['status'];
                $off = $day['record']['off_day_work'] ?? false;
                if (! $off && in_array($status, ['present', 'late', 'half_day', 'incomplete', 'absent'], true)) {
                    $buckets[$week]['scheduled']++;
                    $buckets[$week]['present'] += $status === 'absent' ? 0 : 1;
                }
                $buckets[$week]['absent'] += $status === 'absent' ? 1 : 0;
                $buckets[$week]['late'] += ($day['record']['is_late'] ?? false) ? 1 : 0;
                $buckets[$week]['worked_minutes'] += $day['record']['worked_minutes'] ?? 0;
                $buckets[$week]['tracked_minutes'] += $day['tracked_minutes'];
            }
        }

        $this->network($alerts, $recent);
        $this->browsers($alerts, $recent);
        ksort($buckets);

        return [
            'from' => $recent, 'to' => $today->toDateString(),
            'alerts' => $alerts,
            'comparison' => $comparison,
            'trends' => array_values(array_map(fn (array $b): array => $b + ['attendance_percent' => $b['scheduled'] > 0 ? (int) round($b['present'] * 100 / $b['scheduled']) : null], $buckets)),
        ];
    }

    /** @param list<array<string, mixed>> $days */
    private function personal(array &$alerts, User $employee, array $days): void
    {
        $dates = fn (callable $test): array => array_values(array_map(fn ($d) => $d['date'], array_filter($days, $test)));
        $checks = [
            ['late', 3, 'Late three or more times', $dates(fn ($d) => $d['record']['is_late'] ?? false)],
            ['missed_check_out', 1, 'Did not check out', $dates(fn ($d) => $d['status'] === 'incomplete')],
            ['absent', 2, 'Absent twice or more', $dates(fn ($d) => $d['status'] === 'absent')],
        ];
        foreach ($checks as [$kind, $limit, $label, $found]) {
            if (count($found) >= $limit) {
                $alerts[] = ['kind' => $kind, 'title' => $label, 'employee' => ['id' => $employee->id, 'name' => $employee->name], 'evidence' => $found];
            }
        }
    }

    /** Different people checking in from the same address within the same minute. Normal in an office; worth a look remotely. */
    private function network(array &$alerts, string $since): void
    {
        $groups = AttendanceEvent::query()->where('action', 'check_in')->where('outcome', 'accepted')->whereNotNull('ip')
            ->where('created_at', '>=', CarbonImmutable::parse($since))->orderBy('created_at')->get(['user_id', 'ip', 'created_at'])
            ->groupBy(fn ($e) => $e->ip.'|'.$e->created_at->format('Y-m-d H:i'))
            ->filter(fn ($events) => $events->pluck('user_id')->unique()->count() > 1);
        if ($groups->isEmpty()) {
            return;
        }
        $names = User::query()->whereIn('id', $groups->flatten()->pluck('user_id')->unique())->pluck('name', 'id');
        $pairs = [];
        foreach ($groups as $key => $events) {
            $who = $events->pluck('user_id')->unique()->sort()->map(fn ($id) => $names[$id] ?? "#{$id}")->implode(' and ');
            $pairs[$who][] = substr(explode('|', $key)[1], 0, 16).' UTC';
        }
        foreach ($pairs as $who => $times) {
            $alerts[] = ['kind' => 'same_minute', 'title' => 'Checked in from one address in the same minute', 'employee' => ['id' => null, 'name' => $who], 'evidence' => $times];
        }
    }

    /** One browser used by two accounts (recorded by the access rules while device rules are on). */
    private function browsers(array &$alerts, string $since): void
    {
        DB::table('attendance_access_audits')->where('action', 'shared_browser')->where('created_at', '>=', CarbonImmutable::parse($since))->orderByDesc('id')->limit(50)->get()
            ->each(function ($row) use (&$alerts): void {
                $alerts[] = ['kind' => 'shared_browser', 'title' => 'One browser used by two accounts', 'employee' => ['id' => null, 'name' => $row->summary], 'evidence' => [substr((string) $row->created_at, 0, 16).' UTC']];
            });
    }
}
