<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AttendancePhone;
use App\Models\AttendancePhoneExemption;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceNotifier;
use App\Services\Attendance\AttendancePolicy;
use App\Services\Attendance\WorkSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Administrators approve and switch off phones, and excuse people who have no suitable one. */
class AdminAttendancePhoneController extends Controller
{
    public function __construct(private AttendanceNotifier $notifier, private WorkSessions $sessions) {}

    public function index(): JsonResponse
    {
        $today = AttendancePolicy::teamToday();
        $phones = AttendancePhone::query()->with('user:id,name')->orderByRaw('revoked_at is not null, approved_at is not null')->orderByDesc('id')->limit(500)->get();
        $exemptions = AttendancePhoneExemption::query()->with('user:id,name')->active($today)->orderByDesc('id')->get();
        $cover = fn (string $kind) => $phones->filter(fn (AttendancePhone $p) => $p->kind === $kind && $p->state() === 'approved')->pluck('user_id')->merge($exemptions->where('kind', $kind)->pluck('user_id'))->unique();
        $employees = User::query()->where('role', Role::Employee->value)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return response()->json([
            'phones' => $phones->map(fn (AttendancePhone $p) => [
                'id' => $p->id, 'kind' => $p->kind, 'label' => $p->label, 'state' => $p->state(), 'synced' => $p->backed_up, 'employee' => ['id' => $p->user->id, 'name' => $p->user->name],
                'added_at' => $p->created_at, 'last_used_at' => $p->last_used_at, 'revoke_reason' => $p->revoke_reason,
            ])->values(),
            'exemptions' => $exemptions->map(fn (AttendancePhoneExemption $e) => [
                'id' => $e->id, 'kind' => $e->kind, 'employee' => ['id' => $e->user->id, 'name' => $e->user->name], 'reason' => $e->reason, 'ends_on' => $e->ends_on?->toDateString(),
            ])->values(),
            'employees' => $employees,
            // Who could not confirm a punch today: neither an approved phone nor an exemption.
            'without' => $employees->whereNotIn('id', $cover('phone')->all())->values(),
            // The same for work computers.
            'without_computer' => $employees->whereNotIn('id', $cover('computer')->all())->values(),
        ]);
    }

    public function approve(Request $request, AttendancePhone $phone): JsonResponse
    {
        if ($phone->revoked_at !== null) {
            throw ValidationException::withMessages(['phone' => ['This '.($phone->kind === 'computer' ? 'computer' : 'phone').' was switched off. The employee has to set it up again.']]);
        }
        // Nobody approves their own device, whatever their role: another administrator must.
        if ($phone->user_id === $request->user()->id) {
            throw ValidationException::withMessages(['phone' => ['You cannot approve your own device. Ask another administrator.']]);
        }
        if ($phone->approved_at === null) {
            $limit = $phone->kind === 'computer' ? max(1, (int) AttendancePolicyGroup::forUser($phone->user)->computer_limit) : 1;
            $usable = AttendancePhone::query()->where('user_id', $phone->user_id)->ofKind($phone->kind)->where('id', '!=', $phone->id)->usable()->count();
            if ($phone->kind === 'computer' && $limit > 1 && $usable >= $limit) {
                throw ValidationException::withMessages(['phone' => ["This employee already has {$usable} approved work computers, which is the limit. Switch one off first."]]);
            }
            DB::transaction(function () use ($request, $phone, $limit): void {
                // One phone per person (and one computer unless the group allows more): the new one replaces whatever was approved before.
                if ($limit === 1) {
                    AttendancePhone::query()->where('user_id', $phone->user_id)->ofKind($phone->kind)->where('id', '!=', $phone->id)->usable()
                        ->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => 'Replaced by a new '.$phone->kind]);
                    if ($phone->kind === 'computer') {
                        $this->sessions->end($phone->user);
                    }
                }
                $phone->forceFill(['approved_at' => now(), 'approved_by' => $request->user()->id])->save();
            });
            $computer = $phone->kind === 'computer';
            $this->audit($request, $computer ? 'computer_approved' : 'phone_approved', "Approved {$phone->label} for {$phone->user->name}");
            // With the rule still off nothing asks for it, so the message must not say it does.
            $group = AttendancePolicyGroup::forUser($phone->user);
            $on = AttendanceSetting::current()->access_enabled && ($computer ? $group->computer_mode : $group->phone_mode) !== 'off';
            $noun = $computer ? 'work computer' : 'phone';
            $this->notifier->employee($phone->user, $computer ? 'computer_approved' : 'phone_approved', "Your {$noun} is approved", $on
                ? ($computer ? "Check in on {$phone->label} to start work from it." : "You can now confirm attendance with {$phone->label}.")
                : "{$phone->label} is ready. Check-in does not ask for it yet: that starts when an administrator switches the {$noun} check on.");
        }

        return response()->json(['ok' => true]);
    }

    public function revoke(Request $request, AttendancePhone $phone): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        if ($phone->revoked_at === null) {
            $phone->forceFill(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => $data['reason']])->save();
            if ($phone->kind === 'computer') {
                $this->sessions->end($phone->user);
            }
            $this->audit($request, 'phone_revoked', "Switched off {$phone->label} for {$phone->user->name}: {$data['reason']}");
            $this->notifier->employee($phone->user, 'phone_revoked', 'Your attendance phone was switched off', "{$phone->label}: {$data['reason']}");
        }

        return response()->json(['ok' => true]);
    }

    public function exempt(Request $request): JsonResponse
    {
        $today = AttendancePolicy::teamToday();
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('role', Role::Employee->value)],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'kind' => ['sometimes', Rule::in(['phone', 'computer'])],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today],
        ]);
        $employee = User::query()->findOrFail($data['user_id']);
        $kind = $data['kind'] ?? 'phone';
        DB::transaction(function () use ($request, $data, $kind): void {
            AttendancePhoneExemption::query()->where('user_id', $data['user_id'])->where('kind', $kind)->whereNull('ended_at')->update(['ended_at' => now(), 'ended_by' => $request->user()->id]);
            AttendancePhoneExemption::query()->create(['user_id' => $data['user_id'], 'kind' => $kind, 'reason' => $data['reason'], 'ends_on' => $data['ends_on'] ?? null, 'granted_by' => $request->user()->id]);
        });
        $until = isset($data['ends_on']) ? " until {$data['ends_on']}" : '';
        $what = $kind === 'computer' ? 'work computer' : 'phone';
        $this->audit($request, 'phone_exempted', "Excused {$employee->name} from the {$what} check{$until}: {$data['reason']}");
        $this->notifier->employee($employee, 'phone_exempted', "You are excused from the {$what} check", "Your attendance is accepted without it{$until}.");

        return response()->json(['ok' => true], 201);
    }

    public function endExemption(Request $request, AttendancePhoneExemption $exemption): JsonResponse
    {
        if ($exemption->ended_at === null) {
            $exemption->forceFill(['ended_at' => now(), 'ended_by' => $request->user()->id])->save();
            $this->audit($request, 'phone_exemption_ended', "Ended the phone check exemption of {$exemption->user->name}");
            $this->notifier->employee($exemption->user, 'phone_exemption_ended', 'The phone check applies to you again', 'Set up your phone on the attendance page if you have not.');
        }

        return response()->json(['ok' => true]);
    }

    private function audit(Request $request, string $action, string $summary): void
    {
        DB::table('attendance_access_audits')->insert(['actor_id' => $request->user()->id, 'action' => $action, 'summary' => mb_substr($summary, 0, 300), 'created_at' => now()]);
    }
}
