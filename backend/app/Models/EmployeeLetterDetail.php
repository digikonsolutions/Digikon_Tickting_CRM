<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What an administrator typed on an employee's Letters tab. Everything, including the salary, is stored
 * as one encrypted value.
 */
class EmployeeLetterDetail extends Model
{
    public const FIELDS = [
        'salutation', 'designation', 'reports_to', 'monthly_salary', 'currency', 'pay_day',
        'work_location', 'working_hours', 'weekly_hours', 'probation_months', 'notice_probation_days',
        'notice_confirmed_days', 'annual_leave', 'casual_leave', 'sick_leave', 'non_solicit_months',
        'issue_date', 'accept_by', 'signatory_name', 'signatory_title', 'responsibilities',
        'company_legal_name', 'company_registration_no', 'company_phone', 'company_email',
    ];

    protected $fillable = ['user_id', 'details', 'updated_by'];

    protected $hidden = ['details'];

    protected function casts(): array
    {
        return ['details' => 'encrypted:array'];
    }
}
