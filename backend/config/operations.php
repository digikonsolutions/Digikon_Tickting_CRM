<?php

return [
    // Where a short note goes when the application hits an unexpected error. Empty: no note is sent.
    'error_email' => env('ERROR_ALERT_EMAIL'),

    'backup' => [
        // The daily database copy. It stays on this server: copy it elsewhere as well.
        'enabled' => (bool) env('BACKUP_ENABLED', false),
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
        'path' => env('BACKUP_PATH', storage_path('app/backups')),
        'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    ],
];
