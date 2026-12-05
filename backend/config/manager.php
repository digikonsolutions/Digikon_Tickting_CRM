<?php

// When managers are told about their team without having to look (docs/manager-workspace-plan.md, phase 5).
// Times are in the app timezone. The daily ones are skipped on Sundays and company holidays.
return [
    'midday_at' => env('MANAGER_MIDDAY_AT', '12:30'),
    'end_of_day_at' => env('MANAGER_END_OF_DAY_AT', '17:30'),
    // Mondays, about the week before.
    'weekly_at' => env('MANAGER_WEEKLY_AT', '09:15'),
];
