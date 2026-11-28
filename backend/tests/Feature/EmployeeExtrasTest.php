<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PresenceCase;
use App\Models\PrivateReportFile;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\User;
use App\Notifications\SupportReturnedNotice;
use App\Services\MonitoringPolicy;
use App\Services\Presence;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** "Not mine" on a support ticket, the meeting and working-outside status, and files on private reports. */
class EmployeeExtrasTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-16 10:00');
        $this->buildFixture();
        Notification::fake();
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

    private function as(string|User $who): static
    {
        return $this->actingAs(($who instanceof User ? $who : $this->u[$who])->fresh());
    }

    private function supportTicket(string $status): Ticket
    {
        $ticket = $this->makeTicket('owner', 'Help', 1);
        $ticket->forceFill(['ref' => 'SUP-900', 'status' => $status, 'type' => 'technical_support', 'assigned_to_id' => $this->u['employee']->id, 'work_item_id' => null])->save();

        return $ticket->fresh();
    }

    public function test_the_owner_sends_a_support_ticket_back_with_a_reason(): void
    {
        $ticket = $this->supportTicket('in_progress');
        $other = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $this->as($other)->postJson('/api/staff/tickets/SUP-900/return', ['reason' => 'Not my work.'])->assertNotFound();
        $this->as('admin')->postJson('/api/staff/tickets/SUP-900/return', ['reason' => 'Not my work.'])->assertForbidden();

        $this->as('employee')->getJson('/api/staff/tickets/SUP-900')->assertOk()->assertJsonPath('ticket.can_return', true);
        $this->postJson('/api/staff/tickets/SUP-900/return', ['reason' => ''])->assertJsonValidationErrors('reason');
        $this->postJson('/api/staff/tickets/SUP-900/return', ['reason' => 'This belongs to the billing team.'])->assertOk();

        $ticket->refresh();
        $this->assertSame(['triage', null], [$ticket->status, $ticket->assigned_to_id]);
        $this->assertSame(0, TimeEntry::query()->whereNull('ended_at')->count());
        $event = DB::table('ticket_events')->where('ticket_id', $ticket->id)->where('type', 'returned')->first();
        $this->assertSame('internal', $event->visibility);
        Notification::assertSentTo($this->u['admin'], SupportReturnedNotice::class);
        $this->as('employee')->getJson('/api/staff/tickets/SUP-900')->assertNotFound();
    }

    public function test_a_finished_ticket_cannot_be_sent_back(): void
    {
        $this->supportTicket('resolved');
        $this->as('employee')->getJson('/api/staff/tickets/SUP-900')->assertJsonPath('ticket.can_return', false);
        $this->postJson('/api/staff/tickets/SUP-900/return', ['reason' => 'Too late for this.'])->assertForbidden();
    }

    public function test_a_status_needs_a_check_in_and_explains_quiet_time(): void
    {
        config(['presence.mode' => 'flag']);
        $employee = $this->u['employee'];
        app(MonitoringPolicy::class)->accept($employee, null);
        $meeting = ['kind' => 'meeting', 'minutes' => 60, 'note' => 'SECRET-NOTE'];
        $idle = fn () => PresenceCase::query()->where('kind', 'idle_while_checked_in')->first();
        $sweep = fn () => app(Presence::class)->sweep();
        $active = fn () => $this->as('employee')->getJson('/api/browser-history/status', ['X-Digikon-Extension' => '1.3.0', 'X-Digikon-Computer' => 'active'])->assertOk();

        $this->as('employee')->postJson('/api/my/status', $meeting)->assertJsonValidationErrors('kind');
        $this->postJson('/api/attendance/check-in')->assertOk();
        $active();
        $this->as('employee')->postJson('/api/my/status', ['kind' => 'meeting', 'minutes' => 999])->assertJsonValidationErrors('minutes');
        $this->postJson('/api/my/status', $meeting)->assertOk()->assertJsonPath('current.label', 'In a meeting');

        $this->at('2026-11-16 10:50'); // quiet for 50 minutes, in the meeting
        $sweep();
        $this->assertNull($idle());
        $this->at('2026-11-16 11:20'); // it ended at 11:00: only 20 quiet minutes since
        $sweep();
        $this->assertNull($idle());
        $this->at('2026-11-16 11:35');
        $sweep();
        $this->assertSame('reminded', $idle()->status);

        // Saying so afterwards clears a reminder that has not become a flag.
        $this->as('employee')->postJson('/api/my/status', ['kind' => 'outside', 'minutes' => 30])->assertOk();
        $sweep();
        $this->assertSame('cleared', $idle()->status);
        $this->deleteJson('/api/my/status')->assertOk()->assertJsonPath('current', null);

        $this->postJson('/api/my/status', $meeting)->assertOk();
        $colleague = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $team = $this->as($colleague)->getJson('/api/my/team')->assertOk()->assertJsonPath('busy.0.label', 'In a meeting');
        $this->assertStringNotContainsString('SECRET-NOTE', $team->getContent());
        $this->as('admin')->getJson('/api/admin/presence/cases')->assertOk()->assertJsonPath('statuses.0.note', 'SECRET-NOTE');
        $this->as('owner')->getJson('/api/my/status')->assertForbidden();
    }

    public function test_private_report_files_are_encrypted_and_reach_only_the_two_people(): void
    {
        Storage::fake(config('attachments.disk', 'local'));
        $second = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\nSECRET-CONTENT\ntrailer\n<< >>\n%%EOF\n");
        $report = $this->as('employee')->post('/api/my/private-reports', [
            'recipient_id' => $this->u['admin']->id, 'category' => 'other', 'subject' => 'A matter', 'body' => 'Please read the file.', 'hide_name' => 1, 'files' => [$pdf('Eli-Employee-evidence.pdf')],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('report.files.0.name', 'Eli-Employee-evidence.pdf')->json('report');
        $file = PrivateReportFile::query()->sole();

        $stored = Storage::disk($file->disk)->get($file->path);
        $this->assertStringNotContainsString('SECRET-CONTENT', $stored);
        $this->assertStringNotContainsString('Eli', json_encode(DB::table('private_report_files')->get()));
        $this->assertStringNotContainsString((string) $this->u['employee']->id.'/', $file->path);

        $mine = "/api/my/private-reports/{$report['id']}/files/{$file->id}";
        $theirs = "/api/admin/private-reports/{$report['id']}/files/{$file->id}";
        $this->assertStringContainsString('SECRET-CONTENT', $this->get($mine)->assertOk()->streamedContent());

        $views = DB::table('private_report_views')->count();
        $download = $this->as('admin')->get($theirs)->assertOk();
        $this->assertStringContainsString('SECRET-CONTENT', $download->streamedContent());
        $this->assertStringNotContainsString('Eli', (string) $download->headers->get('content-disposition'));
        $this->getJson("/api/admin/private-reports/{$report['id']}")->assertJsonPath('report.files.0.name', "attachment-{$file->id}.pdf");
        $this->assertGreaterThan($views, DB::table('private_report_views')->count());

        $this->as($second)->getJson($theirs)->assertNotFound();
        $colleague = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $this->as($colleague)->getJson($mine)->assertNotFound();
        $this->as('owner')->getJson($theirs)->assertForbidden();

        $this->as('employee')->post("/api/my/private-reports/{$report['id']}/messages", ['body' => 'More.', 'files' => [UploadedFile::fake()->createWithContent('x.exe', 'MZ')]], ['Accept' => 'application/json'])->assertJsonValidationErrors('files');
    }
}
