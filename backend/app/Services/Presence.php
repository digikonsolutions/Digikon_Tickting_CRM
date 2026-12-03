<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\AttendanceRecord;
use App\Models\PresenceCase;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkStatus;
use App\Notifications\PresenceNotice;
use App\Services\Attendance\AttendancePolicy;
use App\Services\Attendance\AttendanceService;
use Carbon\CarbonImmutable;

/** Compares attendance with activity (config/presence.php). Only times and yes-or-no facts are kept. */
final class Presence
{
    public const KINDS = [
        'not_checked_in' => 'Active without a check-in',
        'idle_while_checked_in' => 'Checked in, but the computer was not in use',
        'active_after_checkout' => 'Still working after check-out',
        'active_on_day_off' => 'Working on leave or a holiday',
    ];

    public function __construct(private AttendanceService $attendance, private MonitoringPolicy $monitoring) {}

    public function mode(): string
    {
        return (string) config('presence.mode', 'off');
    }

    public function enabled(): bool
    {
        return $this->mode() !== 'off';
    }

    /** The extension says the computer is in use. Kept only on working days, in the shift or while checked in. */
    public function computerActive(User $user): void
    {
        if (! $this->enabled() || ! $this->monitoring->hasConsented($user)) {
            return;
        }
        $policy = AttendancePolicy::for($user);
        $date = $policy->workDate(now());
        $inShift = $policy->isWorkday($date) && now()->between($policy->shiftStart($date), $policy->shiftEnd($date));
        if (! $inShift && ! AttendanceRecord::query()->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->exists()) {
            return;
        }
        $user->forceFill(['computer_active_at' => now()])->saveQuietly();
    }

    /** Looks at every active employee who accepted the current notice. Returns how many cases changed. */
    public function sweep(): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $changed = 0;
        User::query()->where('role', Role::Employee->value)->where('is_active', true)->orderBy('id')->chunkById(100, function ($users) use (&$changed): void {
            foreach ($users as $user) {
                if ($this->monitoring->hasConsented($user)) {
                    $changed += rescue(fn () => $this->evaluate($user), 0);
                }
            }
        });

        return $changed;
    }

    public function evaluate(User $user): int
    {
        $policy = AttendancePolicy::for($user);
        $date = $policy->workDate(now());
        $now = CarbonImmutable::now();
        $record = AttendanceRecord::query()->with('breaks')->where('user_id', $user->id)->whereDate('work_date', $date)->first();
        $checkedIn = $record?->check_in_at !== null;
        $open = $record?->isOpen() ?? false;

        $computer = $user->computer_active_at ? CarbonImmutable::parse($user->computer_active_at) : null;
        $session = WorkSession::query()->where('employee_id', $user->id)->orderByDesc('last_heartbeat_at')->first();
        $portal = $session && ! $session->is_idle && $session->last_heartbeat_at ? CarbonImmutable::instance($session->last_heartbeat_at) : null;
        $since = $now->subMinutes((int) config('presence.fresh_minutes', 5));
        $portalNow = $portal !== null && $portal->greaterThanOrEqualTo($since);
        $activeNow = $portalNow || ($computer !== null && $computer->greaterThanOrEqualTo($since));
        $timer = TimeEntry::query()->where('user_id', $user->id)->where('source', 'timer')->whereNull('minutes')->whereNull('ended_at')->exists();

        $leave = $this->attendance->leaveByDate($user, $date, $date)[$date] ?? null;
        $dayOff = ($leave !== null && ! $leave['half_day']) || AttendanceHoliday::query()->whereDate('date', $date)->exists();
        $workday = $policy->isWorkday($date) && ! $dayOff;
        $shiftStart = $policy->shiftStart($date);
        $shiftEnd = $policy->shiftEnd($date);

        // A half day of leave leaves the start of the shift open, so lateness is not questioned on it.
        $found = [];
        $over = [];

        $found['not_checked_in'] = $workday && $leave === null && ! $checkedIn && $activeNow
            && $now->between($shiftStart->addMinutes($this->after('not_checked_in')), $shiftEnd);
        $over['not_checked_in'] = $checkedIn || ! $workday;

        $idleSince = $now->subMinutes($this->after('idle_while_checked_in'));
        $onBreak = $record?->breaks->contains(fn ($break) => $break->ended_at === null) ?? false;
        // "In a meeting" or "working outside the app" explains quiet time, and the quiet is counted from when it ends.
        $statuses = WorkStatus::query()->where('user_id', $user->id)->where('ends_at', '>', $now->subDay())->get();
        $onStatus = $statuses->contains(fn (WorkStatus $s) => $s->ended_at === null && $s->ends_at->greaterThan($now));
        $statusEnded = $statuses->map(fn (WorkStatus $s) => $s->ended_at ?? $s->ends_at)->filter(fn ($end) => $end->lessThanOrEqualTo($now))->max();
        // Only with a computer signal from today: without the extension nothing can be said about other programs.
        $signalToday = $computer !== null && $policy->localDate($computer) === $date;
        $found['idle_while_checked_in'] = $workday && $open && ! $onBreak && ! $onStatus && ($statusEnded === null || $statusEnded->lessThan($idleSince)) && $signalToday && ! $portalNow
            && $now->between($shiftStart, $shiftEnd) && $computer->lessThan($idleSince) && $record->check_in_at->lessThan($idleSince);
        $over['idle_while_checked_in'] = ! $open || $onBreak || $onStatus || $activeNow;

        // Personal use of the computer after work is nobody's business: only a running timer or the portal counts.
        $finished = $checkedIn && ! $open && ! $record->auto_closed;
        $found['active_after_checkout'] = $finished && ($timer || $portalNow) && $now->greaterThanOrEqualTo(CarbonImmutable::instance($record->check_out_at)->addMinutes($this->after('active_after_checkout')));
        $over['active_after_checkout'] = $open || (! $timer && ! $portalNow);

        $found['active_on_day_off'] = $dayOff && ! $checkedIn && ($timer || $portalNow);
        $over['active_on_day_off'] = ! $dayOff || (! $timer && ! $portalNow);

        $evidence = array_filter([
            'seen_at' => $now->toIso8601String(),
            'computer_active_at' => $computer?->toIso8601String(),
            'portal_active_at' => $portal?->toIso8601String(),
            'check_in_at' => $record?->check_in_at?->toIso8601String(),
            'check_out_at' => $record?->check_out_at?->toIso8601String(),
            'timer_running' => $timer ?: null,
        ], fn ($value) => $value !== null);

        $existing = PresenceCase::query()->where('user_id', $user->id)->whereDate('work_date', $date)->get()->keyBy('kind');
        $changed = 0;
        foreach (array_keys(self::KINDS) as $kind) {
            $case = $existing->get($kind);
            if ($case === null && $found[$kind]) {
                $case = new PresenceCase(['user_id' => $user->id, 'work_date' => $date, 'kind' => $kind, 'status' => 'observed', 'first_seen_at' => $now, 'evidence' => $evidence]);
            } elseif ($case !== null && $case->status === 'cleared' && $found[$kind]) {
                $case->fill(['status' => 'observed', 'first_seen_at' => $now, 'evidence' => $evidence]);
            } elseif ($case === null || ! in_array($case->status, ['observed', 'reminded'], true)) {
                continue;
            } elseif ($over[$kind]) {
                $case->update(['status' => 'cleared']);
                $changed++;

                continue;
            }
            $changed += $this->advance($user, $case, $now);
        }

        return $changed;
    }

    /** observed → reminded → flagged, as far as the mode allows. */
    private function advance(User $user, PresenceCase $case, CarbonImmutable $now): int
    {
        $mode = $this->mode();
        $title = null;
        if ($case->status === 'observed' && in_array($mode, ['remind', 'flag'], true)) {
            $case->status = 'reminded';
            $title = 'Please check your attendance';
        } elseif ($case->status === 'reminded' && $mode === 'flag' && $now->greaterThanOrEqualTo(CarbonImmutable::instance($case->first_seen_at)->addMinutes((int) config("presence.{$case->kind}.flag_after", 15)))) {
            $case->status = 'flagged';
            $case->flagged_at = $now;
            $title = 'Please explain a difference in your attendance';
        }
        if (! $case->isDirty()) {
            return 0;
        }
        $case->save();
        if ($title !== null) {
            rescue(fn () => $user->notifyNow(new PresenceNotice(['title' => $title, 'body' => self::KINDS[$case->kind], 'url_path' => '/my-work/notices', 'action_text' => 'Answer'])));
        }

        return 1;
    }

    private function after(string $kind): int
    {
        return (int) config("presence.{$kind}.after", 15);
    }
}
