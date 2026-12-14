<?php

return [
    // Hours an unanswered question waits before the agency is reminded, and before the account manager is told.
    'remind_after_hours' => (int) env('CONVERSATION_REMIND_HOURS', 24),
    'escalate_after_hours' => (int) env('CONVERSATION_ESCALATE_HOURS', 48),
];
