<?php

namespace App\Http\Controllers;

use App\Models\AttendancePhone;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceSetting;
use App\Services\Attendance\AccessGuard;
use App\Services\Attendance\AttendanceNotifier;
use App\Services\Attendance\PhoneVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The signed-in employee's own phones: set one up, report it lost, and ask for a punch's one-time challenge. */
class AttendancePhoneController extends Controller
{
    private const ADMIN_URL = '/admin/attendance/access?tab=phones';

    public function __construct(private PhoneVerifier $phones, private AttendanceNotifier $notifier) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $exemption = $this->phones->exemption($user);

        return response()->json([
            'mode' => $this->mode($user),
            'status' => $this->phones->status($user),
            'phones_only' => (bool) config('attendance.passkey.phones_only'),
            'exemption' => $exemption ? ['reason' => $exemption->reason, 'ends_on' => $exemption->ends_on?->toDateString()] : null,
            'phones' => AttendancePhone::query()->where('user_id', $user->id)->ofKind('phone')->whereNull('revoked_at')->orderByDesc('id')->get()
                ->map(fn (AttendancePhone $p) => $this->payload($p))->values(),
        ]);
    }

    /** Asks for the password again, so an unattended signed-in screen cannot add someone's own phone. */
    public function options(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:128']]);
        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => ['That password is not correct.']]);
        }

        $this->requirePhone($request);
        $this->phones->ensureCanRegister($request->user(), 'phone');

        return response()->json($this->phones->registrationOptions($request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge_id' => ['required', 'integer'], 'credential' => ['required', 'array']]);
        $agent = (string) $request->userAgent();
        $this->requirePhone($request);
        $user = $request->user();
        $this->phones->ensureCanRegister($user, 'phone');
        $phone =$this->phones->register($user, (int) $data['challenge_id'], $data['credential'], AccessGuard::label($agent));
        $this->audit($request, 'phone_added', "{$user->name} set up {$phone->label}; waiting for approval");
        $this->notifier->employee($user, 'phone_added', 'A phone was added to your account', "{$phone->label} is waiting for approval. If this was not you, change your password and tell an administrator.");
        $this->notifier->admins('phone_waiting', 'A phone is waiting for approval', "{$user->name} set up {$phone->label}. Check it is really them, then approve it.", self::ADMIN_URL);

        return response()->json(['phone' => $this->payload($phone)], 201);
    }

    public function lost(Request $request, AttendancePhone $phone): JsonResponse
    {
        abort_unless($phone->user_id === $request->user()->id && $phone->kind === 'phone', 404);
        if ($phone->revoked_at === null) {
            $phone->forceFill(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => 'Reported lost by the employee'])->save();
            $this->audit($request, 'phone_lost', "{$request->user()->name} reported {$phone->label} lost");
            $this->notifier->admins('phone_lost', 'A phone was reported lost', "{$request->user()->name} switched off {$phone->label}.", self::ADMIN_URL);
        }

        return response()->json(['ok' => true]);
    }

    /** What the page needs before a punch: nothing, or a challenge for the person's approved phone. */
    public function challenge(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['check_in', 'check_out', 'break_start', 'break_end'])]]);
        $user = $request->user();
        $group = AttendancePolicyGroup::forUser($user);
        $mode = $this->mode($user);
        if ($mode === 'off' || ! $group->checks($data['action']) || $this->phones->exemption($user) !== null) {
            return response()->json(['needed' => false]);
        }
        $step = $this->phones->punchOptions($user, $data['action']);

        // Without an approved phone the punch itself answers, according to the rule.
        return response()->json($step === null ? ['needed' => false] : ['needed' => true, 'mode' => $mode] + $step);
    }

    /** A phone is set up from the phone itself, never from a computer. */
    private function requirePhone(Request $request): void
    {
        if (config('attendance.passkey.phones_only') && ! preg_match('/Android|iPhone|iPad/', (string) $request->userAgent())) {
            throw ValidationException::withMessages(['phone' => ['Set up your phone from the phone itself: open this page in its browser.']]);
        }
    }

    private function mode(\App\Models\User $user): string
    {
        return AttendanceSetting::current()->access_enabled ? AttendancePolicyGroup::forUser($user)->phone_mode : 'off';
    }

    /** @return array<string, mixed> */
    private function payload(AttendancePhone $p): array
    {
        return ['id' => $p->id, 'label' => $p->label, 'state' => $p->state(), 'synced' => $p->backed_up, 'added_at' => $p->created_at, 'approved_at' => $p->approved_at, 'last_used_at' => $p->last_used_at];
    }

    private function audit(Request $request, string $action, string $summary): void
    {
        DB::table('attendance_access_audits')->insert(['actor_id' => $request->user()->id, 'action' => $action, 'summary' => mb_substr($summary, 0, 300), 'created_at' => now()]);
    }
}
