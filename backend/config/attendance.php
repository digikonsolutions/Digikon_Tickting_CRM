<?php

return [
    // Behind a host's load balancer the real visitor address arrives in X-Forwarded-For, and the network rules depend
    // on it. List the proxy addresses (or "*" on a host where only the proxy can reach the app).
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Employees start tickets, projects and timers only while checked in, and add time only to days they attended.
    'require_check_in_for_work' => (bool) env('ATTENDANCE_REQUIRE_CHECK_IN', true),
    // Checking out after more working time than this asks "did you really work until now?".
    'confirm_after_minutes' => 600,

    // Leave types and their yearly allowance in days (null = not limited). Per-employee overrides live in `leave_allowances`.
    'leave_types' => [
        'annual' => ['label' => 'Annual leave', 'days' => 14],
        'sick' => ['label' => 'Sick leave', 'days' => 8],
        'casual' => ['label' => 'Casual leave', 'days' => 6],
        'unpaid' => ['label' => 'Unpaid leave', 'days' => null],
    ],

    // Phone check-in with passkeys. The id and origins must be the address employees open the app on: a passkey belongs
    // to that address, so changing it later means everyone sets their phone up again.
    'passkey' => [
        'name' => 'Digikon Attendance',
        'rp_id' => env('ATTENDANCE_PASSKEY_RP_ID') ?: (parse_url((string) env('FRONTEND_URL', 'http://localhost:5173'), PHP_URL_HOST) ?: 'localhost'),
        'origins' => array_values(array_filter(array_map('trim', explode(',', (string) (env('ATTENDANCE_PASSKEY_ORIGINS') ?: env('FRONTEND_URL', 'http://localhost:5173')))))),
        'challenge_seconds' => 120,
        // Set-up is accepted from an Android phone or an iPhone only. Switch off to try it on a computer in development.
        'phones_only' => (bool) env('ATTENDANCE_PASSKEY_PHONES_ONLY', true),
        // New phones or work computers one person may set up in 24 hours (switched-off ones count).
        'max_new_per_day' => (int) env('ATTENDANCE_MAX_NEW_DEVICES_PER_DAY', 3),
    ],

    /*
    | Work computers (laptop or PC). A computer is registered with its own unlock (Windows Hello, Touch ID or its PIN) and
    | approved by an administrator. Where a policy group switches the rule on, check-in must be confirmed by that computer, and
    | work can only be started from the browser that was verified at check-in. A phone or tablet cannot be registered as a
    | computer. "session_hours" is how long one verification lasts at most (a check-out ends it sooner).
    */
    'computer' => [
        'session_hours' => (int) env('ATTENDANCE_COMPUTER_SESSION_HOURS', 14),
    ],

    // Correction kinds an employee can ask for.
    'correction_kinds' => ['missed_check_in', 'missed_check_out', 'wrong_times', 'missed_day'],

    // Defaults for the single settings row (admins change them in the app).
    'defaults' => [
        // The team's working timezone: shifts, "today" and the clock times shown to people. It is not the server's timezone
        // (APP_TIMEZONE is often UTC), so a 10:00 shift is 10:00 for the team. Admins can change it in attendance settings,
        // and an employee profile timezone still wins for that person.
        'timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Karachi'),
        'workdays' => [1, 2, 3, 4, 5, 6], // Sunday is the only weekly off: 36 working hours a week
        'start_time' => '10:00',
        'end_time' => '17:00', // 6 working hours and an hour for breaks
        'expected_minutes' => 360, // 6 working hours a day, the same as the scheduling capacity
        'grace_minutes' => 15,
        'half_day_minutes' => 180,
        'break_allowed_minutes' => 60,
        'overtime_enabled' => true,
        'overtime_threshold_minutes' => 30,
        'auto_close_hours' => 16, // a forgotten day stays open until shortly before the next shift
        'reminders_enabled' => true,
        'checkin_reminder_minutes' => 15,
        'checkout_reminder_minutes' => 30,
        'correction_window_days' => 14,
    ],
];
