<?php

/*
 * What an employee can ask for on the Requests page. `dates`: none, one or range. Leave and attendance corrections are
 * not listed: they have their own screens with their own rules (balances, attendance records).
 */
return [
    // A reply is expected within this many working days (the employee's own working days); then the assignee is reminded.
    'reply_working_days' => (int) env('REQUEST_REPLY_DAYS', 2),

    'max_files' => 3,

    'types' => [
        'shift_change' => ['label' => 'Shift change', 'dates' => 'range', 'amount' => false],
        'work_from_home' => ['label' => 'Work from home', 'dates' => 'range', 'amount' => false],
        'overtime' => ['label' => 'Overtime approval', 'dates' => 'one', 'amount' => false],
        'equipment' => ['label' => 'IT or equipment problem', 'dates' => 'none', 'amount' => false],
        'access' => ['label' => 'Access to a system', 'dates' => 'none', 'amount' => false],
        'salary_question' => ['label' => 'Salary question', 'dates' => 'none', 'amount' => false],
        'expense' => ['label' => 'Expense claim', 'dates' => 'one', 'amount' => true],
        'advance' => ['label' => 'Salary advance', 'dates' => 'none', 'amount' => true],
        'letter' => ['label' => 'Letter or certificate', 'dates' => 'none', 'amount' => false],
        'personal_detail' => ['label' => 'Change my personal details', 'dates' => 'none', 'amount' => false],
        'training' => ['label' => 'Training or review', 'dates' => 'none', 'amount' => false],
        'resignation' => ['label' => 'Resignation (give my last working day)', 'dates' => 'one', 'amount' => false],
        'other' => ['label' => 'Something else', 'dates' => 'none', 'amount' => false],
    ],
];
