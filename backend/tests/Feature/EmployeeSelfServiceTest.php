<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeRequest;
use App\Models\Notice;
use App\Models\PresenceCase;
use App\Models\User;
use App\Notifications\AnnouncementNotice;
use App\Notifications\AttendanceActivityNotice;
use App\Notifications\AttendanceNotice;
use App\Notifications\PrivateReportNotice;
use App\Notifications\TicketAssigned;
use App\Notifications\DocumentNotice;
use App\Notifications\EmployeeRequestNotice;
use App\Notifications\PresenceNotice;
use App\Services\MonitoringPolicy;
use App\Services\Presence;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** The employee dashboard: requests, announcements, documents, team, presence questions, notices and own data. */
class EmployeeSelfServiceTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private User $employee;

    private User $colleague;

    private User $admin;

    private User $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-02 09:00');
        $make = fn (Role $role, string $name) => User::factory()->create(['role' => $role, 'name' => $name, 'is_active' => true]);
        $this->employee = $make(Role::Employee, 'Eli Employee');
        $this->colleague = $make(Role::Employee, 'Cara Colleague');
        $this->admin = $make(Role::Admin, 'Ada Admin');
        $this->second = $make(Role::Admin, 'Omar Admin');
        Notification::fake();
        Storage::fake(config('attachments.disk', 'local'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Karachi'));
    }

    private function as(User $user): static
    {
        return $this->actingAs($user->fresh());
    }

    private function pdf(string $name = 'slip.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< >>\nendobj\ntrailer\n<< >>\n%%EOF\n");
    }

    private function ask(array $data = [], ?User $who = null): int
    {
        return $this->as($who ?? $this->employee)->postJson('/api/my/requests', [
            'type' => 'equipment', 'subject' => 'Broken laptop', 'details' => 'The screen stays black.', ...$data,
        ])->assertCreated()->json('request.id');
    }

    public function test_every_request_type_reaches_an_owner_and_can_be_closed(): void
    {
        $owners = [];
        foreach ((array) config('requests.types') as $type => $meta) {
            $extra = [];
            if ($meta['dates'] !== 'none') {
                $extra['date_from'] = '2026-11-09';
            }
            if ($meta['dates'] === 'range') {
                $extra['date_to'] = '2026-11-10';
            }
            if ($meta['amount']) {
                $extra['amount'] = 2500;
            }
            $id = $this->ask(['type' => $type, ...$extra]);
            $row = EmployeeRequest::findOrFail($id);
            $this->assertNotNull($row->assignee_id, $type);
            $owners[] = $row->assignee_id;
            $this->as($this->admin)->postJson("/api/admin/employee-requests/{$id}/decision", ['status' => 'done'])->assertOk()->assertJsonPath('request.status', 'done');
        }
        $this->assertNotEmpty($owners);

        // Open requests are shared between administrators.
        $first = $this->ask();
        $next = $this->ask();
        $this->assertNotSame(EmployeeRequest::find($first)->assignee_id, EmployeeRequest::find($next)->assignee_id);
    }

    public function test_a_request_needs_the_details_of_its_type(): void
    {
        $this->as($this->employee)->postJson('/api/my/requests', ['type' => 'work_from_home', 'subject' => 'Home', 'details' => 'Plumber coming.'])
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
        $this->postJson('/api/my/requests', ['type' => 'expense', 'subject' => 'Cable', 'details' => 'Bought a cable.'])->assertJsonValidationErrors(['amount', 'date_from']);
    }

    public function test_the_conversation_decisions_and_reply_date(): void
    {
        $id = $this->ask(); // Monday: a reply is expected by Wednesday's shift end
        $this->assertSame('2026-11-04 17:00', EmployeeRequest::find($id)->due_at->setTimezone('Asia/Karachi')->format('Y-m-d H:i'));

        $this->at('2026-11-05 09:00');
        $this->artisan('requests:remind')->assertSuccessful();
        $this->artisan('requests:remind')->assertSuccessful();
        $owner = User::find(EmployeeRequest::find($id)->assignee_id);
        Notification::assertSentToTimes($owner, EmployeeRequestNotice::class, 2); // the new request and one reminder

        $this->as($this->admin)->postJson("/api/admin/employee-requests/{$id}/decision", ['status' => 'needs_info'])->assertJsonValidationErrors('note');
        $this->postJson("/api/admin/employee-requests/{$id}/decision", ['status' => 'needs_info', 'note' => 'Which model?'])->assertOk();
        $this->as($this->employee)->getJson('/api/my/home')->assertJsonPath('to_answer.requests', 1)->assertJsonPath('open_requests.0.id', $id);
        $this->postJson("/api/my/requests/{$id}/messages", ['body' => 'A 14 inch one.'])->assertCreated()->assertJsonPath('request.status', 'open');
        $this->as($this->admin)->postJson("/api/admin/employee-requests/{$id}/decision", ['status' => 'approved'])->assertOk();
        $this->as($this->employee)->postJson("/api/my/requests/{$id}/cancel")->assertUnprocessable();
        $this->as($this->admin)->postJson("/api/admin/employee-requests/{$id}/decision", ['status' => 'done'])->assertOk();
        $this->postJson("/api/admin/employee-requests/{$id}/decision", ['status' => 'approved'])->assertUnprocessable();
        $this->as($this->employee)->postJson("/api/my/requests/{$id}/messages", ['body' => 'Thanks'])->assertUnprocessable();

        $another = $this->ask();
        $this->as($this->admin)->patchJson("/api/admin/employee-requests/{$another}/assignee", ['assignee_id' => $this->colleague->id])->assertJsonValidationErrors('assignee_id');
        $this->patchJson("/api/admin/employee-requests/{$another}/assignee", ['assignee_id' => $this->second->id])->assertOk()->assertJsonPath('request.assignee.id', $this->second->id);
    }

    public function test_nobody_else_reaches_a_request_or_its_files(): void
    {
        $id = $this->as($this->employee)->post('/api/my/requests', ['type' => 'letter', 'subject' => 'Salary letter', 'details' => 'For a bank.', 'files' => [$this->pdf('form.pdf')]], ['Accept' => 'application/json'])
            ->assertCreated()->json('request.id');
        $file = EmployeeRequest::find($id)->files()->sole()->id;
        $this->get("/api/my/requests/{$id}/files/{$file}")->assertOk();
        $this->as($this->admin)->get("/api/admin/employee-requests/{$id}/files/{$file}")->assertOk();

        $this->as($this->colleague)->getJson("/api/my/requests/{$id}")->assertNotFound();
        $this->getJson("/api/my/requests/{$id}/files/{$file}")->assertNotFound();
        $this->postJson("/api/my/requests/{$id}/messages", ['body' => 'Hello'])->assertNotFound();
        $this->getJson('/api/my/requests')->assertJsonCount(0, 'requests');
        $this->getJson("/api/admin/employee-requests/{$id}")->assertForbidden();

        $agency = $this->makeAgency('Northwind');
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'is_active' => true]);
        foreach (['/api/my/requests', '/api/admin/employee-requests', '/api/admin/announcements', '/api/admin/notices', '/api/admin/presence/cases', '/api/my/documents', '/api/my/team', '/api/my/data'] as $url) {
            $this->as($owner)->getJson($url)->assertForbidden();
        }
    }

    public function test_administrators_see_who_confirmed_a_policy(): void
    {
        $id = $this->as($this->admin)->postJson('/api/admin/announcements', ['kind' => 'policy', 'title' => 'Leave policy', 'body' => 'Ask three days ahead.'])
            ->assertCreated()->assertJsonPath('announcement.requires_ack', true)->json('announcement.id');
        Notification::assertSentTo([$this->employee, $this->colleague], AnnouncementNotice::class);

        $this->as($this->employee)->getJson('/api/my/home')->assertJsonPath('to_answer.policies', 1);
        $this->postJson("/api/my/announcements/{$id}/acknowledge")->assertOk();
        $this->postJson("/api/my/announcements/{$id}/acknowledge")->assertOk();
        $this->getJson('/api/my/home')->assertJsonPath('to_answer.policies', 0);

        $people = collect($this->as($this->admin)->getJson("/api/admin/announcements/{$id}")->json('people'));
        $this->assertNotNull($people->firstWhere('name', 'Eli Employee')['acknowledged_at']);
        $this->assertNull($people->firstWhere('name', 'Cara Colleague')['acknowledged_at']);
        $this->getJson('/api/admin/announcements')->assertJsonPath('announcements.0.confirmed', 1)->assertJsonPath('announcements.0.employees', 2);

        $this->postJson("/api/admin/announcements/{$id}/archive")->assertOk();
        $this->as($this->colleague)->getJson('/api/my/announcements')->assertJsonCount(0, 'announcements');
        $this->postJson("/api/my/announcements/{$id}/acknowledge")->assertNotFound();
    }

    public function test_an_employee_sees_only_their_own_shared_documents(): void
    {
        $base = "/api/admin/employees/{$this->employee->id}/documents";
        $this->as($this->admin)->post($base, ['type' => 'payslip', 'file' => $this->pdf()], ['Accept' => 'application/json'])->assertJsonValidationErrors('period');
        $slip = $this->post($base, ['type' => 'payslip', 'period' => '2026-10', 'file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('document.shared', true)->json('document.id');
        $contract = $this->post($base, ['type' => 'contract', 'file' => $this->pdf('contract.pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('document.shared', false)->json('document.id');
        Notification::assertSentToTimes($this->employee, DocumentNotice::class, 1);

        $this->as($this->employee)->getJson('/api/my/documents')->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.period', '2026-10');
        $this->get("/api/my/documents/{$slip}/download")->assertOk();
        $this->getJson("/api/my/documents/{$contract}/download")->assertNotFound();
        $this->as($this->colleague)->getJson("/api/my/documents/{$slip}/download")->assertNotFound();
        $this->getJson('/api/my/documents')->assertJsonCount(0, 'documents');

        $this->as($this->admin)->patchJson("{$base}/{$contract}/share", ['shared' => true])->assertOk();
        $this->as($this->employee)->getJson('/api/my/documents')->assertJsonCount(2, 'documents');
        $this->as($this->admin)->patchJson("{$base}/{$contract}/share", ['shared' => false])->assertOk();
        $this->as($this->employee)->getJson("/api/my/documents/{$contract}/download")->assertNotFound();
    }

    public function test_company_mail_to_an_employee_never_carries_an_agency_name(): void
    {
        $agency = $this->makeAgency('Northwind');
        $this->employee->forceFill(['agency_id' => null])->save();
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'is_active' => true]);
        EmployeeAssignment::create(['holder_id' => $owner->id, 'agency_id' => $agency->id, 'employee_id' => $this->employee->id, 'status' => 'active', 'source' => 'owner', 'active_employee_id' => $this->employee->id, 'started_at' => now()]);
        $employee = $this->employee->fresh();
        $payload = ['title' => 'Your payslip is ready', 'body' => 'Payslip', 'url_path' => '/my-work/documents'];
        // The same person's work mail is still branded for the agency they work for.
        $this->assertStringContainsString('Northwind', (new TicketAssigned($payload))->toMail($employee)->subject);

        foreach ([DocumentNotice::class, PresenceNotice::class, PrivateReportNotice::class, EmployeeRequestNotice::class, AnnouncementNotice::class, AttendanceNotice::class, AttendanceActivityNotice::class] as $class) {
            $mail = (new $class($payload))->toMail($employee);
            $this->assertSame('[Digikon Solutions] Your payslip is ready', $mail->subject, $class);
            $this->assertStringNotContainsString('Northwind', (string) $mail->render(), $class);
        }
    }

    public function test_the_team_page_shows_names_and_dates_but_nothing_private(): void
    {
        AttendanceHoliday::create(['date' => '2026-11-09', 'name' => 'Iqbal Day']);
        $leave = $this->as($this->colleague)->postJson('/api/attendance/leave', ['type' => 'sick', 'start_date' => '2026-11-04', 'end_date' => '2026-11-05', 'reason' => 'SECRET-REASON'])->assertCreated()->json('request.id');
        $this->as($this->employee)->getJson('/api/my/team')->assertOk()->assertJsonCount(0, 'away'); // not approved yet
        $this->as($this->admin)->postJson("/api/admin/attendance/leave/{$leave}/approve")->assertOk();

        $body = $this->as($this->employee)->getJson('/api/my/team')->assertOk()
            ->assertJsonPath('holidays.0.name', 'Iqbal Day')->assertJsonPath('away.0.name', 'Cara Colleague')->assertJsonCount(2, 'contacts');
        $this->assertStringNotContainsString('SECRET-REASON', $body->getContent());
        $this->assertStringNotContainsString('sick', $body->getContent());
    }

    public function test_my_data_matches_the_notice_and_counts_only_my_records(): void
    {
        app(MonitoringPolicy::class)->accept($this->employee, null);
        $this->as($this->employee)->postJson('/api/attendance/check-in')->assertOk();
        $this->getJson('/api/my/data')->assertOk()->assertJsonPath('policy.version', config('monitoring.version'))
            ->assertJsonPath('consent.version', config('monitoring.version'))
            ->assertJsonPath('stored.4.label', 'Attendance days')->assertJsonPath('stored.4.count', 1);
        $this->as($this->colleague)->getJson('/api/my/data')->assertJsonPath('consent', null)->assertJsonPath('stored.4.count', 0);
    }

    private function presence(string $mode): Presence
    {
        config(['presence.mode' => $mode]);
        app(MonitoringPolicy::class)->accept($this->employee, null);

        return app(Presence::class);
    }

    /** The extension reports the computer in use. */
    private function active(): void
    {
        $this->as($this->employee)->getJson('/api/browser-history/status', ['X-Digikon-Extension' => '1.3.0', 'X-Digikon-Computer' => 'active'])->assertOk();
    }

    public function test_nothing_is_recorded_or_compared_while_presence_is_off_or_outside_the_shift(): void
    {
        $presence = $this->presence('off');
        $this->at('2026-11-16 11:00');
        $this->active();
        $this->assertNull($this->employee->fresh()->computer_active_at);
        $this->assertSame(0, $presence->sweep());

        config(['presence.mode' => 'flag']);
        $this->at('2026-11-16 22:00'); // evening, not checked in: private time
        $this->active();
        $this->assertNull($this->employee->fresh()->computer_active_at);
    }

    public function test_a_scripted_day_produces_the_matching_cases(): void
    {
        $presence = $this->presence('flag');
        $case = fn (string $kind) => PresenceCase::query()->where('kind', $kind)->first();

        $this->at('2026-11-16 10:10'); // within the first quarter hour: nothing
        $this->active();
        $presence->sweep();
        $this->assertSame(0, PresenceCase::count());

        $this->at('2026-11-16 10:20');
        $this->active();
        $presence->sweep();
        $this->assertSame('reminded', $case('not_checked_in')->status);
        $this->at('2026-11-16 10:36');
        $this->active();
        $presence->sweep();
        $this->assertSame('flagged', $case('not_checked_in')->status);
        Notification::assertSentToTimes($this->employee, PresenceNotice::class, 2);

        // Checked in, then the computer is left unused.
        $this->as($this->employee)->postJson('/api/attendance/check-in')->assertOk();
        $this->active();
        $this->at('2026-11-16 11:10');
        $presence->sweep();
        $this->assertSame('reminded', $case('idle_while_checked_in')->status);
        $this->active(); // back before it became a flag
        $presence->sweep();
        $this->assertSame('cleared', $case('idle_while_checked_in')->status);
        $this->assertSame('flagged', $case('not_checked_in')->status); // a flag stays until it is decided

        // A break explains quiet time.
        $this->as($this->employee)->postJson('/api/attendance/break/start')->assertOk();
        $this->at('2026-11-16 12:10');
        $presence->sweep();
        $this->assertSame('cleared', $case('idle_while_checked_in')->status);
        $this->assertSame(2, PresenceCase::count());
    }

    public function test_observe_mode_only_lists_differences_for_administrators(): void
    {
        $presence = $this->presence('observe');
        $this->at('2026-11-16 10:30');
        $this->active();
        $presence->sweep();

        $this->as($this->employee)->getJson('/api/my/notices')->assertJsonCount(0, 'cases');
        $this->as($this->admin)->getJson('/api/admin/presence/cases?status=observed')->assertJsonCount(1, 'cases')->assertJsonPath('mode', 'observe');
        Notification::assertNothingSent();
    }

    public function test_a_flag_is_explained_decided_and_followed_by_a_notice_with_history(): void
    {
        $presence = $this->presence('flag');
        foreach (['10:20', '10:40'] as $time) {
            $this->at("2026-11-16 {$time}");
            $this->active();
            $presence->sweep();
        }
        $id = PresenceCase::query()->sole()->id;
        $notice = ['decision' => 'noticed', 'subject' => 'Late check-in', 'body' => 'Please check in when you start.'];

        // Not before the employee could answer.
        $this->as($this->admin)->postJson("/api/admin/presence/cases/{$id}/decision", $notice)->assertJsonValidationErrors('decision');
        $this->as($this->colleague)->postJson("/api/my/presence/{$id}/explain", ['explanation' => 'Not mine'])->assertNotFound();
        $this->as($this->employee)->getJson('/api/my/home')->assertJsonPath('to_answer.questions', 1);
        $this->postJson("/api/my/presence/{$id}/explain", ['explanation' => 'I forgot to press the button.'])->assertOk();
        $this->postJson("/api/my/presence/{$id}/explain", ['explanation' => 'Again'])->assertUnprocessable();
        $this->assertSame(0, Notice::count());

        $this->as($this->admin)->postJson("/api/admin/presence/cases/{$id}/decision", $notice)->assertOk()->assertJsonPath('case.status', 'noticed');
        $noticeId = Notice::query()->sole()->id;
        $this->as($this->employee)->getJson('/api/my/home')->assertJsonPath('to_answer.notices', 1);
        $this->postJson("/api/my/notices/{$noticeId}/acknowledge")->assertOk();
        $this->postJson("/api/my/notices/{$noticeId}/replies", ['body' => 'Understood.'])->assertCreated();
        $this->as($this->colleague)->postJson("/api/my/notices/{$noticeId}/acknowledge")->assertNotFound();
        $this->as($this->admin)->postJson("/api/admin/notices/{$noticeId}/replies", ['body' => 'Thank you.'])->assertCreated()->assertJsonCount(2, 'notice.replies');
        $this->as($this->employee)->getJson('/api/my/notices')->assertJsonPath('cases.0.explanation', 'I forgot to press the button.')->assertJsonCount(2, 'notices.0.replies');
    }
}
