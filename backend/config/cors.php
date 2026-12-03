<?php

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => [env('FRONTEND_URL', 'http://localhost:5173')],
    // In local development Vite moves to the next free port (5174, 5175...) when 5173 is busy; allow those too.
    'allowed_origins_patterns' => env('APP_ENV') === 'local' ? ['#^http://localhost:\d+$#'] : [],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-Requested-With', 'X-XSRF-TOKEN'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
