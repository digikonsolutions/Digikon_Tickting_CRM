<?php

return [
    // Leave types and their yearly allowance in days (null = not limited). Per-employee overrides live in `leave_allowances`.
    'leave_types' => [
        'annual' => ['label' => 'Annual leave', 'days' => 14],
        'sick' => ['label' => 'Sick leave', 'days' => 8],
        'casual' => ['label' => 'Casual leave', 'days' => 6],
        'unpaid' => ['label' => 'Unpaid leave', 'days' => null],
    ],

    // Correction kinds an employee can ask for.
    'correction_kinds' => ['missed_check_in', 'missed_check_out', 'wrong_times', 'missed_day'],

    // Defaults for the single settings row (admins change them in the app).
    'defaults' => [
        // The team's working timezone: shifts, "today" and the clock times shown to people. It is not the server's timezone
        // (APP_TIMEZONE is often UTC), so a 09:00 shift is 09:00 for the team. Admins can change it in attendance settings,
        // and an employee profile timezone still wins for that person.
        'timezone' => env('ATTENDANCE_TIMEZONE', 'Asia/Karachi'),
        'workdays' => [1, 2, 3, 4, 5],
        'start_time' => '09:00',
        'end_time' => '18:00',
        'expected_minutes' => 360, // 6 working hours a day, the same as the scheduling capacity
        'grace_minutes' => 15,
        'half_day_minutes' => 180,
        'break_allowed_minutes' => 60,
        'overtime_enabled' => true,
        'overtime_threshold_minutes' => 30,
        'auto_close_hours' => 4,
        'reminders_enabled' => true,
        'checkin_reminder_minutes' => 15,
        'checkout_reminder_minutes' => 30,
        'correction_window_days' => 14,
    ],
];
