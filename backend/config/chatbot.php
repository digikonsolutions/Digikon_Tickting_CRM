<?php

/*
| Typed questions in the "Ask" panel, for agency owners and clients. Reading a message changes nothing. What the
| assistant can help create, and its how-to answers, are in config/assistant_bot.php.
|
| A typed question is first matched here, by plain rules: no AI, no cost, nothing leaves the system. A rule is a set of
| words that must all appear, in any order; the longest matching rule wins, and a tie shows both questions to choose
| from. Plurals do not matter. Read by App\Services\Assistant\Chat.
|
| Only when the rules do not understand may the person ask Claude to pick the question, with a button (see config/ai.php
| for the switches and limits it shares with the ticket helper).
*/

return [
    'max_length' => 300,

    // Words skipped before looking for a change asked for ("please can you delete ...").
    'polite' => ['please', 'pls', 'can', 'could', 'would', 'you', 'kindly', 'hey', 'hi', 'hello', 'bot'],

    'greetings' => ['hi', 'hello', 'hey', 'salam', 'help', 'thanks', 'thank you', 'good morning', 'good afternoon', 'what can you do', 'what can i ask'],

    'rules' => [
        'my_account' => ['my account', 'my role', 'my profile'],

        // Employees: their own work only.
    'employee_my_week' => ['my week', 'this week', 'week look', 'my schedule', 'planned hour', 'my plan', 'how busy'],
    'employee_open_tickets' => ['open ticket', 'my ticket', 'ticket assigned', 'assigned to me', 'what ticket', 'all ticket'],
    'employee_logged_time' => ['logged', 'time logged', 'hour logged', 'how much time', 'my time', 'hour worked', 'timesheet'],
    'employee_today' => ['today', 'work today', 'work on today', 'what should i do', 'plan today', 'what next', 'next up'],
    'employee_attention' => ['attention', 'overdue', 'late', 'blocked', 'change requested', 'need me', 'needs me', 'my move', 'stuck'],
    'employee_waiting' => ['wait client', 'waiting client', 'waiting for client', 'waiting on client', 'client reply', 'in review', 'with client', 'waiting review'],
    'employee_deadlines' => ['deadline', 'due soon', 'due week', 'due next', 'upcoming', 'due date'],
    'owner_today' => ['today', 'need me', 'needs attention', 'waiting for me', 'waiting on me', 'what should i do', 'summary'],
        'owner_overdue_tickets' => ['overdue', 'late', 'overdue ticket', 'late ticket', 'delayed ticket', 'past due', 'ticket past due date'],
        'owner_overdue_projects' => ['overdue', 'late', 'overdue project', 'late project', 'delayed project', 'project behind', 'at risk'],
        'owner_blocked_tickets' => ['blocked', 'stuck'],
        'owner_waiting_on_client' => ['waiting client', 'waiting customer', 'client input', 'client reply', 'on hold', 'wait client', 'waiting for client', 'waiting on client', 'client not answered', 'client has not replied'],
        'owner_employee_capacity' => ['busy', 'capacity', 'available', 'who free', 'free employee', 'employee workload', 'employee hour', 'team workload', 'who working', 'free this week'],
        'owner_client_workload' => ['client work', 'client workload', 'each client', 'per client'],
        'owner_agency_overview' => ['overview', 'agency doing', 'we doing', 'performance', 'completion rate', 'project status', 'status project', 'ticket done', 'how many done', 'progress'],
        'owner_client_messages' => ['client message waiting', 'client message', 'message client', 'message from client', 'client wrote', 'client asked', 'inbox', 'away desk', 'unread'],
        'owner_at_risk' => ['on track', 'miss date', 'miss deadline', 'behind schedule', 'will we finish', 'enough time', 'enough hour', 'running late'],
        'owner_contract' => ['contract', 'hour left', 'hour remaining', 'hour used', 'renew', 'renewal', 'seat', 'my plan'],

        'admin_platform_overview' => ['overview', 'platform doing', 'how are we doing', 'performance'],
        'admin_overdue_projects' => ['overdue project', 'late project', 'project late', 'project behind'],
        'admin_unassigned_employees' => ['unassigned employee', 'free employee', 'available employee', 'who free', 'employee without agency'],
        'admin_over_capacity' => ['over capacity', 'overloaded', 'too busy', 'overbooked'],
        'admin_top_agencies' => ['top agency', 'busiest agency', 'most work'],
        'admin_on_call' => ['on call', 'who covering', 'who covers', 'who available tonight', 'on duty'],
        'admin_urgent_unanswered' => ['critical ticket', 'urgent ticket', 'critical ticket nobody', 'urgent ticket nobody', 'critical unanswered', 'critical waiting'],
        'admin_sla_risk' => ['sla', 'miss time', 'missing time', 'breach', 'breached', 'close to breach', 'running out of time'],
        'admin_unassigned_tickets' => ['ticket no owner', 'unassigned ticket', 'ticket without owner', 'ticket nobody took'],
        'admin_month_end' => ['month end', 'close month', 'month close', 'payroll checklist', 'salary invoice', 'end of month', 'left to do month'],
        'admin_agencies_attention' => ['agency need attention', 'agency at risk', 'contract ending', 'contract expiring', 'risky agency'],

        'client_today' => ['today', 'need me today', 'summary', 'needs attention', 'what should i do'],
        'client_overdue_tickets' => ['overdue', 'late', 'past due', 'delayed'],
        'client_needs_my_input' => ['my input', 'need me', 'need from me', 'waiting for me', 'waiting on me', 'waiting for my answer', 'pending from me'],
        'client_my_projects' => ['my project', 'project status', 'status project', 'progress'],
        'client_upcoming_deadlines' => ['deadline', 'due soon', 'due week', 'upcoming', 'due next'],
        'client_recently_done' => ['finished', 'completed', 'done recently', 'recently done', 'what got done', 'delivered', 'what was done'],
        'client_in_progress' => ['working on', 'in progress', 'being worked', 'right now', 'currently', 'under review', 'what is happening'],
        'client_my_specialists' => ['busy', 'employee', 'specialist', 'who working'],
    ],

    // The one request made to Claude when asked to: how long its reply may be, and tokens allowed for the
    // instructions when its cost is estimated beforehand.
    'ai' => [
        'max_output_tokens' => 100,
        'prompt_overhead_tokens' => 700,
    ],
];
