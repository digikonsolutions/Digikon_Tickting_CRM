<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\EmployeeLetterDetail;
use App\Models\User;
use App\Services\EmployeeProfileService;
use App\Services\Letters\LetterTemplates;
use App\Services\Letters\NumberWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/** Every person, number and address here is invented. */
class EmployeeLetterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['letters.enabled' => true]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
    }

    private function employee(array $profile = [], string $name = 'Sample Employee'): User
    {
        $user = User::factory()->create(['role' => Role::Employee, 'name' => $name]);
        $profiles = app(EmployeeProfileService::class);
        $profiles->apply($user, [
            'father_name' => 'Sample Parent',
            'cnic' => '0000000000000',
            'current_address' => 'House 0, Example Street, Sample Town',
            'city' => 'Sample City',
            'department' => 'software',
            'employment_type' => 'full_time',
            'join_date' => '2030-01-15',
            ...$profile,
        ]);

        return $user->fresh();
    }

    /** @return array<string, mixed> */
    private function letterDetails(array $overrides = []): array
    {
        return [
            'salutation' => 'Ms.', 'designation' => 'Software Developer', 'reports_to' => 'Sample Manager, Team Lead',
            'monthly_salary' => 100000, 'issue_date' => '2030-01-01', 'accept_by' => '2030-01-08',
            'signatory_name' => 'Sample Director', 'signatory_title' => 'Director', ...$overrides,
        ];
    }

    /** All the text of every part of a Word file, header and footer included. */
    private function wordEverything(string $docx): string
    {
        return implode("\n", array_map(fn (string $part): string => $this->wordText($docx, $part), ['word/document.xml', 'word/header1.xml', 'word/footer1.xml', 'docProps/core.xml']));
    }

    private function wordFile(User $employee, string $type): string
    {
        return $this->download($employee, $type, 'docx')->assertOk()->getContent();
    }

    private function save(User $employee, array $details)
    {
        return $this->actingAs($this->admin)->patchJson("/api/admin/employees/{$employee->id}/letters", $details);
    }

    private function download(User $employee, string $type, string $format, string $query = '')
    {
        return $this->actingAs($this->admin)->get("/api/admin/employees/{$employee->id}/letters/{$type}/{$format}{$query}", ['Accept' => 'application/json']);
    }

    /** The text of one part of a Word file, with the XML tags removed. */
    private function wordText(string $docx, string $part = 'word/document.xml'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($path, $docx);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $this->assertNotFalse(simplexml_load_string($zip->getFromIndex($i)), "{$name} is not valid XML");
            }
        }
        $xml = (string) $zip->getFromName($part);
        $zip->close();
        unlink($path);

        return html_entity_decode(strip_tags(str_replace(['<w:noBreakHyphen/>', '</w:p>'], ['-', "\n</w:p>"], $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    public function test_numbers_are_written_in_words(): void
    {
        $cases = [
            0 => 'zero', 7 => 'seven', 30 => 'thirty', 45 => 'forty-five', 100 => 'one hundred', 305 => 'three hundred five',
            1000 => 'one thousand', 100000 => 'one hundred thousand', 125750 => 'one hundred twenty-five thousand seven hundred fifty',
            1000001 => 'one million one', 999999999 => 'nine hundred ninety-nine million nine hundred ninety-nine thousand nine hundred ninety-nine',
        ];
        foreach ($cases as $number => $words) {
            $this->assertSame($words, NumberWords::of($number));
        }
    }

    public function test_the_tab_lists_what_is_missing_then_becomes_ready(): void
    {
        $bare = User::factory()->create(['role' => Role::Employee]);
        $response = $this->actingAs($this->admin)->getJson("/api/admin/employees/{$bare->id}/letters")->assertOk();
        $response->assertJsonPath('ready', false);
        $this->assertSame(
            ['father_name', 'cnic', 'current_address', 'city', 'department', 'employment_type', 'join_date', 'designation', 'monthly_salary', 'reports_to', 'signatory_name', 'signatory_title'],
            array_column($response->json('missing'), 'field'),
        );
        $response->assertJsonPath('details.currency', 'PKR')->assertJsonPath('details.annual_leave', 18);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $employee = $this->employee();
        $this->save($employee, $this->letterDetails())->assertOk()->assertJsonPath('ready', true)->assertJsonPath('details.monthly_salary', 100000);
    }

    public function test_a_blank_saved_value_goes_back_to_the_company_default(): void
    {
        $employee = $this->employee();
        $this->save($employee, $this->letterDetails(['annual_leave' => 21]))->assertJsonPath('details.annual_leave', 21);
        $this->save($employee, ['annual_leave' => null])->assertJsonPath('details.annual_leave', 18)->assertJsonPath('details.designation', 'Software Developer');
    }

    public function test_the_salary_is_not_readable_in_the_database(): void
    {
        $employee = $this->employee();
        $this->save($employee, $this->letterDetails(['monthly_salary' => 123456]))->assertOk();

        $raw = (string) DB::table('employee_letter_details')->where('user_id', $employee->id)->value('details');
        $this->assertStringNotContainsString('123456', $raw);
        $this->assertStringNotContainsString('Software', $raw);
        $this->assertSame(123456, EmployeeLetterDetail::query()->first()->details['monthly_salary']);
    }

    public function test_only_administrators_can_reach_letters(): void
    {
        $employee = $this->employee();
        $this->save($employee, $this->letterDetails())->assertOk();
        $this->app['auth']->forgetGuards();
        $base = "/api/admin/employees/{$employee->id}/letters";

        $this->getJson($base)->assertUnauthorized();
        $this->getJson("{$base}/appointment-letter/pdf")->assertUnauthorized();

        foreach ([Role::Employee, Role::TeamLead, Role::Qa, Role::AgencyOwner, Role::AgencyMember, Role::AgencyClient] as $role) {
            $user = $role === Role::Employee ? $employee : User::factory()->create(['role' => $role]);
            $this->actingAs($user)->getJson($base)->assertForbidden();
            $this->actingAs($user)->patchJson($base, ['monthly_salary' => 1])->assertForbidden();
            $this->actingAs($user)->getJson("{$base}/employment-contract/docx")->assertForbidden();
        }
        $this->assertSame(100000, EmployeeLetterDetail::query()->first()->details['monthly_salary']);
    }

    public function test_only_employees_have_letters(): void
    {
        $this->actingAs($this->admin)->getJson("/api/admin/employees/{$this->admin->id}/letters")->assertNotFound();
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['letters.enabled' => false]);
        $this->actingAs($this->admin)->getJson("/api/admin/employees/{$this->employee()->id}/letters")->assertNotFound();
    }

    public function test_input_is_validated(): void
    {
        $employee = $this->employee();
        $this->save($employee, ['monthly_salary' => '100,000', 'probation_months' => 4, 'currency' => 'XXX', 'salutation' => 'Dr.', 'designation' => "Dev\x07"])
            ->assertStatus(422)->assertJsonValidationErrors(['monthly_salary', 'probation_months', 'currency', 'salutation', 'designation']);
        $this->save($employee, ['issue_date' => '2030-02-01', 'accept_by' => '2030-01-01'])->assertStatus(422)->assertJsonValidationErrors('accept_by');
        $this->assertSame(0, EmployeeLetterDetail::query()->count());
    }

    public function test_nothing_is_made_while_details_are_missing(): void
    {
        $employee = $this->employee(['father_name' => null]);
        $this->save($employee, $this->letterDetails(['monthly_salary' => null]))->assertOk();

        $this->download($employee, 'appointment-letter', 'pdf')->assertStatus(422)
            ->assertJsonPath('missing.0.field', 'father_name')->assertJsonPath('missing.1.field', 'monthly_salary');
        $this->assertSame(0, AuditLog::query()->where('action', 'downloaded_letter')->count());
    }

    public function test_part_time_and_contract_documents_are_refused(): void
    {
        $employee = $this->employee(['employment_type' => 'part_time']);
        $this->save($employee, $this->letterDetails())->assertOk()->assertJsonPath('ready', false);

        $this->download($employee, 'employment-contract', 'docx')->assertStatus(422);
    }

    public function test_both_documents_download_as_pdf_and_word(): void
    {
        $employee = $this->employee();
        $this->save($employee, $this->letterDetails())->assertOk();
        $code = $employee->employeeProfile->employee_code;
        $folder = getenv('LETTER_SAMPLE_DIR') ?: null;

        foreach (LetterTemplates::TYPES as $type) {
            $pdf = $this->download($employee, $type, 'pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
            $this->assertSame("attachment; filename=\"{$type}-{$code}.pdf\"", $pdf->headers->get('Content-Disposition'));
            $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));

            $docx = $this->download($employee, $type, 'docx')->assertOk()->getContent();
            $text = $this->wordText($docx);
            foreach (['Sample Employee', 'Sample Parent', '00000-0000000-0', 'Software Developer', 'PKR 100,000', 'Pakistani Rupees one hundred thousand only', '15 January 2030', '14 April 2030'] as $expected) {
                $this->assertStringContainsString($expected, $text, "{$type} is missing {$expected}");
            }
            $this->assertStringContainsString('Sample Director', $text);
            // A finished document: no draft marking, no placeholder, nothing left to be filled in by the system.
            $everything = $this->wordEverything($docx);
            foreach (['{{', '**', 'DRAFT', 'Draft', 'draft', '[', ']', 'SAMPLE', 'not legally reviewed'] as $unwanted) {
                $this->assertStringNotContainsString($unwanted, $everything, "{$type} contains {$unwanted}");
            }
            $path = tempnam(sys_get_temp_dir(), 'docx');
            file_put_contents($path, $docx);
            $zip = new ZipArchive;
            $zip->open($path);
            $header = (string) $zip->getFromName('word/header1.xml');
            $zip->close();
            unlink($path);
            $this->assertStringNotContainsString('WaterMark', $header);
            $this->assertStringNotContainsString('FFF1A8', $header);
            $this->assertStringContainsString("/{$code}", $text.$this->wordText($docx, 'word/footer1.xml'));

            if ($folder) {
                file_put_contents("{$folder}/{$type}.pdf", $pdf->getContent());
                file_put_contents("{$folder}/{$type}.docx", $docx);
            }
        }

        // The letter uses plain "we"; the contract keeps "the Company" as a defined party.
        $letter = $this->wordText($this->wordFile($employee, 'appointment-letter'));
        $this->assertStringContainsString('Software Developer at DigiKon Solutions. We were impressed', $letter);
        $this->assertStringContainsString('unless we extend it in writing', $letter);
        foreach (['the Company', 'The Company', '“Company”', 'Company policies', 'keep Company'] as $unwanted) {
            $this->assertStringNotContainsString($unwanted, $letter);
        }

        $contract = $this->wordText($this->download($employee, 'employment-contract', 'docx')->getContent());
        $this->assertStringContainsString('The Company employs the Employee', $contract);
        // Signed by the two parties only: no initials boxes and no witness blocks.
        $all = $this->wordEverything($this->wordFile($employee, 'employment-contract'));
        $this->assertStringNotContainsString('Initials', $all);
        $this->assertStringNotContainsString('Witness', $all);
        $this->assertStringContainsString('For the Company', $all);
        $this->assertStringContainsString('18 days of paid annual leave', $contract);
        $this->assertStringContainsString('seven (7) days during probation and thirty (30) days after confirmation', $contract);
    }

    public function test_optional_company_details_are_printed_only_when_given(): void
    {
        $employee = $this->employee();
        $this->save($employee, $this->letterDetails())->assertOk();

        $bare = $this->wordFile($employee, 'employment-contract');
        $this->assertStringContainsString('DigiKon Solutions, with its office at Hajipura, Sialkot', $this->wordText($bare));
        $this->assertStringNotContainsString('registration number', $this->wordText($bare));
        $this->assertStringNotContainsString('trading as', $this->wordText($bare));
        $this->assertStringNotContainsString('·', $this->wordText($bare, 'word/header1.xml'));

        $this->save($employee, [
            'company_legal_name' => 'Example Holdings', 'company_registration_no' => 'REG-000',
            'company_phone' => '+92 000 0000000', 'company_email' => 'hr@example.com',
        ])->assertOk();
        $full = $this->wordFile($employee, 'employment-contract');
        $this->assertStringContainsString('Example Holdings, trading as DigiKon Solutions, registration number REG-000, with its office at', $this->wordText($full));
        $this->assertStringContainsString('+92 000 0000000  ·  hr@example.com', $this->wordText($full, 'word/header1.xml'));
        $this->download($employee, 'employment-contract', 'pdf')->assertOk();
    }

    public function test_company_and_signatory_details_are_reused_for_the_next_employee(): void
    {
        $first = $this->employee();
        $this->save($first, $this->letterDetails(['company_phone' => '+92 000 0000000']))->assertOk();
        $second = $this->employee(['cnic' => '1111111111111']);

        $this->actingAs($this->admin)->getJson("/api/admin/employees/{$second->id}/letters")
            ->assertJsonPath('details.signatory_name', 'Sample Director')
            ->assertJsonPath('details.company_phone', '+92 000 0000000')
            // Anything personal is never carried across.
            ->assertJsonPath('details.designation', null)->assertJsonPath('details.monthly_salary', null);

        $this->save($second, ['signatory_name' => 'Another Director'])->assertJsonPath('details.signatory_name', 'Another Director');
        $this->actingAs($this->admin)->getJson("/api/admin/employees/{$first->id}/letters")->assertJsonPath('details.signatory_name', 'Sample Director');
    }

    public function test_roles_and_responsibilities_are_listed_in_both_documents(): void
    {
        $employee = $this->employee();
        $this->save($employee, $this->letterDetails())->assertOk();
        foreach (LetterTemplates::TYPES as $type) {
            $this->assertStringNotContainsString('responsibilities', $this->wordText($this->wordFile($employee, $type)));
        }

        $this->save($employee, ['responsibilities' => "- Build and maintain web pages\r\n2. Review code written by others\n\n• Report weekly {{pay.salary}} **x**"])->assertOk();
        foreach (LetterTemplates::TYPES as $type) {
            $text = $this->wordText($this->wordFile($employee, $type));
            $this->assertStringContainsString('esponsibilities', $text);
            foreach (['Build and maintain web pages', 'Review code written by others', 'Report weekly {{pay.salary}} **x**'] as $duty) {
                $this->assertStringContainsString("\n{$duty}\n", $text, "{$type}: {$duty}");
            }
            $this->download($employee, $type, 'pdf')->assertOk();
        }

        // A full list of long entries still makes both files.
        $many = implode("\n", array_map(fn (int $n): string => "Responsibility {$n}: ".str_repeat('plan and deliver the agreed work ', 4), range(1, 30)));
        $this->save($employee, ['responsibilities' => $many])->assertOk();
        $folder = getenv('LETTER_SAMPLE_DIR') ?: null;
        foreach (LetterTemplates::TYPES as $type) {
            $pdf = $this->download($employee, $type, 'pdf')->assertOk()->getContent();
            $docx = $this->wordFile($employee, $type);
            $this->assertStringContainsString('Responsibility 30:', $this->wordText($docx));
            if ($folder) {
                file_put_contents("{$folder}/long-{$type}.pdf", $pdf);
            }
        }
        if ($folder) {
            $this->save($employee, ['responsibilities' => "Build and maintain web applications for clients\nReview code from other developers\nWrite tests and short technical notes\nReport progress to the team lead every week"]);
            foreach (LetterTemplates::TYPES as $type) {
                file_put_contents("{$folder}/{$type}.pdf", $this->download($employee, $type, 'pdf')->getContent());
                file_put_contents("{$folder}/{$type}.docx", $this->wordFile($employee, $type));
            }
        }
    }

    public function test_the_largest_saved_details_fit_the_database_column(): void
    {
        $employee = $this->employee();
        // Non-Latin text is the worst case: each character grows when it is encoded and encrypted.
        $largest = implode("\n", array_fill(0, 12, str_repeat('م', 400)));
        $this->save($employee, $this->letterDetails([
            'responsibilities' => $largest, 'work_location' => str_repeat('م', 200), 'reports_to' => str_repeat('م', 120),
            'designation' => str_repeat('م', 100), 'company_legal_name' => str_repeat('م', 160),
        ]))->assertOk();

        // MySQL TEXT holds 65,535 bytes.
        $this->assertLessThan(65535, strlen((string) DB::table('employee_letter_details')->value('details')));
    }

    public function test_the_list_of_responsibilities_is_limited(): void
    {
        $employee = $this->employee();
        $this->save($employee, ['responsibilities' => str_repeat(str_repeat('a', 300)."\n", 17)])->assertStatus(422)->assertJsonValidationErrors('responsibilities');
        $this->save($employee, ['responsibilities' => str_repeat("Task\n", 31)])->assertStatus(422)->assertJsonValidationErrors('responsibilities');
        $this->save($employee, ['responsibilities' => str_repeat('a', 401)])->assertStatus(422)->assertJsonValidationErrors('responsibilities');
        $this->save($employee, ['responsibilities' => "Task\x07", 'company_email' => 'nope', 'company_phone' => 'call me'])
            ->assertStatus(422)->assertJsonValidationErrors(['responsibilities', 'company_email', 'company_phone']);
    }

    public function test_preview_is_inline_and_every_use_is_audited(): void
    {
        $employee = $this->employee();
        $this->save($employee, $this->letterDetails())->assertOk();

        $preview = $this->download($employee, 'appointment-letter', 'pdf', '?inline=1')->assertOk();
        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        // A Word file is never shown inline.
        $this->assertStringStartsWith('attachment;', $this->download($employee, 'appointment-letter', 'docx', '?inline=1')->headers->get('Content-Disposition'));

        foreach (['updated_letter_details' => 1, 'previewed_letter' => 1, 'downloaded_letter' => 1] as $action => $count) {
            $this->assertSame($count, AuditLog::query()->where(['action' => $action, 'subject_id' => $employee->id, 'user_id' => $this->admin->id])->count(), $action);
        }
    }

    public function test_typed_text_is_printed_as_typed_and_cannot_break_the_files(): void
    {
        $employee = $this->employee(['current_address' => 'Flat <b>2</b> & "Co" {{company.phone}} **x**'], 'Zoë O’Brien-Śmith');
        $this->save($employee, $this->letterDetails(['designation' => '<script>alert(1)</script> Lead']))->assertOk();

        $text = $this->wordText($this->download($employee, 'appointment-letter', 'docx')->assertOk()->getContent());
        $this->assertStringContainsString('Flat <b>2</b> & "Co" {{company.phone}} **x**', $text);
        $this->assertStringContainsString('<script>alert(1)</script> Lead', $text);
        $this->assertStringContainsString('Zoë O’Brien-Śmith', $text);
        $this->download($employee, 'employment-contract', 'pdf')->assertOk();
    }

    public function test_the_onboarding_checklist_needs_no_letter_details(): void
    {
        config(['app.frontend_url' => 'https://work.example.com', 'app.url' => 'https://api.example.com', 'activity.require_extension_for_work' => false, 'activity.snapshots.enabled' => false, 'activity.extension_install_url' => null]);
        $employee = User::factory()->create(['role' => Role::Employee, 'name' => 'New Starter', 'email' => 'new.starter@example.com']);
        $folder = getenv('LETTER_SAMPLE_DIR') ?: null;

        $pdf = $this->download($employee, 'employee-onboarding', 'pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $docx = $this->wordFile($employee, 'employee-onboarding');
        $text = $this->wordText($docx);
        $code = $employee->fresh()->employeeProfile->employee_code;
        foreach (['New Starter', $code, 'new.starter@example.com', 'https://work.example.com', 'https://api.example.com/api', 'To be confirmed', 'Connect the browser extension', 'Load unpacked', 'check in when you start'] as $expected) {
            $this->assertStringContainsString($expected, $text, "missing {$expected}");
        }
        foreach (['{{', '**', 'The extension is required', 'Small pictures', 'PKR'] as $unwanted) {
            $this->assertStringNotContainsString($unwanted, $this->wordEverything($docx));
        }
        $this->assertSame(2, AuditLog::query()->where(['action' => 'downloaded_letter', 'subject_id' => $employee->id])->count());
        if ($folder) {
            file_put_contents("{$folder}/employee-onboarding.pdf", $pdf);
        }

        // The wording follows the settings.
        config(['activity.require_extension_for_work' => true, 'activity.snapshots.enabled' => true, 'activity.extension_install_url' => 'https://store.example.com/digikon']);
        $text = $this->wordText($this->wordFile($employee, 'employee-onboarding'));
        foreach (['The extension is required', 'Small pictures', 'https://store.example.com/digikon', 'Check again'] as $expected) {
            $this->assertStringContainsString($expected, $text, "missing {$expected}");
        }
        $this->assertStringNotContainsString('Load unpacked', $text);
        $pdf = $this->download($employee, 'employee-onboarding', 'pdf')->assertOk()->getContent();
        if ($folder) {
            file_put_contents("{$folder}/employee-onboarding-required.pdf", $pdf);
        }

        $this->actingAs($employee)->getJson("/api/admin/employees/{$employee->id}/letters/employee-onboarding/pdf")->assertForbidden();
    }

    public function test_an_unknown_document_type_or_format_is_not_found(): void
    {
        $employee = $this->employee();
        $this->download($employee, 'salary-certificate', 'pdf')->assertNotFound();
        $this->download($employee, 'appointment-letter', 'html')->assertNotFound();
    }
}
