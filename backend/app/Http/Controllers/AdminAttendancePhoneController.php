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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Administrators approve and switch off phones, and excuse people who have no suitable one. */
class AdminAttendancePhoneController extends Controller
{
    public function __construct(private AttendanceNotifier $notifier) {}

    public function index(): JsonResponse
    {
        $today = AttendancePolicy::teamToday();
        $phones = AttendancePhone::query()->with('user:id,name')->orderByRaw('revoked_at is not null, approved_at is not null')->orderByDesc('id')->limit(500)->get();
        $exemptions = AttendancePhoneExemption::query()->with('user:id,name')->active($today)->orderByDesc('id')->get();
        $covered = $phones->filter(fn (AttendancePhone $p) => $p->state() === 'approved')->pluck('user_id')->merge($exemptions->pluck('user_id'))->unique();
        $employees = User::query()->where('role', Role::Employee->value)->where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return response()->json([
            'phones' => $phones->map(fn (AttendancePhone $p) => [
                'id' => $p->id, 'label' => $p->label, 'state' => $p->state(), 'synced' => $p->backed_up, 'employee' => ['id' => $p->user->id, 'name' => $p->user->name],
                'added_at' => $p->created_at, 'last_used_at' => $p->last_used_at, 'revoke_reason' => $p->revoke_reason,
            ])->values(),
            'exemptions' => $exemptions->map(fn (AttendancePhoneExemption $e) => [
                'id' => $e->id, 'employee' => ['id' => $e->user->id, 'name' => $e->user->name], 'reason' => $e->reason, 'ends_on' => $e->ends_on?->toDateString(),
            ])->values(),
            'employees' => $employees,
            // Who could not confirm a punch today: neither an approved phone nor an exemption.
            'without' => $employees->whereNotIn('id', $covered->all())->values(),
        ]);
    }

    public function approve(Request $request, AttendancePhone $phone): JsonResponse
    {
        if ($phone->revoked_at !== null) {
            throw ValidationException::withMessages(['phone' => ['This phone was switched off. The employee has to set it up again.']]);
        }
        if ($phone->approved_at === null) {
            DB::transaction(function () use ($request, $phone): void {
                // One phone per person: the new one replaces whatever was approved before.
                AttendancePhone::query()->where('user_id', $phone->user_id)->where('id', '!=', $phone->id)->usable()
                    ->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => 'Replaced by a new phone']);
                $phone->forceFill(['approved_at' => now(), 'approved_by' => $request->user()->id])->save();
            });
            $this->audit($request, 'phone_approved', "Approved {$phone->label} for {$phone->user->name}");
            // With the rule still off nothing asks for the phone, so the message must not say it does.
            $on = AttendanceSetting::current()->access_enabled && AttendancePolicyGroup::forUser($phone->user)->phone_mode !== 'off';
            $this->notifier->employee($phone->user, 'phone_approved', 'Your phone is approved', $on
                ? "You can now confirm attendance with {$phone->label}."
                : "{$phone->label} is ready. Check-in does not ask for it yet: that starts when an administrator switches the phone check on.");
        }

        return response()->json(['ok' => true]);
    }

    public function revoke(Request $request, AttendancePhone $phone): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        if ($phone->revoked_at === null) {
            $phone->forceFill(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => $data['reason']])->save();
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
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today],
        ]);
        $employee = User::query()->findOrFail($data['user_id']);
        DB::transaction(function () use ($request, $data): void {
            AttendancePhoneExemption::query()->where('user_id', $data['user_id'])->whereNull('ended_at')->update(['ended_at' => now(), 'ended_by' => $request->user()->id]);
            AttendancePhoneExemption::query()->create(['user_id' => $data['user_id'], 'reason' => $data['reason'], 'ends_on' => $data['ends_on'] ?? null, 'granted_by' => $request->user()->id]);
        });
        $until = isset($data['ends_on']) ? " until {$data['ends_on']}" : '';
        $this->audit($request, 'phone_exempted', "Excused {$employee->name} from the phone check{$until}: {$data['reason']}");
        $this->notifier->employee($employee, 'phone_exempted', 'You are excused from the phone check', "Your attendance is accepted without it{$until}.");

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
