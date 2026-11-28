<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\EmployeeRequest;
use App\Models\User;
use App\Notifications\EmployeeRequestNotice;
use App\Services\Attendance\AttendancePolicy;
use Carbon\CarbonImmutable;

/** Who handles an employee request, when a reply is expected, and who is told. */
final class RequestDesk
{
    /** The active administrator with the fewest unfinished requests. */
    public function nextAssignee(): ?User
    {
        $load = EmployeeRequest::query()->whereNotIn('status', EmployeeRequest::CLOSED)
            ->selectRaw('assignee_id, count(*) as total')->groupBy('assignee_id')->pluck('total', 'assignee_id');

        return $this->admins()->orderBy('id')->get()->sortBy(fn (User $admin): array => [(int) ($load[$admin->id] ?? 0), $admin->id])->first();
    }

    public function admins()
    {
        return User::query()->where('role', Role::Admin->value)->where('is_active', true);
    }

    /** The end of the shift on the Nth working day after today, in the employee's own calendar. */
    public function dueAt(User $employee): CarbonImmutable
    {
        $policy = AttendancePolicy::for($employee);
        $wanted = max(1, (int) config('requests.reply_working_days', 2));
        $date = CarbonImmutable::parse($policy->today());
        $holidays = AttendanceHoliday::query()->whereBetween('date', [$date->toDateString(), $date->addDays(60)->toDateString()])
            ->get()->map(fn (AttendanceHoliday $h): string => $h->date->toDateString())->all();
        for ($found = 0, $tries = 0; $found < $wanted && $tries < 60; $tries++) {
            $date = $date->addDay();
            if ($policy->isWorkday($date->toDateString()) && ! in_array($date->toDateString(), $holidays, true)) {
                $found++;
            }
        }

        return $policy->shiftEnd($date->toDateString())->setTimezone((string) config('app.timezone'));
    }

    public function tellAdmin(EmployeeRequest $request, string $title): void
    {
        $assignee = $request->assignee;
        foreach ($assignee?->is_active ? [$assignee] : $this->admins()->get() as $admin) {
            $this->tell($admin, $title, "{$request->user?->name}: {$request->subject}", "/admin/requests/{$request->id}");
        }
    }

    public function tellEmployee(EmployeeRequest $request, string $title): void
    {
        if ($request->user) {
            $this->tell($request->user, $title, $request->subject, "/my-work/help/{$request->id}");
        }
    }

    private function tell(User $user, string $title, string $body, string $path): void
    {
        rescue(fn () => $user->notifyNow(new EmployeeRequestNotice(['title' => $title, 'body' => $body, 'url_path' => $path, 'action_text' => 'Open request'])));
    }
}
