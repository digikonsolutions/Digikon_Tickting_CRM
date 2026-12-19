<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\TicketSuggestions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The owner's Monday digest and the "split this ticket" nudge: plain rules, own agency only, in the app only. */
class WeeklyDigestTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private WorkItem $project;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00', config('app.timezone')));
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->project = $this->project($this->agency, $this->client, '2026-12-10');
    }

    public function test_the_week_is_told_in_plain_sentences_with_counts_only(): void
    {
        $this->ticket('done', now()->subDays(2));
        $this->ticket('done', now()->subDays(3));
        $this->ticket('done', now()->subDays(20));
        $this->ticket('todo', now()->subDay());
        DB::table('work_items')->where('id', $this->project->id)->update(['updated_at' => now()]);
        $this->project($this->agency, $this->client, '2026-12-01', status: 'completed', completedAt: now()->subDays(2));
        $other = Agency::create(['name' => 'Contoso']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);
        $this->ticket('done', now()->subDay(), $this->project($other, $theirs, '2026-12-09'));

        $report = app(\App\Services\WeeklyDigest::class)->build($this->owner);

        $this->assertSame('Last 7 days: 2 tickets finished, 1 project completed. Next 7 days: 1 project due, 1 may miss its date.', $report['headline']);
        $this->assertSame('2026-W50', $report['week']);
    }

    public function test_an_agency_with_nothing_to_say_gets_no_digest_and_a_week_is_told_once(): void
    {
        $empty = Agency::create(['name' => 'Empty']);
        User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $empty->id, 'is_active' => true]);
        $this->ticket('done', now()->subDay());

        $this->artisan('digest:weekly --dry-run')->expectsOutput('Would send: 1')->assertSuccessful();
        $this->assertSame(0, DB::table('notifications')->count());
        $this->artisan('digest:weekly')->expectsOutput('Sent: 1')->assertSuccessful();
        $this->artisan('digest:weekly')->expectsOutput('Sent: 0')->assertSuccessful();

        $row = DB::table('notifications')->sole();
        $this->assertSame($this->owner->id, (int) $row->notifiable_id);
        $this->assertSame('Your week', json_decode($row->data)->title);
        // The next week has its own news and its own notice.
        $this->travel(7)->days();
        $this->ticket('done', now()->subDay());
        $this->artisan('digest:weekly')->expectsOutput('Sent: 1')->assertSuccessful();
    }

    public function test_the_digest_is_emailed_only_when_the_owner_turns_it_on_and_clients_do_not_get_it(): void
    {
        Notification::fake();
        $this->ticket('done', now()->subDay());
        $this->ticket('done', now()->subDay());

        $this->artisan('digest:weekly')->assertSuccessful();

        Notification::assertSentTo($this->owner, \App\Notifications\WeeklyDigestNotice::class, fn ($notice, array $channels): bool => $channels === ['database']);
        Notification::assertNotSentTo($this->client, \App\Notifications\WeeklyDigestNotice::class);
    }

    public function test_with_email_on_the_owner_gets_the_week_and_its_numbers_by_email(): void
    {
        Notification::fake();
        app(\App\Services\NotificationPreferences::class)->update($this->owner, [['type' => 'weekly_digest', 'email' => true, 'in_app' => false]]);
        $done = $this->ticket('done', now()->subDay());
        DB::table('ticket_events')->insert(['ticket_id' => $done->id, 'work_item_id' => $this->project->id, 'actor_name' => 'Ann', 'type' => 'status_changed', 'visibility' => 'public', 'payload' => json_encode(['from' => 'in_review', 'to' => 'done']), 'created_at' => now()->subDay()]);

        $this->artisan('digest:weekly')->assertSuccessful();

        Notification::assertSentTo($this->owner, \App\Notifications\WeeklyDigestNotice::class, function ($notice, array $channels): bool {
            // In the app stays on (it is what stops a week being told twice).
            $this->assertSame(['database', 'mail'], $channels);
            $mail = $notice->toMail($this->owner);
            $this->assertSame('Your week at Northwind', $mail->subject);
            $this->assertContains('- Tickets finished: 1 (0 the week before)', $mail->introLines);
            $this->assertStringEndsWith('/agency/reports', $mail->actionUrl);

            return true;
        });
    }

    public function test_a_big_estimate_gets_a_nudge_to_split_and_a_normal_one_does_not(): void
    {
        $this->assertNull(TicketSuggestions::sizeHint(null));
        $this->assertNull(TicketSuggestions::sizeHint(8.0));
        $this->assertSame('12 h is a lot for one ticket. Smaller tickets are easier to finish, review and approve one by one: consider splitting it.', TicketSuggestions::sizeHint(12.0));

        $this->actingAs($this->owner)->postJson('/api/agency/ticket-suggestions', ['title' => 'Rebuild the whole site', 'estimated_hours' => 20])->assertOk()
            ->assertJsonPath('size_hint', '20 h is a lot for one ticket. Smaller tickets are easier to finish, review and approve one by one: consider splitting it.');
        $this->actingAs($this->owner)->postJson('/api/agency/ticket-suggestions', ['title' => 'Fix the logo', 'estimated_hours' => 2])->assertOk()->assertJsonPath('size_hint', null);
    }

    private function project(Agency $agency, User $client, string $due, string $status = 'in_progress', ?\DateTimeInterface $completedAt = null): WorkItem
    {
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $client->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);

        return WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $client->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => 'Site', 'description' => 'Work.', 'estimated_hours' => 20, 'start_date' => '2026-11-23', 'due_date' => $due, 'status' => $status, 'completed_at' => $completedAt,
        ]);
    }

    private function ticket(string $status, $updated, ?WorkItem $project = null): Ticket
    {
        $project ??= $this->project;
        $this->number++;
        $ticket = Ticket::create([
            'agency_id' => $project->agency_id, 'work_item_id' => $project->id, 'created_by' => $project->client_id, 'number' => $this->number,
            'title' => 'Ticket '.$this->number, 'description' => 'Do it.', 'estimated_hours' => 1, 'position' => $this->number, 'status' => $status,
        ]);
        DB::table('tickets')->where('id', $ticket->id)->update(['updated_at' => $updated]);

        return $ticket;
    }
}
