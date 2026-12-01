<?php

namespace App\Services\Letters;

use App\Models\EmployeeLetterDetail;
use App\Models\User;
use Illuminate\Support\Carbon;

/** Collects what a document needs from the employee profile and the Letters tab, and says what is missing. */
class EmployeeLetterData
{
    /** The company and signatory fields are usually the same for everyone, so the last values typed are reused. */
    private const SHARED = ['company_legal_name', 'company_registration_no', 'company_phone', 'company_email', 'signatory_name', 'signatory_title'];

    /**
     * The Letters tab fields. Order of preference: saved for this employee, then (company and signatory
     * only) the last value saved for anyone, then the company default.
     *
     * @return array<string, mixed>
     */
    public function details(User $employee): array
    {
        $filled = fn (mixed $value): bool => $value !== null && $value !== '';
        $saved = array_filter(EmployeeLetterDetail::query()->where('user_id', $employee->id)->first()?->details ?? [], $filled);
        $blank = array_fill_keys(EmployeeLetterDetail::FIELDS, null);
        $defaults = array_intersect_key((array) config('letters.defaults'), $blank);
        foreach (['legal_name', 'registration_no', 'phone', 'email'] as $key) {
            $defaults["company_{$key}"] = config("letters.company.{$key}");
        }

        $shared = [];
        if (array_diff(self::SHARED, array_keys($saved)) !== []) {
            foreach (EmployeeLetterDetail::query()->latest('updated_at')->latest('id')->limit(25)->get() as $record) {
                $shared += array_filter(array_intersect_key($record->details ?? [], array_flip(self::SHARED)), $filled);
            }
        }

        return array_merge($blank, $defaults, $shared, $saved);
    }

    /** One responsibility per line; typed bullets or numbers are dropped. @return list<string> */
    public function responsibilities(array $details): array
    {
        $lines = preg_split('/\R/u', (string) ($details['responsibilities'] ?? '')) ?: [];
        $lines = array_map(fn (string $line): string => trim((string) preg_replace('/^\s*(?:[-–•*]|\d{1,2}[.)])\s+/u', '', $line)), $lines);

        return array_values(array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    /**
     * Everything that must be filled in before a document can be made.
     *
     * @return list<array{field: string, label: string, tab: string}>
     */
    public function missing(User $employee, ?array $details = null): array
    {
        $employee->loadMissing('employeeProfile.teamLead');
        $p = $employee->employeeProfile;
        $details ??= $this->details($employee);

        $checks = [
            ['father_name', 'Father’s name', 'personal', $p?->father_name],
            ['cnic', 'CNIC', 'personal', $p?->cnic],
            ['current_address', 'Current address', 'personal', $p?->current_address],
            ['city', 'City', 'personal', $p?->city],
            ['department', 'Department', 'professional', $p?->department],
            ['employment_type', 'Employment type', 'employment', $p?->employment_type],
            ['join_date', 'Join date', 'employment', $p?->join_date],
            ['designation', 'Job title', 'letters', $details['designation']],
            ['monthly_salary', 'Monthly salary', 'letters', $details['monthly_salary']],
            ['reports_to', 'Reports to', 'letters', $details['reports_to'] ?: $p?->teamLead?->name],
            ['signatory_name', 'Signatory name', 'letters', $details['signatory_name']],
            ['signatory_title', 'Signatory job title', 'letters', $details['signatory_title']],
        ];

        return array_values(array_map(
            fn (array $check): array => ['field' => $check[0], 'label' => $check[1], 'tab' => $check[2]],
            array_filter($checks, fn (array $check): bool => blank($check[3])),
        ));
    }

    /** Reasons a document cannot be made even though the fields are filled. @return list<string> */
    public function blockers(User $employee): array
    {
        $type = $employee->employeeProfile?->employment_type;

        return $type !== null && $type !== 'full_time'
            ? ['Only the full-time wording has been written. Part-time and fixed-term documents are not available yet.']
            : [];
    }

    /** Things worth checking that do not stop a document. @return list<string> */
    public function warnings(User $employee, ?array $details = null): array
    {
        $details ??= $this->details($employee);
        $p = $employee->employeeProfile;
        $warnings = [];

        if ($p?->join_date && $p->probation_end_date) {
            $letterEnd = $this->probationEnd($p->join_date, (int) $details['probation_months']);
            if (! $p->probation_end_date->isSameDay($letterEnd)) {
                $warnings[] = 'The Employment tab says probation ends '.$p->probation_end_date->format('j F Y')
                    .', but the documents will say '.$letterEnd->format('j F Y').' (join date plus the probation months).';
            }
        }

        if ($this->responsibilities($details) === []) {
            $warnings[] = 'No roles and responsibilities are added, so the documents have no such section.';
        }
        $left = array_keys(array_filter([
            'office phone' => $details['company_phone'],
            'HR email' => $details['company_email'],
            'registered legal name' => $details['company_legal_name'],
            'registration number' => $details['company_registration_no'],
        ], fn (mixed $value): bool => blank($value)));
        if ($left !== []) {
            $warnings[] = 'Not filled in, so left out of the documents: '.implode(', ', $left).'.';
        }

        return $warnings;
    }

    /** Call only when missing() and blockers() are empty. */
    public function values(User $employee): LetterValues
    {
        $employee->loadMissing('employeeProfile.teamLead');
        $p = $employee->employeeProfile;
        $d = $this->details($employee);

        $issue = $d['issue_date'] ? Carbon::parse($d['issue_date']) : now();
        $acceptBy = $d['accept_by'] ? Carbon::parse($d['accept_by']) : $issue->copy()->addDays((int) config('letters.defaults.accept_within_days'));
        $salary = (int) $d['monthly_salary'];
        $currency = (string) $d['currency'];
        $months = (int) $d['probation_months'];
        $method = trim((string) ($p->payment_method ?: 'bank transfer'));
        $name = trim($employee->name);
        $code = (string) $p->employee_code;

        $trading = (string) config('letters.company.trading_name');
        $legal = trim((string) $d['company_legal_name']);
        $registration = trim((string) $d['company_registration_no']);

        $values = [
            'letter.reference' => "DKS/HR/{$issue->year}/{$code}",
            'contract.reference' => "DKS/EC/{$issue->year}/{$code}",
            'letter.issue_date' => $issue->format('j F Y'),
            'letter.accept_by' => $acceptBy->format('j F Y'),
            'employee.title_name' => trim(($d['salutation'] ?? '').' '.$name),
            'employee.full_name' => $name,
            'employee.first_name' => rtrim(strtok($name, ' ') ?: $name, '.,'),
            'employee.father_name' => (string) $p->father_name,
            'employee.cnic' => (string) $p->cnicFormatted(),
            'employee.code' => $code,
            'employee.address' => rtrim(preg_replace('/\s+/', ' ', trim((string) $p->current_address)), ' ,.'),
            'employee.city' => rtrim(trim((string) $p->city), ' ,.'),
            'job.designation' => (string) $d['designation'],
            'job.department' => (string) (config('letters.departments')[$p->department] ?? $p->department),
            'job.employment_type' => 'Full time',
            'job.start_date' => $p->join_date->format('j F Y'),
            'job.probation_months' => $months.' '.($months === 1 ? 'month' : 'months'),
            'job.probation_end_date' => $this->probationEnd($p->join_date, $months)->format('j F Y'),
            'job.reports_to' => (string) ($d['reports_to'] ?: $p->teamLead?->name),
            'job.location' => (string) $d['work_location'],
            'job.working_hours' => (string) $d['working_hours'],
            'job.weekly_hours' => (string) $d['weekly_hours'],
            'terms.notice_probation' => $this->counted((int) $d['notice_probation_days'], 'day'),
            'terms.notice_confirmed' => $this->counted((int) $d['notice_confirmed_days'], 'day'),
            'terms.annual_leave' => (string) $d['annual_leave'],
            'terms.casual_leave' => (string) $d['casual_leave'],
            'terms.sick_leave' => (string) $d['sick_leave'],
            'terms.non_solicit_months' => $this->counted((int) $d['non_solicit_months'], 'month'),
            'pay.salary' => "{$currency} ".number_format($salary),
            'pay.salary_words' => (config('letters.currencies')[$currency] ?? $currency).' '.NumberWords::of($salary).' only',
            'pay.method' => in_array(mb_strtolower($method), ['bank transfer', 'cash', 'cheque'], true) ? mb_strtolower($method) : $method,
            'pay.pay_day' => (string) $d['pay_day'],
            'signatory.name' => (string) $d['signatory_name'],
            'signatory.title' => (string) $d['signatory_title'],
        ];
        foreach ((array) config('letters.company') as $key => $value) {
            $values["company.{$key}"] = (string) $value;
        }
        $values['company.legal_name'] = $legal !== '' ? $legal : $trading;
        // ", trading as …, registration number …" — only the parts that have been supplied.
        $values['company.identity'] = ($legal !== '' && $legal !== $trading ? ", trading as {$trading}" : '')
            .($registration !== '' ? ", registration number {$registration}" : '');
        $values['company.phone'] = trim((string) $d['company_phone']);
        $values['company.email'] = trim((string) $d['company_email']);
        foreach ($this->responsibilities($d) as $index => $duty) {
            $values['duty.'.($index + 1)] = $duty;
        }

        return new LetterValues($values, ['company.identity']);
    }

    /** The onboarding checklist needs no job or salary details. The employee must already have a profile (for the code). */
    public function onboardingValues(User $employee): LetterValues
    {
        $p = $employee->employeeProfile;
        $d = $this->details($employee);
        $code = (string) $p->employee_code;

        $values = [
            'onboarding.reference' => 'DKS/ON/'.now()->year."/{$code}",
            'onboarding.app_url' => rtrim((string) config('app.frontend_url'), '/'),
            'onboarding.api_url' => rtrim((string) config('app.url'), '/').'/api',
            'onboarding.install_url' => (string) config('activity.extension_install_url'),
            'letter.issue_date' => now()->format('j F Y'),
            'employee.full_name' => trim($employee->name),
            'employee.code' => $code,
            'employee.email' => (string) $employee->email,
            'job.start_date' => $p->join_date?->format('j F Y') ?? 'To be confirmed',
        ];
        foreach ((array) config('letters.company') as $key => $value) {
            $values["company.{$key}"] = (string) $value;
        }
        $values['company.phone'] = trim((string) $d['company_phone']);
        $values['company.email'] = trim((string) $d['company_email']);

        return new LetterValues($values);
    }

    /** The last day of probation: three months from 15 January ends on 14 April. */
    private function probationEnd(\DateTimeInterface $join, int $months): Carbon
    {
        return Carbon::instance($join)->addMonthsNoOverflow($months)->subDay();
    }

    /** "seven (7) days" */
    private function counted(int $number, string $unit): string
    {
        return NumberWords::of($number)." ({$number}) {$unit}".($number === 1 ? '' : 's');
    }
}
