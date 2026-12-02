<?php

/*
| Who should take a new ticket, decided by plain rules: no AI and nothing leaves the system. Read by
| App\Services\TicketSuggestions. Change a number or a word here to change what is suggested.
*/

return [
    // How many projects are offered, best first.
    'limit' => 5,
    // Free time and leave are looked at from today over this many calendar days.
    'window_days' => 7,

    'points' => [
        'same_service' => 40,   // the project asks for the chosen service
        'word' => 5,            // each word of the request also found in the project's title, description or services
        'word_max' => 25,
        'skill' => ['beginner' => 10, 'intermediate' => 15, 'expert' => 20],
        'skill_max' => 30,
        'free_time' => 20,      // given in proportion to the free share of the window
        'open_ticket' => -2,    // each open ticket the employee already has for this agency
        'open_ticket_max' => -10,
        'partly_available' => -10,
        'unavailable' => -50,
        'away_today' => -60,
        'away_soon' => -10,
    ],

    // A first choice is called clear only when it matches the request and leads the next one by at least this much.
    'clear_lead' => 10,

    // Support tickets (App\Services\Support\AssigneeSuggestions): who on the staff should take one.
    'support' => [
        'points' => [
            'same_agency' => 40,     // already assigned to the ticket's agency
            'department' => 15,      // their department does this service
            // The same two for services the shared team does (config/support.php team_services): the right department
            // matters far more than already working with the agency, whose dedicated employee does other work.
            'team_department' => 60,
            'team_same_agency' => 5,
            'similar' => 3,          // each finished ticket of the same service or type
            'similar_max' => 15,
            'capability' => 30,      // holds the capability the ticket's team needs
            'open_ticket' => -4,     // each unfinished support ticket they own
            'urgent_ticket' => -4,   // on top, for each of those that is urgent
            'load_max' => -24,
        ],
        // Which employee departments do each service (a key of config/support.php services).
        'departments' => ['ghl' => ['ghl'], 'ai' => ['ghl', 'software'], 'n8n_api' => ['software', 'ghl'], 'website_funnel' => ['web', 'ghl', 'design'], 'web' => ['web', 'software', 'design'], 'meta_ads' => ['ads'], 'google_ads' => ['ads']],
        // A ticket team (config/support.php types) that needs a particular staff capability.
        'team_capability' => ['finance' => 'finance', 'delivery_manager' => 'delivery_manager'],
    ],

    // Words that say nothing about which project a request belongs to.
    'ignored_words' => [
        'the', 'and', 'for', 'with', 'from', 'that', 'this', 'our', 'your', 'are', 'was', 'not', 'but', 'can', 'will', 'need', 'needs',
        'please', 'new', 'add', 'make', 'create', 'update', 'change', 'fix', 'set', 'setup', 'project', 'ticket', 'client', 'work',
        'when', 'what', 'who', 'how', 'into', 'have', 'has', 'should', 'would', 'some', 'more', 'all', 'any', 'its', 'their',
    ],

    // Words of a skill's name that say too little to match a request on their own.
    'ignored_skill_words' => ['configuration', 'development', 'developer', 'management', 'specialist', 'expert', 'skills'],

    // Words in a request that point to a work type (a key of config/ticket_templates.php), which brings its starting
    // checklist. Each word found counts once; the type with the most wins and an earlier type wins a tie.
    'work_type_words' => [
        'workflow_fix' => ['workflow not', 'workflow is broken', 'automation not', 'automation is broken', 'not triggering', 'stopped sending'],
        'workflow_build' => ['workflow', 'automation', 'follow up', 'follow-up', 'trigger'],
        'funnel_page' => ['funnel', 'landing page', 'opt-in', 'sales page'],
        'website_page' => ['website', 'web page', 'webpage', 'home page', 'homepage'],
        'form_survey' => ['form', 'survey', 'quiz'],
        'email_template' => ['email template', 'newsletter'],
        'sms_template' => ['sms', 'text message'],
        'pipeline_change' => ['pipeline', 'stage', 'opportunity'],
        'custom_field_tag' => ['custom field', 'tag', 'tags'],
        'calendar_setup' => ['calendar', 'booking', 'appointment'],
        'integration' => ['integration', 'webhook', 'zapier', 'api', 'n8n', 'connect to'],
        'domain_email_auth' => ['dns', 'domain', 'spf', 'dkim', 'dmarc'],
        'a2p_compliance' => ['a2p', '10dlc', 'compliance'],
        'import_migration' => ['import', 'migration', 'migrate'],
        'reporting' => ['report', 'reporting', 'dashboard'],
        'training_handover' => ['training', 'handover', 'walkthrough'],
        'qa_testing' => ['testing', 'quality check'],
        'bug_fix' => ['bug', 'broken', 'error', 'not working'],
    ],

    // How long one ticket of each work type usually takes, in hours. The ticket helper starts its estimate here, so
    // change these to match what your own team really needs.
    'usual_hours' => [
        'workflow_build' => 4, 'workflow_fix' => 1.5, 'funnel_page' => 4, 'website_page' => 3, 'form_survey' => 2,
        'email_template' => 2, 'sms_template' => 0.5, 'pipeline_change' => 1, 'custom_field_tag' => 0.5, 'calendar_setup' => 2,
        'integration' => 4, 'domain_email_auth' => 1.5, 'a2p_compliance' => 2, 'import_migration' => 4, 'reporting' => 3,
        'qa_testing' => 2, 'training_handover' => 1.5, 'bug_fix' => 1.5, 'other' => 2,
    ],

    // An agency's own usual hours for a work type (App\Services\AgencyUsualHours) are used once it has this many finished
    // tickets of that type with time logged; below that the general table above applies.
    'agency_hours' => ['min_tickets' => 5],

    // "Already asked?" (App\Services\SimilarTickets): a ticket is shown as similar when it shares at least this many telling
    // words with the new one and those words are at least this share of the shorter text. At most "limit" are shown,
    // looking at the newest "look_at" open tickets.
    'similar' => ['min_shared' => 3, 'share' => 0.6, 'limit' => 3, 'look_at' => 200],

    // An estimate above this many hours is a lot for one ticket: the form suggests splitting it.
    'split_hours' => 8,

    // Any of these suggests "high" priority. "urgent" is never suggested: a person chooses it.
    'high_priority_words' => ['urgent', 'asap', 'immediately', 'broken', 'not working', 'is down', 'went down', 'cannot', "can't", 'losing'],
];
