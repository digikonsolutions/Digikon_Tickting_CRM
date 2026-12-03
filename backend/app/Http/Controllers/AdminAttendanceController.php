<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\AdminAttendanceRecordRequest;
use App\Http\Requests\AttendanceSettingsRequest;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\LeaveAllowance;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Attendance\AttendanceAdminService;
use App\Services\Attendance\AttendancePolicy;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\CorrectionService;
use App\Services\Attendance\LeaveService;
use App\Services\Attendance\MonthLock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Administrators: the board, records, requests, settings and reports. Routes are admin-only. */
class AdminAttendanceController extends Controller
{
    public function __construct(
        private AttendanceAdminService $admin,
        private AttendanceService $attendance,
        private CorrectionService $corrections,
        private LeaveService $leave,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']]);
        $date = $data['date'] ?? CarbonImmutable::now(AttendancePolicy::validTimezone(AttendanceSetting::current()->timezone))->toDateString();

        return response()->json($this->admin->overview($date));
    }

    /** Active employees, for pickers. */
    public function employees(): JsonResponse
    {
        return response()->json(['employees' => $this->admin->employees()->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'photo_url' => $user->photoUrl()])->values()]);
    }

    public function employeeMonth(Request $request, User $employee): JsonResponse
    {
        abort_unless($employee->role === Role::Employee, 404);
        $data = $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);

        return response()->json($this->admin->employeeMonth($employee, $data['month'] ?? CarbonImmutable::now()->format('Y-m')));
    }

    /** Recorded days (not derived absences), newest first, with filters. Absences and leave show on the board and the reports. */
    public function records(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['sometimes', 'integer'],
            'status' => ['sometimes', Rule::in(['present', 'late', 'half_day', 'incomplete'])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'search' => ['sometimes', 'string', 'max:100'],
            'adjusted' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $page = AttendanceRecord::query()->with(['user', 'breaks'])
            ->when($data['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['from'] ?? null, fn ($q, $from) => $q->where('work_date', '>=', $from))
            ->when($data['to'] ?? null, fn ($q, $to) => $q->where('work_date', '<=', $to))
            ->when(isset($data['adjusted']), fn ($q) => $q->where('adjusted', (bool) $data['adjusted']))
            ->when($data['search'] ?? null, fn ($q, $term) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")))
            ->orderByDesc('work_date')->orderBy('user_id')->paginate(25);

        return response()->json([
            'records' => collect($page->items())->map(function (AttendanceRecord $record) {
                $policy = $this->attendance->policy($record->user);

                return [
                    'employee' => ['id' => $record->user_id, 'name' => $record->user?->name, 'photo_url' => $record->user?->photoUrl()],
                    'timezone' => $policy->timezone,
                    ...$this->attendance->payload($record, $policy),
                ];
            })->values(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function saveRecord(AdminAttendanceRecordRequest $request): JsonResponse
    {
        $data = $request->validated();
        $employee = User::query()->findOrFail($data['user_id']);
        $policy = $this->attendance->policy($employee);
        $date = $data['work_date'];
        abort_if($date > $policy->today(), 422, 'You cannot record a day that has not started.');

        $in = $policy->at($date, $data['check_in']);
        $out = filled($data['check_out'] ?? null) ? $policy->at(($data['check_out_next_day'] ?? false) ? CarbonImmutable::parse($date)->addDay()->toDateString() : $date, $data['check_out']) : null;
        foreach (['check_in' => $in, 'check_out' => $out] as $field => $at) {
            if ($at !== null && $at->getTimestamp() > now()->getTimestamp()) {
                throw ValidationException::withMessages([$field => 'That time has not happened yet.']);
            }
        }
        $record = $this->attendance->applyTimes($employee, $date, $in, $out, 'admin_edit', $data['reason'], $request->user());

        return response()->json(['record' => $this->attendance->payload($record, $policy)]);
    }

    public function deleteRecord(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer'], 'work_date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $this->attendance->deleteRecord(User::query()->findOrFail($data['user_id']), $data['work_date'], $data['reason'], $request->user());

        return response()->json(['deleted' => true]);
    }

    // ------------------------------------------------------------- requests

    public function corrections(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $rows = AttendanceCorrection::query()->with(['user', 'reviewer'])
            ->when(in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->orderByRaw("status = 'pending' desc")->orderByDesc('id')->limit(200)->get();

        return response()->json(['corrections' => $rows->map(fn ($row) => $this->corrections->payload($row))->values()]);
    }

    public function approveCorrection(Request $request, AttendanceCorrection $correction): JsonResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        return response()->json(['correction' => $this->corrections->payload($this->corrections->approve($correction, $request->user(), $note, $request->boolean('overwrite')))]);
    }

    public function rejectCorrection(Request $request, AttendanceCorrection $correction): JsonResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']])['note'];

        return response()->json(['correction' => $this->corrections->payload($this->corrections->reject($correction, $request->user(), $note))]);
    }

    public function leave(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $rows = LeaveRequest::query()->with(['user', 'reviewer'])
            // "Waiting" also covers approved leave on which the person asks to work.
            ->when($status === 'pending', fn ($q) => $q->where(fn ($w) => $w->where('status', 'pending')->orWhereNotNull('work_date_requested')))
            ->when(in_array($status, ['approved', 'rejected', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->orderByRaw("status = 'pending' desc")->orderByDesc('start_date')->limit(200)->get();

        return response()->json(['requests' => $rows->map(fn ($row) => $this->leave->payload($row))->values()]);
    }

    public function approveLeave(Request $request, LeaveRequest $leave): JsonResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        return response()->json(['request' => $this->leave->payload($this->leave->approve($leave, $request->user(), $note))]);
    }

    public function rejectLeave(Request $request, LeaveRequest $leave): JsonResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']])['note'];

        return response()->json(['request' => $this->leave->payload($this->leave->reject($leave, $request->user(), $note))]);
    }

    public function cancelLeave(Request $request, LeaveRequest $leave): JsonResponse
    {
        return response()->json(['request' => $this->leave->payload($this->leave->cancel($leave, $request->user()))]);
    }

    public function decideWork(Request $request, LeaveRequest $leave, string $decision): JsonResponse
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);
        $note = $request->validate(['note' => $decision === 'reject' ? ['required', 'string', 'min:3', 'max:500'] : ['nullable', 'string', 'max:500']])['note'] ?? null;

        return response()->json(['request' => $this->leave->payload($this->leave->decideWork($leave, $request->user(), $decision === 'approve', $note))]);
    }

    /** Every employee's balance for a year, for the settings screen. */
    public function allowances(Request $request): JsonResponse
    {
        $year = (int) $request->query('year', CarbonImmutable::now()->year);

        return response()->json([
            'year' => $year,
            'types' => collect($this->leave->types())->map(fn ($meta, $key) => ['value' => $key, 'label' => $meta['label'], 'default' => $meta['days']])->values(),
            'employees' => $this->admin->employees()->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'balances' => $this->leave->balances($user, $year)])->values(),
        ]);
    }

    public function saveAllowance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('role', Role::Employee->value)],
            'year' => ['required', 'integer', 'between:2020,2100'],
            'type' => ['required', Rule::in(array_keys($this->leave->types()))],
            'days' => ['required', 'numeric', 'between:0,366'],
        ]);
        $key = ['user_id' => $data['user_id'], 'year' => $data['year'], 'type' => $data['type']];
        $before = LeaveAllowance::query()->where($key)->value('days');
        LeaveAllowance::query()->updateOrCreate($key, ['days' => $data['days']]);
        $this->audit($request, 'allowance_saved', 'Leave allowance of '.User::query()->find($data['user_id'])?->name." ({$data['type']} {$data['year']}): ".($before === null ? 'default' : (float) $before).' to '.(float) $data['days']);

        return response()->json(['saved' => true]);
    }

    // ---------------------------------------------------------- extra hours

    /** Overtime and day-off work, waiting first. */
    public function extra(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $rows = AttendanceRecord::query()->with('user')->where('extra_status', '!=', 'none')
            ->when(in_array($status, ['pending', 'approved', 'rejected'], true), fn ($q) => $q->where('extra_status', $status))
            ->orderByRaw("extra_status = 'pending' desc")->orderByDesc('work_date')->orderByDesc('id')->limit(200)->get();
        $reviewers = User::query()->whereIn('id', $rows->pluck('extra_reviewed_by')->filter())->pluck('name', 'id');

        return response()->json(['extra' => $rows->map(fn (AttendanceRecord $r): array => $this->extraPayload($r, $reviewers[$r->extra_reviewed_by] ?? null))->values()]);
    }

    public function decideExtra(Request $request, AttendanceRecord $record, string $decision): JsonResponse
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);
        $note = $request->validate(['note' => $decision === 'reject' ? ['required', 'string', 'min:3', 'max:500'] : ['nullable', 'string', 'max:500']])['note'] ?? null;
        $record = $this->attendance->decideExtra($record, $request->user(), $decision === 'approve', $note);

        return response()->json(['extra' => $this->extraPayload($record->load('user'), $request->user()->name)]);
    }

    /** @return array<string, mixed> */
    private function extraPayload(AttendanceRecord $record, ?string $reviewer): array
    {
        $policy = $this->attendance->policy($record->user);

        return [
            'id' => $record->id,
            'employee' => ['id' => $record->user_id, 'name' => $record->user?->name],
            'work_date' => $record->work_date->toDateString(),
            'kind' => $record->off_day_work ? 'day_off' : 'overtime',
            'extra_minutes' => $record->extraMinutes(),
            'worked_minutes' => $record->worked_minutes,
            'check_in_at' => $record->check_in_at?->toIso8601String(),
            'check_out_at' => $record->check_out_at?->toIso8601String(),
            'timezone' => $policy->timezone,
            'status' => $record->extra_status,
            'note' => $record->extra_note,
            'reviewed_by' => $reviewer,
        ];
    }

    // ------------------------------------------------------------- settings

    public function settings(): JsonResponse
    {
        return response()->json([
            'settings' => AttendanceSetting::current()->only(['timezone', 'workdays', 'start_time', 'end_time', 'expected_minutes', 'grace_minutes', 'half_day_minutes', 'break_allowed_minutes', 'overtime_enabled', 'overtime_threshold_minutes', 'auto_close_hours', 'reminders_enabled', 'checkin_reminder_minutes', 'checkout_reminder_minutes', 'correction_window_days']),
            'default_timezone' => config('app.timezone'),
            'holidays' => AttendanceHoliday::query()->orderBy('date')->get()->map(fn ($h) => ['id' => $h->id, 'date' => $h->date->toDateString(), 'name' => $h->name])->values(),
            'schedules' => AttendanceSchedule::query()->get()->map(fn ($s) => ['user_id' => $s->user_id, 'timezone' => $s->timezone, 'workdays' => $s->workdays, 'start_time' => $s->start_time, 'end_time' => $s->end_time, 'expected_minutes' => $s->expected_minutes, 'grace_minutes' => $s->grace_minutes])->values(),
            'employees' => $this->admin->employees()->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'profile_timezone' => $user->employeeProfile?->timezone])->values(),
        ]);
    }

    public function updateSettings(AttendanceSettingsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['workdays'] = array_values($data['workdays']);
        $setting = AttendanceSetting::current();
        $before = $setting->only(array_keys($data));
        // A change of working days starts today: earlier days keep being judged by the old ones.
        $sorted = fn (array $days): array => collect($days)->map(fn ($d) => (int) $d)->sort()->values()->all();
        $today = CarbonImmutable::now(AttendancePolicy::validTimezone($setting->timezone))->toDateString();
        $history = [];
        if ($sorted($data['workdays']) !== $sorted($setting->workdays) && $setting->workdays_since?->toDateString() !== $today) {
            $history = ['previous_workdays' => $setting->workdays, 'workdays_since' => $today];
        }
        $setting->update($data + $history);
        $changed = collect($data)->filter(fn ($value, $key) => $value != $before[$key])
            ->map(fn ($value, $key) => "{$key} ".json_encode($before[$key]).' to '.json_encode($value))->values();
        if ($changed->isNotEmpty()) {
            $this->audit($request, 'settings_saved', 'Rules changed: '.$changed->implode(', '));
        }

        return $this->settings();
    }

    public function saveHoliday(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'name' => ['required', 'string', 'max:120']]);
        MonthLock::assertOpen($data['date'], field: 'date');
        AttendanceHoliday::query()->updateOrCreate(['date' => $data['date']], ['name' => $data['name']]);
        $this->audit($request, 'holiday_saved', "Holiday {$data['date']} saved: {$data['name']}");

        return $this->settings();
    }

    public function deleteHoliday(Request $request, AttendanceHoliday $holiday): JsonResponse
    {
        MonthLock::assertOpen($holiday->date->toDateString(), field: 'date');
        $this->audit($request, 'holiday_deleted', "Holiday {$holiday->date->toDateString()} removed: {$holiday->name}");
        $holiday->delete();

        return $this->settings();
    }

    /** Set (or clear, when every field is empty) one employee's own shift. */
    public function saveSchedule(Request $request, User $employee): JsonResponse
    {
        abort_unless($employee->role === Role::Employee, 404);
        $data = $request->validate([
            'timezone' => ['nullable', 'string', 'timezone:all'],
            'workdays' => ['nullable', 'array', 'min:1', 'max:7'],
            'workdays.*' => ['integer', 'between:1,7', 'distinct'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'expected_minutes' => ['nullable', 'integer', 'between:60,960'],
            'grace_minutes' => ['nullable', 'integer', 'between:0,180'],
        ]);
        $values = array_filter($data, fn ($value) => $value !== null && $value !== []);
        $this->audit($request, 'shift_saved', "Shift of {$employee->name}: ".($values === [] ? 'back to the organisation shift' : json_encode($values)));
        if ($values === []) {
            // Only the shift is cleared: the person stays in their access-rule group.
            $own = AttendanceSchedule::query()->where('user_id', $employee->id)->first();
            if ($own?->policy_group_id !== null) {
                $own->forceFill(['timezone' => null, 'workdays' => null, 'start_time' => null, 'end_time' => null, 'expected_minutes' => null, 'grace_minutes' => null])->save();
            } else {
                $own?->delete();
            }
        } else {
            AttendanceSchedule::query()->updateOrCreate(['user_id' => $employee->id], [
                'timezone' => $data['timezone'] ?? null, 'workdays' => ! empty($data['workdays']) ? array_values($data['workdays']) : null,
                'start_time' => $data['start_time'] ?? null, 'end_time' => $data['end_time'] ?? null,
                'expected_minutes' => $data['expected_minutes'] ?? null, 'grace_minutes' => $data['grace_minutes'] ?? null,
            ]);
        }

        return $this->settings();
    }

    /** Changes to the rules go in the same log as access changes: who, what and when. */
    private function audit(Request $request, string $action, string $summary): void
    {
        DB::table('attendance_access_audits')->insert(['actor_id' => $request->user()->id, 'action' => $action, 'summary' => mb_substr($summary, 0, 300), 'created_at' => now()]);
    }

    // -------------------------------------------------------------- reports

    public function report(Request $request): JsonResponse|StreamedResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'user_id' => ['sometimes', 'integer'],
            'type' => ['sometimes', Rule::in(['summary', 'daily'])],
            'format' => ['sometimes', Rule::in(['json', 'csv'])],
        ]);
        abort_if(CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 186, 422, 'Choose a range of at most six months.');
        $daily = ($data['type'] ?? 'summary') === 'daily';
        $report = $this->admin->report($data['from'], $data['to'], $data['user_id'] ?? null, withDaily: $daily);

        if (($data['format'] ?? 'json') !== 'csv') {
            return response()->json(['from' => $data['from'], 'to' => $data['to'], 'rows' => $report['rows']]);
        }

        $filename = 'attendance-'.($daily ? 'daily' : 'summary')."-{$data['from']}-to-{$data['to']}.csv";

        return response()->streamDownload(function () use ($report, $daily): void {
            $out = fopen('php://output', 'w');
            $cell = fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value; // spreadsheet formulas are not run
            if ($daily) {
                fputcsv($out, ['Employee', 'Date', 'Status', 'Check in', 'Check out', 'Timezone', 'Working minutes', 'Break minutes', 'Late minutes', 'Overtime minutes', 'Tracked on tickets (minutes)', 'Adjusted', 'Note', 'Day off', 'Extra minutes', 'Extra approval']);
                foreach ($report['daily'] as $row) {
                    fputcsv($out, array_map($cell, [$row['employee'], $row['date'], $row['status'], $row['check_in'], $row['check_out'], $row['timezone'], $row['worked_minutes'], $row['break_minutes'], $row['late_minutes'], $row['overtime_minutes'], $row['tracked_minutes'], $row['adjusted'], $row['note'], $row['day_off'], $row['extra_minutes'], $row['extra_status']]));
                }
            } else {
                fputcsv($out, ['Employee', 'Email', 'Scheduled days', 'Present', 'On time', 'Late', 'Half day', 'Incomplete', 'Absent', 'On leave', 'Holidays', 'Working minutes', 'Break minutes', 'Overtime minutes', 'Tracked on tickets (minutes)', 'Expected minutes', 'Rejected punches', 'Normal minutes', 'Approved overtime minutes', 'Approved day-off minutes', 'Extra minutes waiting', 'Target minutes']);
                foreach ($report['rows'] as $row) {
                    fputcsv($out, array_map($cell, [$row['employee']['name'], $row['employee']['email'], $row['scheduled_days'], $row['present'], $row['on_time'], $row['late'], $row['half_day'], $row['incomplete'], $row['absent'], $row['on_leave'], $row['holidays'], $row['worked_minutes'], $row['break_minutes'], $row['overtime_minutes'], $row['tracked_minutes'], $row['expected_minutes'], $row['rejected_punches'], $row['normal_minutes'], $row['overtime_approved_minutes'], $row['day_off_approved_minutes'], $row['extra_pending_minutes'], $row['target_minutes']]));
                }
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
