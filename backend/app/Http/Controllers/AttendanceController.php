<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCorrectionRequest;
use App\Http\Requests\StoreLeaveRequest;
use App\Models\AttendanceCorrection;
use App\Models\LeaveRequest;
use App\Models\AttendanceDevice;
use App\Services\Attendance\AccessGuard;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\CorrectionService;
use App\Services\Attendance\LeaveService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The signed-in employee's own attendance. Everything is for `$request->user()` and nobody else. */
class AttendanceController extends Controller
{
    public function __construct(private AttendanceService $attendance, private CorrectionService $corrections, private LeaveService $leave, private AccessGuard $access) {}

    public function today(Request $request): JsonResponse
    {
        return response()->json($this->attendance->today($request->user()) + ['access' => $this->access->preview($request, $request->user())]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        return $this->punch($request, 'check_in', fn () => $this->attendance->checkIn($request->user()));
    }

    public function checkOut(Request $request): JsonResponse
    {
        return $this->punch($request, 'check_out', fn () => $this->attendance->checkOut($request->user(), $request->boolean('confirm_long_day')));
    }

    public function startBreak(Request $request): JsonResponse
    {
        return $this->punch($request, 'break_start', fn () => $this->attendance->startBreak($request->user()));
    }

    public function endBreak(Request $request): JsonResponse
    {
        return $this->punch($request, 'break_end', fn () => $this->attendance->endBreak($request->user()));
    }

    /**
     * Run a punch behind the access rules. The rules are judged first (and may refuse); the event is only written for a
     * real change, so a repeated tap or a retry never doubles it.
     */
    private function punch(Request $request, string $action, \Closure $do): JsonResponse
    {
        $decision = $this->access->evaluate($request, $request->user(), $action);
        // The punch and its access event are saved together or not at all.
        $result = DB::transaction(function () use ($do, $decision, $request): array {
            $result = $do();
            $this->access->confirm($decision);
            if (! ($result['repeated'] ?? false)) {
                $this->access->record($decision, $request);
            }

            return $result;
        });

        return response()->json($result + ['access' => $this->access->preview($request, $request->user())]);
    }

    /** The employee's own browsers, and the verdict for this connection. */
    public function devices(Request $request): JsonResponse
    {
        $token = $request->cookie(AccessGuard::COOKIE);
        $current = is_string($token) && $token !== '' ? hash('sha256', $token) : null;

        return response()->json([
            'devices' => AttendanceDevice::query()->where('user_id', $request->user()->id)->whereNull('revoked_at')->orderBy('first_seen_at')->get()
                ->map(fn (AttendanceDevice $d) => ['id' => $d->id, 'label' => $d->label, 'approved' => $d->approved_at !== null, 'first_seen_at' => $d->first_seen_at, 'last_seen_at' => $d->last_seen_at, 'current' => $current !== null && hash_equals($d->token_hash, $current)])->values(),
            'access' => $this->access->preview($request, $request->user()),
        ]);
    }

    public function removeDevice(Request $request, AttendanceDevice $device): JsonResponse
    {
        abort_unless($device->user_id === $request->user()->id, 403);
        // Kept but switched off: the history stays, and the next new browser needs an administrator's approval.
        $device->forceFill(['revoked_at' => $device->revoked_at ?? now()])->save();
        DB::table('attendance_access_audits')->insert(['actor_id' => $request->user()->id, 'action' => 'device_removed_by_employee', 'summary' => mb_substr("{$request->user()->name} removed {$device->label}", 0, 300), 'created_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** "I am working on a day of my approved leave": asks an administrator to take that day out of the leave. */
    public function workOnLeave(Request $request, LeaveRequest $leave): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['request' => $this->leave->payload($this->leave->askToWork($leave, $request->user(), $data['note']))]);
    }

    /** Days (with totals) for a range; defaults to this month and is limited to 93 days. */
    public function days(Request $request): JsonResponse
    {
        $user = $request->user();
        $policy = $this->attendance->policy($user);
        $today = CarbonImmutable::parse($policy->today());
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $data['from'] ?? $today->startOfMonth()->toDateString();
        $to = $data['to'] ?? $today->endOfMonth()->toDateString();
        abort_if(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 93, 422, 'Choose a range of at most three months.');

        $days = $this->attendance->days($user, $from, $to);

        return response()->json(['from' => $from, 'to' => $to, 'today' => $today->toDateString(), 'days' => $days, 'summary' => $this->attendance->summarize($days, $policy), 'schedule' => $policy->toArray()]);
    }

    public function corrections(Request $request): JsonResponse
    {
        return response()->json(['corrections' => AttendanceCorrection::query()->with('reviewer')->where('user_id', $request->user()->id)->orderByDesc('id')->limit(100)->get()
            ->map(fn ($row) => $this->corrections->payload($row))->values()]);
    }

    public function storeCorrection(StoreCorrectionRequest $request): JsonResponse
    {
        $correction = $this->corrections->request($request->user(), $request->validated());

        return response()->json(['correction' => $this->corrections->payload($correction)], 201);
    }

    public function cancelCorrection(Request $request, AttendanceCorrection $correction): JsonResponse
    {
        return response()->json(['correction' => $this->corrections->payload($this->corrections->cancel($correction, $request->user()))]);
    }

    public function leave(Request $request): JsonResponse
    {
        $user = $request->user();
        $year = (int) $request->query('year', CarbonImmutable::now($this->attendance->policy($user)->timezone)->year);

        return response()->json([
            'year' => $year,
            'balances' => $this->leave->balances($user, $year),
            'types' => collect($this->leave->types())->map(fn ($meta, $key) => ['value' => $key, 'label' => $meta['label']])->values(),
            'requests' => LeaveRequest::query()->with('reviewer')->where('user_id', $user->id)->orderByDesc('start_date')->limit(100)->get()->map(fn ($row) => $this->leave->payload($row))->values(),
        ]);
    }

    public function storeLeave(StoreLeaveRequest $request): JsonResponse
    {
        return response()->json(['request' => $this->leave->payload($this->leave->request($request->user(), $request->validated()))], 201);
    }

    public function cancelLeave(Request $request, LeaveRequest $leave): JsonResponse
    {
        return response()->json(['request' => $this->leave->payload($this->leave->cancel($leave, $request->user()))]);
    }
}
