<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A mark every minute, so the attendance board and /api/health/scheduler can tell when scheduled jobs are not running.
Schedule::call(fn () => Illuminate\Support\Facades\Cache::forever('scheduler:last_run', now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat');

// Weekly attendance warnings to administrators, Monday morning in the team's timezone.
Schedule::command('attendance:digest')->weeklyOn(1, '09:00')->timezone(config('attendance.defaults.timezone', 'Asia/Karachi'));

// Closes timers that ran past the cap. Needs `php artisan schedule:work` (or a cron entry) to run.
Schedule::command('time:stop-stale-timers')->hourly();
// A plan ends the moment its monthly hours are used up, running timers included.
Schedule::command('plans:check-hours')->everyFiveMinutes()->withoutOverlapping();

// Closes work sessions whose heartbeats stopped and prunes old activity rows.
Schedule::command('activity:maintain')->everyFiveMinutes();
// Deletes work snapshots past their retention period (files and rows).
Schedule::command('snapshots:prune')->dailyAt('03:30');

// Emails admins about timelines that have waited 24 h and 48 h for review. Needs `php artisan schedule:work` (or a cron entry).
Schedule::command('timeline:remind')->hourly();

// Agencies that set "Ask for an update" to Auto: a note on each late project, once a day, early in the working morning.
Schedule::command('projects:automate')->dailyAt('08:00')->timezone(config('app.timezone'))->withoutOverlapping();

// Agencies that chose a scheduled project report (every Monday, or the 1st of the month): counts to the owner, and optionally a plain status to each client.
Schedule::command('projects:report')->dailyAt('07:30')->timezone(config('app.timezone'))->withoutOverlapping();

// Urgent-request quotes past their expiry are marked expired. Needs `php artisan schedule:work` (or a cron entry).
Schedule::command('rush:expire-quotes')->everyFiveMinutes();

// Temporary employee assignments (extra team member on a rush request) end at their expiry.
Schedule::command('assignments:expire-temporary')->everyFiveMinutes();

// Work starting today and deadlines (3 days, 1 day, today, overdue) reach employees as notifications, once each.
// Managers hear about short days without having to look; Sundays and holidays are skipped by the command itself.
Schedule::command('manager:remind loans')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('manager:remind midday')->dailyAt(config('manager.midday_at'))->timezone(config('app.timezone'))->withoutOverlapping();
Schedule::command('manager:remind end')->dailyAt(config('manager.end_of_day_at'))->timezone(config('app.timezone'))->withoutOverlapping();
Schedule::command('manager:remind week')->weeklyOn(1, config('manager.weekly_at'))->timezone(config('app.timezone'))->withoutOverlapping();

Schedule::command('app:send-work-reminders')->everyThirtyMinutes()->withoutOverlapping()->timezone(config('app.timezone'));

// The daily database copy, when it is switched on.
Schedule::command('backup:database')->dailyAt('02:00')->timezone(config('support.timezone'))->when(fn (): bool => (bool) config('operations.backup.enabled'))->withoutOverlapping();

// Questions to agencies that nobody answered. Needs `php artisan schedule:work` (or a cron entry).
Schedule::command('conversation:chase')->hourly()->withoutOverlapping();

// Support module: SLA clocks, unassigned escalation, waiting-for-agency reminders and auto-close. Needs `php artisan schedule:work` (or a cron entry).
Schedule::command('tickets:sla-sweep')->everyMinute()->withoutOverlapping();
Schedule::command('tickets:run-recurring')->dailyAt('06:00')->timezone(config('support.timezone'))->withoutOverlapping();

// The morning reminder to agency owners and clients with tickets to look at (in the app only, no AI).
Schedule::command('summary:daily')->dailyAt(config('daily_summary.time'))->days(array_map(fn (int $day): int => $day % 7, config('support.hours.days')))->timezone(config('support.timezone'))->withoutOverlapping();

// Deleted team tasks wait in a trash for 30 days, then they are removed for good.
Schedule::command('team:purge-trash')->dailyAt('03:30')->withoutOverlapping();

// Team tasks: the next recurring task, and one morning notice of what is due today or overdue (in the app only).
Schedule::command('team:run-repeats')->dailyAt('06:00')->timezone(config('support.timezone'))->withoutOverlapping();
Schedule::command('team:daily-summary')->dailyAt(config('daily_summary.time'))->days(array_map(fn (int $day): int => $day % 7, config('support.hours.days')))->timezone(config('support.timezone'))->withoutOverlapping();

// The owner's week in plain sentences, each Monday morning (in the app only, no AI).
Schedule::command('digest:weekly')->weeklyOn(1, config('daily_summary.time'))->timezone(config('support.timezone'))->withoutOverlapping();

// Last month's employee scorecards, kept so a trend exists (does nothing unless performance reviews are switched on).
Schedule::command('performance:compute')->monthlyOn(1, '04:30')->withoutOverlapping();

// Each agency's key numbers for the day, late in the evening, so the brief and reports can compare with last week.
Schedule::command('agencies:snapshot')->dailyAt('23:50')->timezone(config('app.timezone'))->withoutOverlapping();

// Away desk messages past their retention period.
Schedule::command('away-desk:prune')->dailyAt('03:45');

// Attendance: close days left open after the shift, and send the check-in and check-out reminders (each once).
Schedule::command('attendance:close-stale')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('attendance:remind')->everyFiveMinutes()->withoutOverlapping();

// Employee requests past their reply date, and (when PRESENCE_MODE is on) attendance compared with activity.
Schedule::command('requests:remind')->hourly()->withoutOverlapping();
Schedule::command('presence:check')->everyFiveMinutes()->withoutOverlapping();
