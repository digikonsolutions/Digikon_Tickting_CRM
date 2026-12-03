<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The Letters tab. Every field may be left blank and filled in later; admin only (see routes/api.php). */
class AdminUpdateLetterDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $text = fn (int $max): array => ['sometimes', 'nullable', 'string', "max:{$max}", 'not_regex:/[\x00-\x1F\x7F]/u'];
        $number = fn (int $min, int $max): array => ['sometimes', 'nullable', 'integer', "min:{$min}", "max:{$max}"];

        return [
            'salutation' => ['sometimes', 'nullable', Rule::in(['Mr.', 'Ms.'])],
            'designation' => $text(100),
            'reports_to' => $text(120),
            'monthly_salary' => $number(1, 999_999_999),
            'currency' => ['sometimes', 'nullable', Rule::in(array_keys((array) config('letters.currencies')))],
            'pay_day' => $text(120),
            'work_location' => $text(200),
            'working_hours' => $text(120),
            'weekly_hours' => $number(1, 60),
            'probation_months' => $number(1, (int) config('letters.max_probation_months')),
            'notice_probation_days' => $number(1, 90),
            'notice_confirmed_days' => $number(1, 180),
            'annual_leave' => $number(0, 60),
            'casual_leave' => $number(0, 60),
            'sick_leave' => $number(0, 60),
            'non_solicit_months' => $number(1, 24),
            'issue_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'accept_by' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.($this->input('issue_date') ?: now()->toDateString())],
            'signatory_name' => $text(120),
            'signatory_title' => $text(100),
            // One per line, so new lines and tabs are allowed here. The total is capped so that the
            // encrypted value always fits its database column.
            'responsibilities' => ['sometimes', 'nullable', 'string', 'max:5000','not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', function (string $attribute, mixed $value, \Closure $fail): void {
                $lines = array_filter(array_map('trim', preg_split('/\R/u', (string) $value) ?: []));
                if (count($lines) > 30) {
                    $fail('Add at most 30 responsibilities, one per line.');
                }
                if (array_filter($lines, fn (string $line): bool => mb_strlen($line) > 400) !== []) {
                    $fail('Keep each responsibility under 400 characters.');
                }
            }],
            'company_legal_name' => $text(160),
            'company_registration_no' => $text(60),
            'company_phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9][0-9\s\-()]{6,19}$/'],
            'company_email' => ['sometimes', 'nullable', 'email', 'max:254'],
        ];
    }

    public function messages(): array
    {
        return [
            'monthly_salary.integer' => 'Enter the monthly salary as a whole number, without commas.',
            'probation_months.max' => 'Probation cannot be longer than :max months.',
            'accept_by.after_or_equal' => 'The acceptance date cannot be before the issue date.',
            'company_phone.regex' => 'Enter a valid phone number, for example +92 300 1234567.',
        ];
    }
}
