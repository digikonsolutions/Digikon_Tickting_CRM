<?php

namespace App\Http\Controllers;

use App\Models\AttendanceEvent;
use App\Models\AttendancePhone;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceSetting;
use App\Models\User;
use App\Services\Attendance\AccessGuard;
use App\Services\Attendance\AttendanceNotifier;
use App\Services\Attendance\PhoneVerifier;
use App\Services\Attendance\WorkSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The signed-in employee's own work computer: register it with its own unlock (Windows Hello, Touch ID or its PIN), report it
 * lost, and verify it to start the work session. Registration must happen on the computer itself and a phone or tablet is
 * refused, so a phone cannot stand in for a laptop. An administrator approves each computer before it counts.
 */
class AttendanceComputerController extends Controller
{
    private const ADMIN_URL = '/admin/attendance/access?tab=phones';

    private const KIND = 'computer';

    public function __construct(private PhoneVerifier $verifier, private AttendanceNotifier $notifier, private WorkSessions $sessions) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $exemption = $this->verifier->exemption($user, self::KIND);

        return response()->json([
            'mode' => $this->mode($user),
            'status' => $this->verifier->status($user, self::KIND),
            'session' => $this->sessions->current($user, $request) !== null,
            'exemption' => $exemption ? ['reason' => $exemption->reason, 'ends_on' => $exemption->ends_on?->toDateString()] : null,
            'limit' => (int) AttendancePolicyGroup::forUser($user)->computer_limit,
            'computers' => AttendancePhone::query()->where('user_id', $user->id)->ofKind(self::KIND)->whereNull('revoked_at')->orderByDesc('id')->get()
                ->map(fn (AttendancePhone $c) => $this->payload($c))->values(),
        ]);
    }

    /** Asks for the password again, so an unattended signed-in screen cannot add a computer. */
    public function options(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:128']]);
        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => ['That password is not correct.']]);
        }
        $this->refuseMobile($request);
        $this->verifier->ensureCanRegister($request->user(), self::KIND);

        return response()->json($this->verifier->registrationOptions($request->user(), self::KIND));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge_id' => ['required', 'integer'], 'credential' => ['required', 'array']]);
        $this->refuseMobile($request);
        $user = $request->user();
        $this->verifier->ensureCanRegister($user, self::KIND);
        $computer =$this->verifier->register($user, (int) $data['challenge_id'], $data['credential'], AccessGuard::label((string) $request->userAgent()), self::KIND);
        $this->audit($request, 'computer_added', "{$user->name} set up {$computer->label}; waiting for approval");
        $this->notifier->employee($user, 'computer_added', 'A work computer was added to your account', "{$computer->label} is waiting for approval. If this was not you, change your password and tell an administrator.");
        $this->notifier->admins('computer_waiting', 'A work computer is waiting for approval', "{$user->name} set up {$computer->label}. Check it is really them, then approve it.", self::ADMIN_URL);

        return response()->json(['computer' => $this->payload($computer)], 201);
    }

    public function lost(Request $request, AttendancePhone $computer): JsonResponse
    {
        abort_unless($computer->user_id === $request->user()->id && $computer->kind === self::KIND, 404);
        if ($computer->revoked_at === null) {
            $computer->forceFill(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => 'Removed by the employee'])->save();
            $this->sessions->end($request->user());
            $this->audit($request, 'computer_lost', "{$request->user()->name} removed {$computer->label}");
            $this->notifier->admins('computer_lost', 'A work computer was removed', "{$request->user()->name} switched off {$computer->label}.", self::ADMIN_URL);
        }

        return response()->json(['ok' => true]);
    }

    /** What the page needs before a punch or a work session: nothing, or a challenge for the person's approved computer. */
    public function challenge(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['check_in', 'check_out', 'break_start', 'break_end', 'work_session'])]]);
        $user = $request->user();
        $group = AttendancePolicyGroup::forUser($user);
        $mode = $this->mode($user);
        $checked = $data['action'] === 'work_session' || $group->checks($data['action']);
        if ($mode === 'off' || ! $checked || $this->verifier->exemption($user, self::KIND) !== null) {
            return response()->json(['needed' => false]);
        }
        $step = $this->verifier->punchOptions($user, $data['action'], self::KIND);

        // Without an approved computer the punch itself answers, according to the rule.
        return response()->json($step === null ? ['needed' => false] : ['needed' => true, 'mode' => $mode] + $step);
    }

    /** Verifies the work computer on its own (for example when checked in earlier) and starts the session for this browser. */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge_id' => ['required', 'integer'], 'credential' => ['required', 'array']]);
        $this->refuseMobile($request);
        $user = $request->user();
        $verified =$this->verifier->verify($user, 'work_session', ['challenge_id' => $data['challenge_id'], 'credential' => $data['credential']], self::KIND);
        if ($verified === null) {
            throw ValidationException::withMessages(['computer' => ['The work computer confirmation did not work or took too long. Try again on your registered computer.']]);
        }
        DB::transaction(function () use ($user, $verified, $request): void {
            $this->verifier->consume($verified);
            $this->sessions->start($user, $verified['phone'], $request);
            AttendanceEvent::query()->create([
                'user_id' => $user->id, 'group_id' => AttendancePolicyGroup::forUser($user)->id, 'action' => 'verify_computer', 'outcome' => 'accepted', 'ip' => AccessGuard::clientIp($request),
                'computer_verification' => 'verified', 'computer_id' => $verified['phone']->id,
            ]);
        });

        return response()->json(['session' => true]);
    }

    private function mode(User $user): string
    {
        return AttendanceSetting::current()->access_enabled ? (string) AttendancePolicyGroup::forUser($user)->computer_mode : 'off';
    }

    /** A phone or tablet cannot be registered as a work computer. */
    private function refuseMobile(Request $request): void
    {
        if (preg_match('/Android|iPhone|iPad|Mobile/i', (string) $request->userAgent()) === 1) {
            throw ValidationException::withMessages(['computer' => ['Register your work computer from the computer itself, not from a phone or tablet.']]);
        }
    }

    /** @return array<string, mixed> */
    private function payload(AttendancePhone $c): array
    {
        return ['id' => $c->id, 'label' => $c->label, 'state' => $c->state(), 'added_at' => $c->created_at, 'approved_at' => $c->approved_at, 'last_used_at' => $c->last_used_at];
    }

    private function audit(Request $request, string $action, string $summary): void
    {
        DB::table('attendance_access_audits')->insert(['actor_id' => $request->user()->id, 'action' => $action, 'summary' => mb_substr($summary, 0, 300), 'created_at' => now()]);
    }
}
