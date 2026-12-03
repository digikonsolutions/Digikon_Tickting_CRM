<?php

/*
 * The single source of truth for employee work-activity monitoring. The consent notice, the invite
 * email and ActivityLogger all read this file: a category that is not listed here is never recorded.
 *
 * Change `version` whenever the text or the categories change. Employees are then asked to accept
 * the new notice before anything more is recorded about them.
 *
 * `:idle_minutes` and `:retention_days` are filled in from config/activity.php.
 */
$snapshots = filter_var(env('SNAPSHOTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
// Attendance compared with activity (config/presence.php reads the same variable). Switching it on adds a category.
$presence = in_array(env('PRESENCE_MODE', 'off'), ['observe', 'remind', 'flag'], true);
// Whether work can only be started with the extension connected (config/activity.php reads the same variable).
$required = filter_var(env('REQUIRE_EXTENSION_FOR_WORK', false), FILTER_VALIDATE_BOOLEAN);
$install = $required ? 'The Digikon browser extension is required: you cannot start work until it is connected. Through it,' : 'If you install the Digikon browser extension,';

return [
    // 5.x: the extension has no off switch any more. .2 and .3 say that it is required.
    // 6.x: attendance is also compared with computer activity.
    // 7.x and 8.x (without and with presence checking): internal team tasks are recorded too, and only administrators see that.
    'version' => ($presence ? '8' : '7').'.'.($required ? ($snapshots ? 3 : 2) : ($snapshots ? 1 : 0)),

    // The first version that tells employees their agency owner can see browser history and work snapshots. An owner
    // sees only what was recorded after the employee accepted this version or a later one (App\Services\AgencyMonitoring).
    'agency_sharing_since' => '4.0',

    'title' => 'Work activity notice',

    'summary' => 'While you are signed in, Digikon records the following about your work so that attendance and progress can be reviewed.',

    // Shown once at login, in place of the full category list below. Keep it short; the detail stays here for the
    // record and for the invite email, but the in-app screen no longer lists every category.
    'short_summary' => 'As part of working here, Digikon records your sign-ins, work sessions and ticket activity so your work can be reviewed. '.($required ? 'The Digikon browser extension is required to start work. It records browser tab activity, and may take small work snapshots, while you are signed in.' : 'If you install the Digikon browser extension, it may also record browser tab activity, and small work snapshots, while you are signed in.').' Digikon administrators can see this, and so can the owner of the agency you are assigned to, for the time you work for that agency, except what is recorded on an internal team task, which only Digikon administrators see. By continuing, you agree to this.',

    'categories' => [
        'sign_ins' => [
            'label' => 'Sign-ins and sign-outs',
            'description' => 'When you sign in to and out of Digikon.',
        ],
        'work_sessions' => [
            'label' => 'Work sessions and active time',
            'description' => 'When a work session starts and ends, and how long the app was open and in use.',
        ],
        'idle_status' => [
            'label' => 'Idle periods',
            'description' => 'That the open app saw no mouse, keyboard, scroll or touch interaction for :idle_minutes minutes. Only a yes or no is sent, never which key was pressed or where you clicked.',
        ],
        'ticket_activity' => [
            'label' => 'Ticket updates',
            'description' => 'Ticket status changes, and the fact that you added a comment (never the comment text).',
        ],
        'project_activity' => [
            'label' => 'Project status changes',
            'description' => 'Project status changes caused by your ticket updates.',
        ],
        'connection' => [
            'label' => 'Connection details',
            'description' => 'The IP address and browser name recorded with each event above.',
        ],
        'browser_history' => [
            'label' => 'Browser tab history',
            'description' => $install.' and only while you have a ticket or project in progress, or a timer running on an internal team task: when browser tabs are opened, closed, switched or navigated, with the website address (without anything after the "?" or "#"), page title and time spent, linked to that ticket or task. Nothing is kept outside that time or from private windows. The extension popup shows when recording is on. Digikon administrators can see this, and so can the owner of the agency you are assigned to, for the time you work for that agency and only what is recorded after you accept this notice. Only Digikon administrators see what is recorded on an internal team task. Nobody can change it. The extension has no off switch, and nothing is sent until you accept this notice.',
        ],
        ...($presence ? ['presence' => [
            'label' => 'Attendance compared with computer activity',
            'description' => 'During working days, in your shift or while you are checked in: whether your computer is in use (from the Digikon browser extension, a yes with the time and never what you are doing) and whether the app is open, compared with your attendance. You can say that you are in a meeting or working outside the app, which pauses the question about an unused computer. A difference becomes a question you can see and answer; an administrator decides, and nothing is decided automatically. Only Digikon administrators see this.',
        ]] : []),
        // Only present when snapshots are switched on, so the notice always matches what is recorded.
        ...($snapshots ? ['work_snapshots' => [
            'label' => 'Work snapshots',
            'description' => $install.' whether or not a ticket or team task is in progress: a small picture of the browser tab in front, on any website, taken every few minutes at a random time during working hours (:snapshot_hours). Nothing is taken when you are idle, in a private window, or outside working hours. The extension popup shows when the last picture was taken. Pictures show what is on the page, so avoid opening personal accounts while you work. Digikon administrators can see them, and so can the owner of the agency you are assigned to, for the time you work for that agency and only pictures taken after you accept this notice; only Digikon administrators see pictures taken while you time an internal team task. They are linked to the ticket or team task you are working on, if any, and are deleted after :snapshot_days days.',
        ]] : []),
    ],

    'not_collected' => [
        'Keystrokes or anything you type',
        $snapshots ? 'Pictures of other applications or of your whole screen, or any recording outside working hours' : 'Screenshots or screen recordings',
        'Page content, passwords, form inputs, or the text of your comments',
        'Camera, microphone or location',
    ],

    'viewers' => 'Digikon administrators, and the owner of the agency you are currently assigned to. The owner sees only the time you work for that agency, including browser tab history and work snapshots recorded after you accept this notice, never what is recorded on an internal team task, and never your IP address. You cannot see this data in your own account.',

    'retention' => 'Records are kept for :retention_days days and then deleted.',
];
