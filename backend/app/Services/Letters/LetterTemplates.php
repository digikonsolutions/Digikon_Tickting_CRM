<?php

namespace App\Services\Letters;

/**
 * Wording of the two employee documents. This is the single source of the text: the PDF and Word writers
 * both read it, so the two files can never say different things.
 *
 * The wording has NOT been reviewed by a lawyer. Approved design and the reasons behind it:
 * docs/employee-letters/PLAN.md. Inline syntax: {{field.name}} is a value, **text** is bold.
 */
final class LetterTemplates
{
    public const TYPES = ['appointment-letter', 'employment-contract'];

    /**
     * @param  int  $duties  how many roles and responsibilities to list ({{duty.1}} …); none leaves the section out
     * @return array{key: string, name: string, reference: string, blocks: list<array<string, mixed>>}
     */
    public static function get(string $type, int $duties = 0): array
    {
        $items = array_map(fn (int $n): string => "{{duty.{$n}}}", $duties > 0 ? range(1, $duties) : []);

        return match ($type) {
            'appointment-letter' => self::appointmentLetter($items),
            'employment-contract' => self::employmentContract($items),
        };
    }

    /**
     * @param  list<string>  $duties
     * @return array<string, mixed>
     */
    private static function appointmentLetter(array $duties): array
    {
        return [
            'key' => 'appointment-letter',
            'name' => 'Appointment Letter',
            'reference' => '{{letter.reference}}',
            'blocks' => [
                ['type' => 'meta', 'rows' => [['Reference', '{{letter.reference}}'], ['Date', '{{letter.issue_date}}']]],
                ['type' => 'address', 'lines' => [
                    '**{{employee.title_name}}**',
                    'Father’s name: {{employee.father_name}}',
                    'CNIC: {{employee.cnic}}',
                    '{{employee.address}}, {{employee.city}}',
                ]],
                ['type' => 'title', 'text' => 'Letter of Appointment', 'sub' => '{{job.designation}} · {{job.department}} department'],
                self::p('Dear {{employee.first_name}},'),
                // Plain wording: the letter says "we" and "our"; only the contract defines "the Company".
                self::p('We are pleased to appoint you as **{{job.designation}}** at {{company.trading_name}}. We were impressed by what you can bring to the team and look forward to working with you. The main terms of your appointment are set out below.'),
                self::h('Your appointment'),
                ['type' => 'terms', 'rows' => [
                    ['Position', '{{job.designation}}'],
                    ['Employee code', '{{employee.code}}'],
                    ['Department', '{{job.department}}'],
                    ['Employment type', '{{job.employment_type}}'],
                    ['Date of joining', '{{job.start_date}}'],
                    ['Reporting to', '{{job.reports_to}}'],
                    ['Place of work', '{{job.location}}'],
                    ['Working hours', '{{job.working_hours}} ({{job.weekly_hours}} hours a week)'],
                    ['Probation', '{{job.probation_months}}, ending {{job.probation_end_date}}'],
                ]],
                ...($duties === [] ? [] : [self::h('Roles and responsibilities'), ['type' => 'bullets', 'items' => $duties]]),
                self::h('Salary'),
                self::pay(),
                self::p('In words: {{pay.salary_words}} per month. Salary is paid by {{pay.method}} {{pay.pay_day}}, after income tax and any other deductions required by law.'),
                self::h('Conditions of this appointment'),
                ['type' => 'bullets', 'items' => [
                    'This appointment depends on satisfactory checks of your identity, qualifications and previous employment, and on the originals being produced when requested.',
                    'During probation either party may end the employment by giving {{terms.notice_probation}} written notice, or salary in lieu of notice. After confirmation the notice period is {{terms.notice_confirmed}}.',
                    'We will tell you in writing, before probation ends, whether your employment is confirmed. Probation does not exceed three months.',
                    'You must keep our information and our clients’ information confidential, during and after your employment.',
                    'Your employment is also governed by the Employment Contract and our policies in force from time to time. If this letter and the contract differ, the contract applies.',
                ]],
                self::p('Please confirm your acceptance by signing a copy of this letter and returning it by **{{letter.accept_by}}**. After that date this offer lapses unless we extend it in writing.'),
                self::p('Welcome to {{company.trading_name}}.'),
                ['type' => 'signatures', 'parties' => [
                    ['heading' => 'For {{company.trading_name}}', 'fields' => [['Name', '{{signatory.name}}'], ['Designation', '{{signatory.title}}'], ['Signature', ''], ['Date', '']]],
                    ['heading' => 'Accepted by the employee', 'intro' => 'I have read and understood this letter and accept the appointment on these terms.', 'fields' => [['Name', '{{employee.full_name}}'], ['CNIC', '{{employee.cnic}}'], ['Signature', ''], ['Date', '']]],
                ]],
            ],
        ];
    }

    /**
     * @param  list<string>  $duties
     * @return array<string, mixed>
     */
    private static function employmentContract(array $duties): array
    {
        return [
            'key' => 'employment-contract',
            'name' => 'Employment Contract',
            'reference' => '{{contract.reference}}',
            'blocks' => [
                ['type' => 'title', 'text' => 'Employment Contract', 'sub' => '{{job.designation}} · Reference {{contract.reference}}'],
                self::p('This Employment Contract (the “Contract”) is made on **{{letter.issue_date}}** between:'),
                ['type' => 'terms', 'rows' => [
                    ['The Company', '**{{company.legal_name}}**{{company.identity}}, with its office at {{company.address}}.'],
                    ['The Employee', '**{{employee.full_name}}**, father’s name {{employee.father_name}}, holder of CNIC {{employee.cnic}}, residing at {{employee.address}}, {{employee.city}}.'],
                ]],
                self::p('The Company and the Employee are each a “party” and together the “parties”. They agree as follows.'),
                self::h('Summary of key terms'),
                ['type' => 'terms', 'rows' => [
                    ['Position', '{{job.designation}}, {{job.department}} department'],
                    ['Employee code', '{{employee.code}}'],
                    ['Employment type', '{{job.employment_type}}'],
                    ['Commencement date', '{{job.start_date}}'],
                    ['Probation', '{{job.probation_months}}, ending {{job.probation_end_date}}'],
                    ['Monthly salary', '{{pay.salary}} (see Schedule A)'],
                    ['Notice period', 'Probation: {{terms.notice_probation}}. Confirmed: {{terms.notice_confirmed}}.'],
                ]],
                self::clause('Appointment and duties'),
                self::sub('The Company employs the Employee as **{{job.designation}}**, reporting to {{job.reports_to}}.'),
                self::sub('The Employee will carry out the duties of the position and other reasonable duties that match their skills, with proper care and in good faith.'),
                ...($duties === [] ? [] : [
                    self::sub('The Employee’s roles and responsibilities include:'),
                    ['type' => 'bullets', 'items' => $duties, 'indent' => true],
                ]),
                self::sub('The Company may reasonably change reporting lines or duties. A change to salary or position is made only in writing.'),
                self::clause('Commencement and term'),
                self::sub('Employment starts on **{{job.start_date}}** and continues until ended under this Contract.'),
                self::sub('No earlier service with another employer counts as service with the Company.'),
                self::clause('Probation'),
                self::sub('The first {{job.probation_months}} of employment are a probation period, ending on {{job.probation_end_date}}.'),
                self::sub('Before probation ends the Company will tell the Employee in writing whether the employment is confirmed or ended. Probation does not exceed three months, and the effect of no written decision is as the law provides.'),
                self::clause('Place and hours of work'),
                self::sub('The usual place of work is {{job.location}}. The Company may require work at another reasonable location or remotely.'),
                self::sub('Normal hours are {{job.working_hours}}, being {{job.weekly_hours}} hours a week. Additional hours and any overtime payment follow Company policy and applicable law.'),
                self::clause('Salary, deductions and expenses'),
                self::sub('The Company pays the salary in Schedule A by {{pay.method}} {{pay.pay_day}}.'),
                self::sub('The Company deducts income tax and other amounts required by law. Any other deduction needs the Employee’s written agreement unless the law permits it.'),
                self::sub('Salary is reviewed from time to time. A review does not guarantee an increase.'),
                self::sub('Approved business expenses are reimbursed against receipts under Company policy.'),
                self::clause('Leave and holidays'),
                self::sub('The Employee is entitled to {{terms.annual_leave}} days of paid annual leave after twelve months of continuous service, {{terms.casual_leave}} days of casual leave and {{terms.sick_leave}} days of sick leave in each year, and to public holidays observed by the Company. Where the law gives a greater entitlement, the law applies.'),
                self::sub('Leave is requested and approved under Company policy and the law.'),
                self::clause('Conduct and conflicts of interest'),
                self::sub('The Employee will follow Company policies, including those on conduct, anti-harassment, information security and attendance, as provided to them and updated from time to time.'),
                self::sub('During employment the Employee will not take other paid work, or hold an interest that conflicts with the Company’s business, without prior written consent.'),
                self::clause('Confidentiality'),
                self::sub('“Confidential Information” means non-public information of the Company or its clients, including source code, credentials, client data, pricing, business plans and personal data.'),
                self::sub('The Employee will use Confidential Information only for their work and will not disclose it, during or after employment. This does not cover information that becomes public without the Employee’s fault, or disclosure required by law.'),
                self::clause('Intellectual property'),
                self::sub('All work, code, designs, documents and inventions created by the Employee in the course of employment, or using Company or client materials, belong to the Company or, where agreed, its client.'),
                self::sub('The Employee assigns to the Company all rights in that work to the extent permitted by law and will sign any document reasonably needed to confirm this.'),
                self::clause('Personal data and monitoring'),
                self::sub('The Company processes the Employee’s personal data to manage the employment, pay salary and meet legal duties, and protects it against unauthorised access.'),
                self::sub('Work systems may record activity as described in the Company’s monitoring policy, which the Employee is asked to read and accept separately.'),
                self::clause('Company property'),
                self::sub('Equipment, accounts and materials provided remain the property of the Company or its client. The Employee will take reasonable care of them and return them, and give up access, when employment ends or on request.'),
                self::clause('Non-solicitation'),
                self::sub('For {{terms.non_solicit_months}} after employment ends, the Employee will not directly solicit a client they dealt with, or a colleague, to leave the Company, to the extent such a restriction is enforceable under applicable law.'),
                self::clause('Ending the employment'),
                self::sub('Either party may end this Contract by written notice: {{terms.notice_probation}} during probation and {{terms.notice_confirmed}} after confirmation. A party may pay or forfeit salary in lieu of notice to the extent the law permits.'),
                self::sub('The Company may end the employment without notice for serious misconduct, after following a fair process and any procedure required by law.'),
                self::sub('On leaving, the Employee will hand over work properly. Final dues are settled after return of property, as permitted by law.'),
                self::sub('Clauses on confidentiality, intellectual property and non-solicitation continue after employment ends.'),
                self::clause('Disputes and governing law'),
                self::sub('The parties will first try to resolve a dispute through good-faith discussion. This Contract is governed by {{company.governing_law}}, and the courts of {{company.courts}} have jurisdiction, subject to any forum the law requires.'),
                self::clause('General'),
                self::sub('This Contract, its schedules and the appointment letter are the whole agreement on the employment and replace earlier discussions.'),
                self::sub('A change is valid only if made in writing and signed for the Company, and agreed by the Employee where the law requires it.'),
                self::sub('If any part of this Contract is invalid, the rest remains in force. Nothing in it removes a right that the law does not allow to be waived.'),
                self::sub('Notices are given in writing to the addresses above or to a later address given in writing.'),
                // Schedule A and the signatures stay together, so no signature page is detached from the terms.
                [...self::h('Schedule A — Compensation'), 'group' => 'sign'],
                [...self::pay(), 'group' => 'sign'],
                [...self::p('In words: {{pay.salary_words}} per month, before deductions required by law.'), 'group' => 'sign'],
                [...self::h('Signatures'), 'group' => 'sign'],
                [...self::p('Signed by the parties, who confirm they have read and understood this Contract and received a copy.'), 'group' => 'sign'],
                ['type' => 'signatures', 'group' => 'sign', 'parties' => [
                    ['heading' => 'For the Company', 'fields' => [['Name', '{{signatory.name}}'], ['Designation', '{{signatory.title}}'], ['Signature', ''], ['Date', '']]],
                    ['heading' => 'Employee', 'fields' => [['Name', '{{employee.full_name}}'], ['CNIC', '{{employee.cnic}}'], ['Signature', ''], ['Date', '']]],
                ]],
            ],
        ];
    }

    /** @return array{type: string, text: string} */
    private static function p(string $text): array
    {
        return ['type' => 'p', 'text' => $text];
    }

    /** @return array{type: string, text: string} */
    private static function h(string $text): array
    {
        return ['type' => 'h', 'text' => $text];
    }

    /** @return array{type: string, title: string} */
    private static function clause(string $title): array
    {
        return ['type' => 'clause', 'title' => $title];
    }

    /** @return array{type: string, text: string} */
    private static function sub(string $text): array
    {
        return ['type' => 'sub', 'text' => $text];
    }

    /** @return array{type: string, label: string, amount: string} */
    private static function pay(): array
    {
        return ['type' => 'pay', 'label' => 'Monthly salary', 'amount' => '{{pay.salary}}'];
    }
}
