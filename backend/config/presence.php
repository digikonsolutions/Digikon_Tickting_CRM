<?php

/*
 * Attendance compared with computer activity. Every difference is a question, never proof, and the system never issues
 * a notice or changes pay by itself.
 *
 * PRESENCE_MODE (the employee notice changes when it is switched on, so everyone accepts it again):
 *   off      nothing is compared or recorded (default)
 *   observe  differences are listed for administrators only. Start here for about two weeks.
 *   remind   the employee is also reminded
 *   flag     a difference that stays becomes a flag the employee explains and an administrator decides
 */
return [
    'mode' => in_array(env('PRESENCE_MODE', 'off'), ['off', 'observe', 'remind', 'flag'], true) ? env('PRESENCE_MODE', 'off') : 'off',

    // Activity newer than this counts as "active now".
    'fresh_minutes' => 5,

    // after: minutes before a difference is noticed; flag_after: further minutes before a reminder becomes a flag.
    'not_checked_in' => ['after' => 15, 'flag_after' => 15],
    'idle_while_checked_in' => ['after' => 30, 'flag_after' => 30],
    'active_after_checkout' => ['after' => 15, 'flag_after' => 15],
    'active_on_day_off' => ['after' => 0, 'flag_after' => 15],

    // A notice about a difference waits for the employee's explanation, at most this long.
    'explain_hours' => 48,
];
