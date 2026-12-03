<?php

// Appointment letters and employment contracts (see docs/employee-letters/PLAN.md).
// Documents are DRAFTS: the wording has not had a legal review.
return [
    // On for local development, off everywhere else unless switched on deliberately.
    'enabled' => (bool) env('HR_LETTERS_ENABLED', env('APP_ENV') === 'local'),

    // Printed in the header and body. A blank value prints as a highlighted placeholder.
    'company' => [
        'trading_name' => env('HR_COMPANY_NAME', 'DigiKon Solutions'),
        'legal_name' => env('HR_COMPANY_LEGAL_NAME'),
        'registration_no' => env('HR_COMPANY_REGISTRATION_NO'),
        'address' => env('HR_COMPANY_ADDRESS', 'Hajipura, Sialkot, Punjab, Pakistan'),
        'phone' => env('HR_COMPANY_PHONE'),
        'email' => env('HR_COMPANY_EMAIL'),
        'website' => env('HR_COMPANY_WEBSITE', 'digikonsolution.com'),
        'governing_law' => env('HR_GOVERNING_LAW', 'the laws of Pakistan as they apply in Punjab'),
        'courts' => env('HR_COURTS_CITY', 'Sialkot'),
    ],

    // Starting values on the Letters tab; an administrator can change them for each employee.
    // Leave and probation figures follow summaries of the Punjab Labour Code 2026: confirm with a lawyer.
    'defaults' => [
        'currency' => 'PKR',
        'work_location' => 'Company office, Hajipura, Sialkot',
        'working_hours' => '10:00 to 17:00 including a one-hour break, Monday to Saturday',
        'weekly_hours' => 36,
        'pay_day' => 'on or before the 5th day of the following month',
        'probation_months' => 3,
        'notice_probation_days' => 7,
        'notice_confirmed_days' => 30,
        'annual_leave' => 18,
        'casual_leave' => 10,
        'sick_leave' => 8,
        'non_solicit_months' => 12,
        'accept_within_days' => 7,
    ],

    'max_probation_months' => 3,

    'currencies' => [
        'PKR' => 'Pakistani Rupees',
        'USD' => 'US Dollars',
        'GBP' => 'Pounds Sterling',
        'EUR' => 'Euros',
        'AED' => 'UAE Dirhams',
    ],

    'departments' => [
        'ghl' => 'GoHighLevel (GHL)',
        'web' => 'Web',
        'ads' => 'Advertising',
        'software' => 'Software',
        'design' => 'Design',
        'qa' => 'QA',
        'other' => 'General',
    ],
];
