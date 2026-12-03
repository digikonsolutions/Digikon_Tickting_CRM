<?php

/*
| The away desk (App\Services\AwayDesk): while an agency owner is away, an assistant takes their clients' messages. It
| works by plain rules only: no AI, so it costs nothing and nothing leaves the system. It answers from the client's own
| data and takes messages. It never creates or changes work, and never promises anything.
|
| A client's message is read against "intents" from the top; the first with a phrase found in it decides the reply. A
| phrase is words in a row. Plurals do not matter. A message matching none is tried as a question (config/chatbot.php).
*/

return [
    // Used until an owner sets their own. Days are ISO numbers, 1 = Monday.
    'defaults' => ['work_days' => [1, 2, 3, 4, 5], 'work_start' => '09:00', 'work_end' => '18:00'],

    'max_length' => 1000,
    // How long the assistant stays silent in a conversation after the owner writes in it.
    'quiet_hours_after_reply' => 12,
    // At most one urgent alert for one conversation in this many minutes.
    'alert_gap_minutes' => 60,
    // Messages older than this are deleted (php artisan away-desk:prune, daily).
    'retention_days' => 90,
    // How many of a conversation's latest messages are shown.
    'shown_messages' => 100,

    'intents' => [
        'urgent' => ['urgent', 'emergency', 'asap', 'hacked', 'crashed', 'broken', 'is down', 'are down', 'site down', 'website down', 'went down', 'gone down', 'not working', 'stopped working', 't working', 't work', 'cannot log in', 'can t log in', 'not able to log in'],
        'complaint' => ['complaint', 'complain', 'unhappy', 'not happy', 'angry', 'disappointed', 'frustrated', 'terrible', 'very bad', 'poor work'],
        'money_or_dates' => ['price', 'pricing', 'cost', 'quote', 'discount', 'invoice', 'refund', 'payment', 'how much', 'extra hour', 'more hour', 'contract', 'promise', 'guarantee', 'extend the deadline', 'move the deadline', 'change the deadline', 'can you finish', 'will it be ready'],
        'person' => ['real person', 'human', 'talk to someone', 'talk to a person', 'speak to', 'call me', 'call back', 'contact me', 'reply to me'],
        'request' => ['i need', 'we need', 'i want', 'we want', 'i would like', 'we would like', 'please add', 'can you', 'could you', 'new request', 'new project', 'new page'],
    ],

    // With one of these, "can you ..." is a question to answer, not a request to record.
    'question_words' => ['what', 'which', 'when', 'where', 'how', 'show', 'status', 'list'],
];
