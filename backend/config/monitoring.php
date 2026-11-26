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

return [
    'version' => $snapshots ? '4.1' : '4.0',

    // The first version that tells employees their agency owner can see browser history and work snapshots. An owner
    // sees only what was recorded after the employee accepted this version or a later one (App\Services\AgencyMonitoring).
    'agency_sharing_since' => '4.0',

    'title' => 'Work activity notice',

    'summary' => 'While you are signed in, ClientHub records the following about your work so that attendance and progress can be reviewed.',

    // Shown once at login, in place of the full category list below. Keep it short; the detail stays here for the
    // record and for the invite email, but the in-app screen no longer lists every category.
    'short_summary' => 'As part of working here, ClientHub records your sign-ins, work sessions and ticket activity so your work can be reviewed. If you install the ClientHub browser extension, it may also record browser tab activity, and small work snapshots, while you are signed in. ClientHub administrators can see this, and so can the owner of the agency you are assigned to, for the time you work for that agency. By continuing, you agree to this.',

    'categories' => [
        'sign_ins' => [
            'label' => 'Sign-ins and sign-outs',
            'description' => 'When you sign in to and out of ClientHub.',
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
            'description' => 'If you install the ClientHub browser extension, and only while you have a ticket or project in progress: when browser tabs are opened, closed, switched or navigated, with the website address (without anything after the "?" or "#"), page title and time spent, linked to that ticket. Nothing is kept outside that time or from private windows. The app shows when recording is on. ClientHub administrators can see this, and so can the owner of the agency you are assigned to, for the time you work for that agency and only what is recorded after you accept this notice. Nobody can change it. The extension has an on/off switch, and nothing is sent until you accept this notice.',
        ],
        // Only present when snapshots are switched on, so the notice always matches what is recorded.
        ...($snapshots ? ['work_snapshots' => [
            'label' => 'Work snapshots',
            'description' => 'If you install the ClientHub browser extension, and only while you have a ticket or project in progress: a small picture of the browser tab in front, on any website, taken every few minutes at a random time during working hours (:snapshot_hours). Nothing is taken when you are idle, in a private window, or outside working hours. The toolbar icon shows when a picture is taken. Pictures show what is on the page, so avoid opening personal accounts while you work. ClientHub administrators can see them, and so can the owner of the agency you are assigned to, for the time you work for that agency and only pictures taken after you accept this notice. They are linked to your ticket when one is in progress and are deleted after :snapshot_days days.',
        ]] : []),
    ],

    'not_collected' => [
        'Keystrokes or anything you type',
        $snapshots ? 'Pictures of other applications or of your whole screen, or any recording outside working hours' : 'Screenshots or screen recordings',
        'Page content, passwords, form inputs, or the text of your comments',
        'Camera, microphone or location',
    ],

    'viewers' => 'ClientHub administrators, and the owner of the agency you are currently assigned to. The owner sees only the time you work for that agency, including browser tab history and work snapshots recorded after you accept this notice, and never your IP address. You cannot see this data in your own account.',

    'retention' => 'Records are kept for :retention_days days and then deleted.',
];
