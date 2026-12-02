<?php

/*
| The daily summary an agency sees of tickets that need someone, and the morning reminder sent with it
| (App\Services\DailySummary). Plain database rules: no AI, so it never spends API credit. Reminders are in-app only.
*/

return [
    // A ticket being worked on with nothing written or changed for this many days has "no news".
    'quiet_days' => 3,
    // Looking ahead: a project due within this many days is checked for hours still needed against hours scheduled.
    'risk_days' => 14,
    // The owner is told when the hours booked this month reach this share of the plan, and when the plan ends within this many days.
    'plan_hours_warn' => 0.9,
    'plan_end_days' => 30,
    // How many tickets each section lists; the count always covers all of them.
    'items' => 5,
    // When the reminders go out, in the support timezone, on support working days.
    'time' => '09:45',
];
