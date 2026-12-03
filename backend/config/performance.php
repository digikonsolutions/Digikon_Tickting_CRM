<?php

/*
| Employee performance reviews (App\Services\Performance\*). Off unless switched on: scoring people is sensitive, so a legal
| or HR check and an update of the monitoring notice should come before the first real use.
|
| The score is computed by plain rules from data already kept (attendance, ticket dates, ticket reviews, logged time, agency
| ratings). AI only writes a draft about the numbers; a person reviews it. Nothing here decides pay: the bonus label is advice
| that an administrator approves or declines. Change the numbers below to change how people are weighed.
*/

return [
    'enabled' => filter_var(env('PERFORMANCE_REVIEWS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // How much each part counts. Parts with too little data are left out and the rest share the weight.
    'weights' => ['reliability' => 25, 'delivery' => 25, 'quality' => 20, 'estimating' => 10, 'activity' => 10, 'client' => 10],

    // The fewest data points a part needs before it is scored (days, tickets, reviews, ratings).
    'min_points' => ['reliability' => 5, 'delivery' => 3, 'quality' => 3, 'estimating' => 3, 'activity' => 5, 'client' => 1],

    // A score needs at least this many scored parts; fewer says "not enough data" instead of a number.
    'min_parts' => 2,

    // Days after joining that are not scored, so a new joiner is not compared with the rest.
    'new_joiner_days' => 14,

    // Agency ratings are sparse, so they are read over this many trailing days.
    'client_window_days' => 90,

    // Confidence labels: "high" needs this many scored parts and data points in all, "medium" needs the lower pair.
    'confidence' => ['high' => ['parts' => 4, 'points' => 20], 'medium' => ['parts' => 3, 'points' => 8]],

    /*
    | Bonus advice. An employee is "eligible" when the score is at least "min_score" for "months" months in a row with
    | enough confidence and no more than "max_late_share" of attended days late; "review" when close; otherwise "not
    | eligible". Tiers give the suggested amount in whole minor units of the billing currency (null until management sets
    | one): the system never invents an amount. An administrator decides.
    */
    'bonus' => [
        'policy_version' => 'v1',
        'min_score' => 80,
        'review_from' => 70,
        'months' => 2,
        'min_confidence' => 'medium',
        'max_late_share' => 0.2,
        'tiers' => [
            ['from' => 90, 'key' => 'high', 'label' => 'High', 'amount_minor' => null],
            ['from' => 80, 'key' => 'standard', 'label' => 'Standard', 'amount_minor' => null],
        ],
    ],
];
