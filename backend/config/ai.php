<?php

/*
| The AI helper that prepares a ticket draft. Off unless switched on, for named agencies only, and never past its call
| and spending limits. Read by App\Services\Ai\TicketDrafts.
|
| Only the 'fake' driver exists so far: it writes a test reply by plain rules, costs nothing and sends nothing out. It
| works on local and testing installations only.
*/

return [
    'enabled' => filter_var(env('AI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'driver' => env('AI_DRIVER', 'none'), // none | fake
    // Which agencies may use it: empty = none, '*' = all, otherwise agency ids separated by commas.
    'agencies' => (string) env('AI_AGENCY_IDS', ''),

    // Calls a day for the whole installation, and the most that may ever be spent (US dollars).
    'daily_call_limit' => (int) env('AI_DAILY_CALL_LIMIT', 50),
    'budget_usd' => (float) env('AI_BUDGET_USD', 6),

    // The model a real driver will use, its list price per million tokens, and the longest reply asked for.
    'model' => env('AI_MODEL', 'claude-haiku-5-5'),
    'price_per_million' => ['input' => 0.10, 'output' => 0.50],
    'max_output_tokens' => 1000,
    // Tokens allowed for the instructions on top of the request text when the cost is estimated before a call.
    'prompt_overhead_tokens' => 1000,

    // The same request from the same agency is answered from the saved reply for this many days.
    'reuse_days' => 30,
];
