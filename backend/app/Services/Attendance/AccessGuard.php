<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The access rules around a punch: which network it came from, which browser (device) it came from, and whether the
 * employee's approved phone confirmed it, judged by their policy group. Only the IP address, a cookie token and the
 * phone's signature are used: no location, camera or biometrics.
 *
 * Modes per rule: off (nothing), flag (accept and mark for review), reason (ask why, then accept and mark), block (refuse).
 * `evaluate` runs before the punch and throws when it must be refused; `record` writes the event after a real (non-repeated) punch.
 */
class AccessGuard
{
    public const COOKIE = 'att_device';

    private const NETWORK_MESSAGE = 'You are not on an approved network. Connect to the office network, or request a correction if you worked elsewhere.';

    private const DEVICE_MESSAGE = 'This device is not approved yet. Ask your team lead or an administrator to approve it, or request a correction.';

    public function __construct(private PhoneVerifier $phones, private WorkSessions $sessions) {}

    public static function clientIp(Request $request): ?string
    {
        $ip = $request->ip();
        if ($ip !== null && str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7); // an IPv4 address that arrived wrapped in IPv6
        }

        return $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    public static function networkStatus(AttendancePolicyGroup $group, ?string $ip): string
    {
        $cidrs = $group->networks()->pluck('cidr')->all();
        if ($cidrs === []) {
            return 'exempt'; // nothing configured: never lock people out
        }
        if ($ip === null) {
            return 'unknown';
        }

        return IpUtils::checkIp($ip, $cidrs) ? 'inside' : 'outside';
    }

    /**
     * Judge a punch. Returns the decision to hand to `record`; throws a 422 when the punch must not go ahead.
     *
     * @return array<string, mixed>
     */
    public function evaluate(Request $request, User $user, string $action): array
    {
        $group = AttendancePolicyGroup::forUser($user);
        $enabled = AttendanceSetting::current()->access_enabled;
        $enforced = $enabled && $group->checks($action);
        $ip = self::clientIp($request);
        $reason = $this->clean($request->input('reason'));
        $dayNote = $this->clean($request->input('day_note'));

        $network = self::networkStatus($group, $ip);
        $device = null;
        $deviceStatus = 'exempt';
        $newToken = null;
        if ($enforced && $group->device_mode !== 'off') {
            [$device, $deviceStatus, $newToken] = $this->resolveDevice($request, $user, $group);
        }

        // Which rules were broken, and how hard each one bites.
        $broken = [];
        if ($enforced && $group->network_mode !== 'off' && in_array($network, ['outside', 'unknown'], true)) {
            $broken[] = [$group->network_mode, self::NETWORK_MESSAGE];
        }
        if ($enforced && in_array($deviceStatus, ['unregistered', 'revoked'], true)) {
            $broken[] = [$group->device_mode, self::DEVICE_MESSAGE];
        }

        // The phone check: confirmed with an approved phone, excused by an administrator, or neither.
        $verification = null;
        $verified = null;
        if ($enforced && $group->phone_mode !== 'off') {
            if ($this->phones->exemption($user) !== null) {
                $verification = 'exempt';
            } else {
                $proof = $request->input('phone');
                $verified = is_array($proof) ? $this->phones->verify($user, $action, $proof) : null;
                $verification = $verified !== null ? 'verified' : 'unverified';
                if ($verified === null) {
                    $broken[] = [$group->phone_mode, $this->phoneMessage($user, is_array($proof))];
                }
            }
        }

        // The work-computer check: confirmed by the registered computer's own unlock, excused by an administrator, or neither.
        $computerVerification = null;
        $computerVerified = null;
        if ($enforced && ($group->computer_mode ?? 'off') !== 'off') {
            if ($this->phones->exemption($user, 'computer') !== null) {
                $computerVerification = 'exempt';
            } else {
                $proof = $request->input('computer');
                $computerVerified = is_array($proof) ? $this->phones->verify($user, $action, $proof, 'computer') : null;
                $computerVerification = $computerVerified !== null ? 'verified' : 'unverified';
                if ($computerVerified === null) {
                    $broken[] = [$group->computer_mode, $this->computerMessage($user, is_array($proof))];
                }
            }
        }

        $decision = [
            'user_id' => $user->id, 'group_id' => $group->id, 'device_id' => $device?->id, 'action' => $action, 'ip' => $ip,
            'network_status' => $network, 'device_status' => $deviceStatus, 'reason' => $reason, 'day_note' => $dayNote,
            'review' => $broken !== [] || $deviceStatus === 'new' || $verification === 'exempt' || $computerVerification === 'exempt',
            'computer_verification' => $computerVerification, 'computer_id' => $computerVerified['phone']->id ?? null, 'computer_proof' => $computerVerified,
            'verification' => $verification, 'phone_id' => $verified['phone']->id ?? null, 'attachment' => $verified['attachment'] ?? null,
            'phone_proof' => $verified,
        ];
        if ($newToken !== null) {
            Cookie::queue(Cookie::make(self::COOKIE, $newToken, 60 * 24 * 730, '/', null, null, true, false, 'lax'));
        }

        foreach ($broken as [$mode, $message]) {
            if ($mode === 'block') {
                $this->log($decision, 'blocked');
                throw ValidationException::withMessages(['access' => [$message]]);
            }
        }
        // A check-out that already happened (a retry) changes nothing, so nothing more is asked for it.
        $repeat = $action === 'check_out' && ! AttendanceRecord::query()->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->exists();
        foreach ($broken as [$mode]) {
            if ($mode === 'reason' && $reason === null && ! $repeat) {
                throw ValidationException::withMessages(['reason' => ['Tell us briefly why you are punching from here.']]);
            }
        }
        if ($action === 'check_out' && ! $repeat && $enabled && $group->require_day_note && $dayNote === null) {
            throw ValidationException::withMessages(['day_note' => ['Add a short end-of-day note: what you finished and anything blocked.']]);
        }

        return $decision;
    }

    /**
     * Uses up the phone confirmation behind a punch, so it can never count twice. Call inside the punch's transaction.
     *
     * @param  array<string, mixed>  $decision
     */
    public function confirm(array $decision): void
    {
        if (($decision['phone_proof'] ?? null) !== null) {
            $this->phones->consume($decision['phone_proof']);
        }
        if (($decision['computer_proof'] ?? null) !== null) {
            $this->phones->consume($decision['computer_proof']);
        }
    }

    /** @param array<string, mixed> $decision */
    public function record(array $decision, ?Request $request = null): void
    {
        $this->log($decision, 'accepted');
        $user = User::query()->find($decision['user_id']);
        if ($user === null) {
            return;
        }
        // A check-in confirmed by the work computer starts the session that lets work be started from this browser; a
        // check-out ends it.
        if ($decision['action'] === 'check_in' && ($decision['computer_proof'] ?? null) !== null && $request !== null) {
            $this->sessions->start($user, $decision['computer_proof']['phone'], $request);
        }
        if ($decision['action'] === 'check_out') {
            $this->sessions->end($user);
        }
    }

    /** Why the work-computer check was not met, and what to do about it. */
    private function computerMessage(User $user, bool $answered): string
    {
        return match ($this->phones->status($user, 'computer')) {
            'none' => 'Register your work computer first (Attendance, My work computer), or ask an administrator.',
            'pending' => 'Your work computer is waiting for an administrator to approve it.',
            default => $answered
                ? 'The work computer confirmation did not work or took too long. Try again on your registered computer.'
                : 'Confirm with your registered work computer to continue. This must be done on that computer.',
        };
    }

    /** Why the phone check was not met, and what to do about it. */
    private function phoneMessage(User $user, bool $answered): string
    {
        return match ($this->phones->status($user)) {
            'none' => 'Set up your phone for attendance (Attendance, My phone), or ask an administrator.',
            'pending' => 'Your phone is waiting for an administrator to approve it.',
            default => $answered
                ? 'The phone confirmation did not work or took too long. Try again.'
                : 'Confirm with your approved phone to continue.',
        };
    }

    /**
     * What the employee would see right now, without registering anything.
     *
     * @return array<string, mixed>
     */
    public function preview(Request $request, User $user): array
    {
        $group = AttendancePolicyGroup::forUser($user);
        $enabled = AttendanceSetting::current()->access_enabled;
        $network = self::networkStatus($group, self::clientIp($request));
        $token = $request->cookie(self::COOKIE);
        $device = is_string($token) && $token !== '' ? AttendanceDevice::query()->where('user_id', $user->id)->where('token_hash', hash('sha256', $token))->first() : null;
        $deviceStatus = match (true) {
            $group->device_mode === 'off' || ! $enabled => 'exempt',
            $device === null => 'unregistered',
            $device->revoked_at !== null => 'revoked',
            $device->approved_at === null => 'unregistered',
            default => 'known',
        };

        return [
            'enabled' => $enabled,
            'group' => $group->name,
            'network' => ['mode' => $enabled ? $group->network_mode : 'off', 'status' => $network],
            'device' => ['mode' => $enabled ? $group->device_mode : 'off', 'status' => $deviceStatus],
            'computer' => ['mode' => $enabled ? ($group->computer_mode ?? 'off') : 'off', 'status' => $this->phones->status($user, 'computer'), 'session' => $this->sessions->current($user, $request) !== null],
            'phone' => [
                'mode' => $enabled ? ($group->phone_mode ?? 'off') : 'off', 'status' => $this->phones->status($user),
                'actions' => $group->checked_actions ?? AttendancePolicyGroup::DEFAULT_ACTIONS,
            ],
            'require_day_note' => $enabled && $group->require_day_note,
        ];
    }

    /** @return array{0: ?AttendanceDevice, 1: string, 2: ?string} the device, its status and a new cookie token to set */
    private function resolveDevice(Request $request, User $user, AttendancePolicyGroup $group): array
    {
        $token = $request->cookie(self::COOKIE);
        $device = is_string($token) && $token !== '' ? AttendanceDevice::query()->where('user_id', $user->id)->where('token_hash', hash('sha256', $token))->first() : null;

        if ($device !== null) {
            $device->forceFill(['last_seen_at' => now()])->save();

            return [$device, match (true) {
                $device->revoked_at !== null => 'revoked',
                $device->approved_at === null => 'unregistered',
                default => 'known',
            }, null];
        }

        if (is_string($token) && $token !== '' && ($other = AttendanceDevice::query()->with('user')->where('token_hash', hash('sha256', $token))->where('user_id', '!=', $user->id)->first())) {
            DB::table('attendance_access_audits')->insert(['actor_id' => $user->id, 'action' => 'shared_browser', 'summary' => mb_substr("{$user->name} and {$other->user?->name}", 0, 300), 'created_at' => now()]);
        }
        $active = AttendanceDevice::query()->where('user_id', $user->id)->whereNotNull('approved_at')->whereNull('revoked_at')->count();
        // Once a browser has been revoked or removed, a replacement waits for an administrator: otherwise clearing the
        // cookies (or removing a device) would quietly open the door again.
        $replaced = AttendanceDevice::query()->where('user_id', $user->id)->whereNotNull('revoked_at')->exists();
        $fresh = Str::random(48);
        $within = ! $replaced && $active < max(1, (int) $group->device_limit);
        $label = self::label((string) $request->userAgent());
        // One waiting entry per kind of browser: repeated refused tries reuse it instead of piling up new ones.
        $waiting = $within ? null : AttendanceDevice::query()->where('user_id', $user->id)->where('label', $label)->whereNull('approved_at')->whereNull('revoked_at')->first();
        if ($waiting !== null) {
            $waiting->forceFill(['token_hash' => hash('sha256', $fresh), 'last_seen_at' => now()])->save();

            return [$waiting, 'unregistered', $fresh];
        }
        $device = AttendanceDevice::query()->create([
            'user_id' => $user->id, 'token_hash' => hash('sha256', $fresh), 'label' => $label,
            'approved_at' => $within ? now() : null, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        // The first device is trusted as it is. Further ones within the limit are accepted but shown for review once.
        return [$device, $within ? ($active === 0 ? 'known' : 'new') : 'unregistered', $fresh];
    }

    /** "Chrome on Windows" from a user agent: a label for people, not an identifier. */
    public static function label(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'unknown system',
        };

        return "{$browser} on {$system}";
    }

    /** @param array<string, mixed> $decision */
    private function log(array $decision, string $outcome): void
    {
        AttendanceEvent::query()->create([
            'user_id' => $decision['user_id'], 'group_id' => $decision['group_id'], 'device_id' => $decision['device_id'], 'action' => $decision['action'],
            'outcome' => $outcome, 'ip' => $decision['ip'], 'network_status' => $decision['network_status'], 'device_status' => $decision['device_status'],
            'reason' => $decision['reason'], 'day_note' => $decision['day_note'],
            'verification' => $decision['verification'], 'phone_id' => $decision['phone_id'], 'attachment' => $decision['attachment'],
            'computer_verification' => $decision['computer_verification'] ?? null, 'computer_id' => $decision['computer_id'] ?? null,
            'review_status' => $outcome === 'accepted' && $decision['review'] ? 'pending' : 'none',
        ]);
    }

    private function clean(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : mb_substr($text, 0, 500);
    }
}
