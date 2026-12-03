<?php

/*
| What the assistant is, for agency owners and clients: the things it can start, what it never does, and its free how-to
| answers. One place to read its definition (also written out in docs/assistant-bot.md) and to change its wording.
|
| Everything here works by plain rules: no AI, no cost, nothing leaves the system. The assistant never creates anything
| by itself: it asks questions, shows what will be sent, and the person presses the button. What is created goes through
| the same requests, checks and permissions as the normal screens.
|
| A rule is a set of words that must all appear, in any order (see config/chatbot.php).
*/

return [
    // Things the assistant can help create. "roles" are those offered it.
    'flows' => [
        'ticket' => [
            'roles' => ['agency_owner', 'agency_client'], 'title' => 'Create a ticket', 'hint' => 'Work on one of your projects',
            'rules' => ['create ticket', 'new ticket', 'add ticket', 'make ticket', 'raise ticket', 'open new ticket', 'create task', 'new task', 'add task'],
        ],
        'project' => [
            'roles' => ['agency_owner', 'agency_client'], 'title' => 'Start a project', 'hint' => 'Something new to be built',
            'rules' => ['create project', 'new project', 'start project', 'add project', 'make project', 'begin project'],
        ],
        'support' => [
            'roles' => ['agency_owner', 'agency_client'], 'title' => 'Get help from support', 'hint' => 'Something is broken, or you need a hand',
            'rules' => ['support ticket', 'get help', 'need help', 'contact support', 'talk support', 'speak support', 'talk someone', 'talk to person', 'contact admin', 'ask admin', 'help from admin', 'report problem', 'report bug', 'report issue', 'something broken', 'not working', 'site down', 'website down'],
        ],
        'request' => [
            'roles' => ['agency_owner'], 'title' => 'Ask for more', 'hint' => 'Hours, an employee, renewal or upgrade',
            'rules' => ['request more hour', 'need more hour', 'buy more hour', 'add more hour', 'request employee', 'need employee', 'new employee', 'another employee', 'extra employee', 'more employee', 'another developer', 'another designer', 'another person', 'more people', 'ask more hour', 'extra hour', 'more hour for', 'request renewal', 'renew contract', 'renew plan', 'upgrade plan', 'request upgrade'],
        ],
    ],

    // A message starting with one of these asks for a change the assistant never makes.
    'never_does' => ['assign', 'reassign', 'delete', 'remove', 'cancel', 'close', 'change', 'move', 'send', 'approve', 'reject', 'confirm', 'reopen'],

    'cannot' => [
        'Change, assign, approve or delete work',
        'Decide prices, hours, dates or contracts',
        'Create anything before you press the button',
        'See work that is not yours',
    ],

    /*
    | Free how-to answers. "link" is a page of this app; "flow" offers to start one of the flows above. "{support_hours}"
    | is filled in from the support settings. A topic may be limited to some roles.
    */
    'help' => [
        'help_ticket' => [
            'title' => 'How to create a ticket', 'rules' => ['how create ticket', 'how add ticket', 'how make ticket', 'how raise ticket', 'how open ticket', 'how new ticket', 'how create task'],
            'text' => 'A ticket is one piece of work on a project. Choose the project, say what is needed and estimate the hours. I can take you through it, or you can use Project tickets.',
            'flow' => 'ticket', 'link' => ['Project tickets', '/agency/tickets'],
        ],
        'help_project' => [
            'title' => 'How to start a project', 'rules' => ['how create project', 'how start project', 'how add project', 'how new project'],
            'text' => 'Say what you want to achieve, choose the services and an employee, and send it. Our team then plans the dates.',
            'flow' => 'project', 'link' => ['New project', '/agency/projects/new'],
        ],
        'help_support' => [
            'title' => 'How to get help from support', 'rules' => ['how support ticket', 'how get help', 'how report problem', 'how contact admin', 'how contact support'],
            'text' => 'Send a support ticket when something is broken or you need a hand. Replies appear on the ticket and you get a notification. For something important that is down right now, choose "Critical incident".',
            'flow' => 'support', 'link' => ['Your support tickets', '/agency/support'],
        ],
        'help_hours' => [
            'title' => 'Support hours', 'rules' => ['support hour', 'working hour', 'office hour', 'when open', 'when available', 'when reply', 'response time'],
            'text' => 'The support team works {support_hours}. You can send tickets and requests at any time; outside these hours they wait for the team. How fast a ticket is answered depends on its priority.',
            'flow' => 'support',
        ],
        'help_priority' => [
            'title' => 'What the priorities mean', 'rules' => ['priority mean', 'what priority', 'which priority', 'priority level'],
            'text' => 'P1 Critical: something important is down now. P2 High: broken or losing business. P3 Normal: ordinary work. P4 Low: can wait.',
        ],
        'help_review' => [
            'title' => 'Reviewing finished work', 'rules' => ['how approve', 'how review', 'approve work', 'how accept work'],
            'text' => 'When a ticket is ready for your review, open it, check the work, then approve it or ask for changes. It also appears in your Today list.',
            'link' => ['Project tickets', '/agency/tickets'],
        ],
        'help_employee' => [
            'title' => 'Getting more employees or hours', 'rules' => ['how get employee', 'how add employee', 'how request employee', 'how more hour', 'how renew', 'how upgrade'],
            'text' => 'Ask for more hours, another employee, a renewal or an upgrade, and the team will answer you. Nothing is charged by asking.',
            'flow' => 'request', 'link' => ['Employees', '/agency/employees'], 'roles' => ['agency_owner'],
        ],
        'help_clients' => [
            'title' => 'Adding a client', 'rules' => ['how add client', 'how invite', 'how new client', 'add new client'],
            'text' => 'Open Clients and add them. They receive an invitation to set their password.',
            'link' => ['Clients', '/agency/clients'], 'roles' => ['agency_owner'],
        ],
        'help_emp_timer' => [
            'title' => 'How to track your time', 'rules' => ['how timer', 'how start timer', 'how track time', 'how log time', 'how log hour', 'how stop timer'], 'roles' => ['employee'],
            'text' => 'Press Start timer on a ticket that is in progress. Only one timer runs at a time and it stops by itself when the ticket changes status. You can also log time by hand for the last 14 days, and change your own entry for 48 hours.',
            'link' => ['Your time', '/my-work/time'],
        ],
        'help_emp_review' => [
            'title' => 'How to send work for review', 'rules' => ['how send review', 'how submit work', 'how finish ticket', 'how deliver', 'how complete ticket', 'how send ticket'], 'roles' => ['employee'],
            'text' => 'Open the ticket and choose Send to review. If the ticket has a work order, fill in the Delivery part first: what you did and at least one link to what you delivered. Only the client can approve it.',
            'link' => ['Your tickets', '/my-work/tickets'],
        ],
        'help_emp_blocked' => [
            'title' => 'Blocked, or a question for the client', 'rules' => ['how blocked', 'how mark blocked', 'how ask client', 'how question client', 'how stuck', 'how ask question'], 'roles' => ['employee'],
            'text' => 'On the ticket choose Mark blocked (say why) or Ask client (write your question). Both need a short comment. Unblock the ticket when you can carry on.',
            'link' => ['Your tickets', '/my-work/tickets'],
        ],
        'help_emp_hours' => [
            'title' => 'Asking for more hours', 'rules' => ['how more hour', 'how extra hour', 'how request hour', 'need more hour', 'how longer ticket', 'ticket take longer'], 'roles' => ['employee'],
            'text' => 'Open the ticket, find Hours and ask for extra hours with a reason. The agency owner or client approves or declines, and the dates are planned again if they approve.',
            'link' => ['Your tickets', '/my-work/tickets'],
        ],
        'help_emp_project' => [
            'title' => 'Starting and finishing a project', 'rules' => ['how start project', 'how finish project', 'how project done', 'how mark project', 'how complete project'], 'roles' => ['employee'],
            'text' => 'Start project is available when the schedule is confirmed and you have no other project in progress. Mark done is available when no tickets are left open.',
            'link' => ['Your projects', '/my-work/projects'],
        ],
        'help_emp_week' => [
            'title' => 'Your week and your queue', 'rules' => ['how week planner', 'how queue', 'how schedule work', 'how planned', 'who decide order'], 'roles' => ['employee'],
            'text' => 'The agency decides the order of your projects and the dates follow from it. See what is planned for each day in the Week page. You cannot change the order yourself.',
            'link' => ['Your week', '/my-work/week'],
        ],        'help_password' => [
            'title' => 'Passwords and access', 'rules' => ['my password', 'change password', 'forgot password', 'reset password', 'how password', 'how login', 'forgot login', 'share access'],
            'text' => 'Change your own password in My profile. Never type passwords or keys into tickets or messages; the team will arrange a safe way to share access.',
            'link' => ['My profile', '/profile'], 'roles' => ['agency_owner', 'agency_client', 'agency_member', 'employee'],
        ],
        'help_notifications' => [
            'title' => 'Notifications and email', 'rules' => ['notification', 'email setting', 'stop email', 'too many email'],
            'text' => 'Choose what reaches you in the app and by email in Notification settings.',
            'link' => ['Notification settings', '/settings/notifications'], 'roles' => ['agency_owner', 'agency_client', 'agency_member', 'employee'],
        ],
    ],
];
