<?php

/*
| The AI helper that prepares a ticket draft. Off unless switched on, for named agencies only, and never past its call
| and spending limits. Read by App\Services\Ai\TicketDrafts.
|
| Drivers: 'claude' calls Claude with the key in ANTHROPIC_API_KEY. 'fake' writes a test reply by plain rules, costs
| nothing, sends nothing out and works on local and testing installations only.
|
| Try Claude on made-up tickets before switching it on: php artisan ai:try-tickets --run
*/

return [
    'enabled' => filter_var(env('AI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'driver' => env('AI_DRIVER', 'none'), // none | fake | claude

    // Set in .env only; never in code.
    'api_key' => env('ANTHROPIC_API_KEY'),
    'timeout_seconds' => 30,
    // Which agencies may use it: empty = none, '*' = all, otherwise agency ids separated by commas.
    'agencies' => (string) env('AI_AGENCY_IDS', ''),

    // Calls a day for the whole installation and for any one agency (an agency sees its own count and what is left),
    // and the most that may ever be spent (US dollars).
    'daily_call_limit' => (int) env('AI_DAILY_CALL_LIMIT', 50),
    'agency_daily_limit' => (int) env('AI_AGENCY_DAILY_LIMIT', 50),
    // Inside one agency: the most one client may use a day, and how many of the agency's uses are kept for its owner
    // (clients cannot take them).
    'client_daily_limit' => (int) env('AI_CLIENT_DAILY_LIMIT', 20),
    'owner_reserve' => (int) env('AI_OWNER_RESERVE', 10),
    'budget_usd' => (float) env('AI_BUDGET_USD', 6),

    // The model, its list price per million tokens (prompts up to 100K) and the longest reply asked for. Change the
    // price together with the model, or the budget counts wrongly.
    'model' => env('AI_MODEL', 'claude-haiku-5-5'),
    'price_per_million' => ['input' => 0.10, 'output' => 0.50],
    'max_output_tokens' => 1500,
    // Tokens allowed for the instructions on top of the request text when the cost is estimated before a call.
    'prompt_overhead_tokens' => 1000,

    // An estimate above this (or under a quarter of an hour) is not shown: that is not one ticket.
    'max_draft_hours' => 40,

    // The same request from the same agency is answered from the saved reply for this many days.
    'reuse_days' => 30,

    /*
    | "Paste an email, get the work" (App\Services\Ai\EmailTickets): a client's email is split into ticket drafts to look at,
    | never into tickets. Off unless switched on, on top of the switches above, because the pasted email is then sent to the
    | AI company. One press is one use.
    */
    'email' => [
        'enabled' => filter_var(env('AI_EMAIL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_chars' => 6000,
        'max_tickets' => 5,
        'max_output_tokens' => 900,
        'prompt_overhead_tokens' => 500,
    ],

    /*
    | The support copilot for our own staff (App\Services\Ai\SupportCopilot): a summary of a ticket's conversation or a draft
    | reply to read and use. Off unless switched on. Only the ticket's text and public messages are sent, never internal notes.
    */
    'copilot' => [
        'enabled' => filter_var(env('AI_COPILOT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_output_tokens' => 400,
        'prompt_overhead_tokens' => 500,
        'messages' => 10,
        'text_chars' => 600,
    ],

    /*
    | "Write the update for my client" (App\Services\Ai\ProjectUpdates): a progress update from a project's real facts, for the
    | owner to read and change. Off unless switched on. Only ticket titles, statuses, hours and the planned finish are sent.
    */
    /*
    | The note an employee gets when the owner asks for an update on a late project (App\Services\Ai\ProjectAlerts): off
    | unless switched on here AND by the owner (Projects > Automation). Falls back to a plain sentence when it cannot run.
    */
    'alert' => [
        'enabled' => filter_var(env('AI_ALERT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_output_tokens' => 150,
        'prompt_overhead_tokens' => 350,
    ],

    'update' => [
        'enabled' => filter_var(env('AI_UPDATE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_output_tokens' => 400,
        'prompt_overhead_tokens' => 500,
        'tickets' => 25,
    ],

    /*
    | "Today's brief" on the owner dashboard (App\Services\Brief\AgencyBriefs): plain rules pick the day's facts (hours
    | forecast, overdue work, waiting tickets, overloaded days, last week's output) and the AI only rewords them. Every
    | number in its reply must appear in the facts, or the rules' own sentence is shown instead. Only counts, hours and
    | dates are sent, with people as [P1], [P2]… never names. Written once a day per agency; "Refresh" is one more use.
    | Off unless switched on; without it the brief still shows, written by the rules.
    */
    'brief' => [
        'enabled' => filter_var(env('AI_BRIEF_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_output_tokens' => 500,
        'prompt_overhead_tokens' => 600,
    ],

    /*
    | "Summarize with AI" on a report tab (App\Services\Reports\ReportSummaries): the tab's facts for the chosen period
    | (numbers against the period before, forecasts) reworded, with the same number check and [P1] names as the brief.
    | A button press is one use; the same tab, period and numbers again reuse the saved summary. Off unless switched on;
    | without it the facts still show, written by the rules.
    */
    'report' => [
        'enabled' => filter_var(env('AI_REPORT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_output_tokens' => 500,
        'prompt_overhead_tokens' => 600,
    ],

    /*
    | The draft review of an employee's monthly scorecard (App\Services\Performance\Reviews): only the numbers and the short lines
    | saying what was counted are sent, never names, feedback text or private notes. Off unless switched on, and the
    | performance reviews themselves must be on (config/performance.php).
    */
    'review' => [
        'enabled' => filter_var(env('AI_REVIEW_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_output_tokens' => 700,
        'prompt_overhead_tokens' => 600,
    ],

    // The owner's "time saved" figure (App\Services\HelperReport) is an estimate: these are the minutes assumed per item.
    'value' => ['minutes' => ['ticket_draft_used' => 6, 'reply_suggested' => 2, 'chat_answer' => 1]],

    /*
    | "Suggest a reply" on a client's away-desk conversation (App\Services\Ai\ReplySuggestions): a draft for the owner to
    | read and change, never sent by itself. Off unless switched on, on top of the switches above, because the latest lines
    | of the conversation are then sent to the AI company. One press is one use.
    */
    'reply' => [
        'enabled' => filter_var(env('AI_REPLY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_output_tokens' => 400,
        'prompt_overhead_tokens' => 500,
        // How many of the latest lines are sent, and the most of one line, in characters.
        'lines' => 8,
        'line_chars' => 600,
    ],

    /*
    | The assistant's conversation for our own staff: administrators and employees (they belong to no agency, so the agency
    | switches above do not reach them). Off unless switched on, on top of AI_ENABLED, AI_DRIVER and AI_CHAT_ENABLED,
    | because what a person types and the details looked up for it (their own tickets, or the platform figures for an
    | administrator) are then sent to the AI company. Read-only: it only looks up, never changes or creates anything.
    | Each person has a daily limit of their own, and everything still counts against the installation's limits and budget.
    */
    'staff' => [
        'enabled' => filter_var(env('AI_STAFF_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'employee_daily_limit' => (int) env('AI_EMPLOYEE_DAILY_LIMIT', 20),
        'admin_daily_limit' => (int) env('AI_ADMIN_DAILY_LIMIT', 50),
    ],

    /*
    | The two prompt assistants: "Describe the new employee" for administrators (App\Services\Ai\EmployeeAssistant) and
    | "Tell the assistant what to do" for department leads and administrators (App\Services\Ai\TeamAssistant). Off unless
    | switched on, on top of AI_ENABLED, AI_DRIVER and AI_STAFF_ENABLED, because the typed instruction (and, in a
    | department, its member names, list names and task titles) is then sent to the AI company. They only prepare; the
    | person confirms. One press is one use of that person's staff limit.
    */
    'bot' => [
        'enabled' => filter_var(env('AI_BOT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_prompt_chars' => 2000,
        'max_output_tokens' => 2000,
        'prompt_overhead_tokens' => 500,
        // The most tasks of a department that are sent, and the most steps taken from one reply.
        'tasks' => 60,
        'max_steps' => 15,
    ],

    /*
    | The assistant's conversation (App\Services\Ai\Conversation): typed messages are answered by the model, which may
    | look up the person's own work and fill in forms for them to check. Off unless switched on, on top of the switches
    | above, because what is typed and what is looked up is then sent to the AI company. One typed message counts as one
    | use, however many requests it takes (at most "max_rounds").
    */
    'chat' => [
        'enabled' => filter_var(env('AI_CHAT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_rounds' => 3,
        'max_output_tokens' => 700,
        // How many earlier lines of the conversation are sent along.
        'history' => 8,
        // The most of one answer on the open form that is sent, in characters.
        'form_value_chars' => 500,
        // The most of one looked-up result that is sent, in characters.
        'result_chars' => 2500,
        'prompt_overhead_tokens' => 500,
    ],
];
