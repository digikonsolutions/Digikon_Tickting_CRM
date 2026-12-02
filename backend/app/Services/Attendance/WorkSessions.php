<?php

namespace App\Services\Attendance;

use App\Models\AttendancePhone;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The proof that work is being done from a verified work computer. A check-in confirmed by the computer's own unlock (Windows
 * Hello, Touch ID or its PIN) starts a session tied to that one browser through a cookie. Work can only be started while the
 * session is valid: the cookie matches, the session has not ended or run out, and the computer is still approved. A different
 * computer or browser has no session, so it cannot start work. Only a hash of the cookie is stored.
 */
class WorkSessions
{
    public const COOKIE = 'att_work';

    /** Starts a session for the verified computer and sets the cookie for this browser. Older sessions of the person end. */
    public function start(User $user, AttendancePhone $computer, Request $request): void
    {
        $this->end($user);
        $token = Str::random(48);
        DB::table('attendance_work_sessions')->insert([
            'user_id' => $user->id, 'computer_id' => $computer->id, 'token_hash' => hash('sha256', $token), 'label' => AccessGuard::label((string) $request->userAgent()),
            'ip' => AccessGuard::clientIp($request), 'started_at' => now(), 'expires_at' => now()->addHours(max(1, (int) config('attendance.computer.session_hours', 14))),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Cookie::queue(Cookie::make(self::COOKIE, $token, 60 * max(1, (int) config('attendance.computer.session_hours', 14)), '/', null, null, true, false, 'lax'));
    }

    /** Ends every open session of this person (a check-out, or a revoked computer). */
    public function end(User $user): void
    {
        DB::table('attendance_work_sessions')->where('user_id', $user->id)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]);
    }

    /** The open session this browser holds, if the computer behind it is still approved. */
    public function current(User $user, Request $request): ?object
    {
        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || $token === '') {
            return null;
        }
        $session = DB::table('attendance_work_sessions')->where('user_id', $user->id)->where('token_hash', hash('sha256', $token))
            ->whereNull('ended_at')->where('expires_at', '>', now())->first();
        if ($session === null) {
            return null;
        }
        $usable = AttendancePhone::query()->whereKey($session->computer_id)->ofKind('computer')->usable()->exists();

        return $usable ? $session : null;
    }
}
