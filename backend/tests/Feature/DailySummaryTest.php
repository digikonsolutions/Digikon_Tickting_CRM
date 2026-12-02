<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\HoursRequest;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The agency's "Today": its own tickets only, by plain rules, with an in-app reminder each working morning. */
class DailySummaryTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private User $otherClient;

    private WorkItem $project;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00', config('app.timezone')));
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = $this->person(Role::AgencyOwner, $this->agency);
        $this->client = $this->person(Role::AgencyClient, $this->agency);
        $this->otherClient = $this->person(Role::AgencyClient, $this->agency);
        $this->project = $this->project($this->agency, $this->client, 'Dentist site');
    }

    public function test_nothing_to_do_says_all_clear(): void
    {
        $this->read($this->owner)->assertOk()->assertJsonPath('total', 0)->assertJsonPath('sections', [])->assertJsonPath('headline', 'All clear: nothing needs you right now.');
    }

    public function test_what_waits_on_the_agency_comes_first_and_the_rest_follows(): void
    {
        $this->support(['status' => 'waiting_agency', 'waiting_since' => now()->subDays(2), 'waiting_reason' => 'We need the login page link']);
        $this->support(['status' => 'resolved', 'resolved_at' => now()->subDay()]);
        $this->work(['status' => 'in_review', 'title' => 'Review me']);
        $late = $this->work(['status' => 'todo', 'due_date' => '2026-11-27', 'title' => 'Late one']);
        $this->work(['status' => 'blocked', 'title' => 'Stuck']);
        $asked = $this->work(['status' => 'in_progress', 'title' => 'Needs hours']);
        HoursRequest::create(['ticket_id' => $asked->id, 'agency_id' => $this->agency->id, 'work_item_id' => $this->project->id, 'employee_id' => $this->project->employee_id, 'requested_by' => $this->project->employee_id, 'hours' => 2, 'reason' => 'Bigger than expected', 'status' => 'pending']);

        $response = $this->read($this->owner)->assertOk()->assertJsonPath('total', 6)->assertJsonPath('waiting_on_you', 4)
            ->assertJsonPath('headline', '4 items are waiting on you, 2 more to keep an eye on.');

        $this->assertSame(['support_reply', 'review', 'hours', 'confirm', 'overdue', 'blocked'], array_column($response->json('sections'), 'key'));
        $this->assertSame('Waiting 2 days: We need the login page link', $response->json('sections.0.items.0.detail'));
        $this->assertSame('Emma Employee · 2 more hours asked for', $response->json('sections.2.items.0.detail'));
        $this->assertSame(['Late one', 'Emma Employee · Due 27 Nov'], [$response->json('sections.4.items.0.title'), $response->json('sections.4.items.0.detail')]);
        $this->assertSame("/agency/projects/{$this->project->id}", $response->json('sections.4.items.0.link'));
        $this->assertNotNull($late);
    }

    public function test_a_ticket_has_no_news_only_when_nothing_the_agency_can_see_happened(): void
    {
        $silent = $this->work(['status' => 'in_progress', 'title' => 'Silent']);
        $talked = $this->work(['status' => 'in_progress', 'title' => 'Talked about']);
        $hidden = $this->work(['status' => 'in_progress', 'title' => 'Only internal talk']);
        DB::table('tickets')->update(['updated_at' => now()->subDays(5)]);
        TicketComment::create(['ticket_id' => $talked->id, 'user_id' => $this->owner->id, 'body' => 'On it', 'is_internal' => false]);
        TicketComment::create(['ticket_id' => $hidden->id, 'user_id' => $this->project->employee_id, 'body' => 'Secret note', 'is_internal' => true]);

        $response = $this->read($this->owner)->assertJsonPath('sections.0.key', 'quiet')->assertJsonPath('sections.0.count', 2);

        $titles = array_column($response->json('sections.0.items'), 'title');
        sort($titles);
        $this->assertSame(['Only internal talk', 'Silent'], $titles);
        $this->assertStringNotContainsString('Secret note', $response->getContent());
        $this->assertNotNull($silent);
    }

    public function test_projects_without_dates_are_listed_and_long_lists_are_cut_but_counted(): void
    {
        $this->project->forceFill(['awaiting_schedule' => true])->save();
        foreach (range(1, 7) as $n) {
            $this->work(['status' => 'in_review']);
        }

        $response = $this->read($this->owner)->assertJsonPath('sections.0.count', 7)->assertJsonCount(5, 'sections.0.items')
            ->assertJsonPath('sections.1.key', 'awaiting_schedule')->assertJsonPath('sections.1.items.0.title', 'Dentist site');
        $this->assertSame(8, $response->json('total'));
    }

    public function test_another_agency_is_never_read_and_staff_names_stay_off_support_tickets(): void
    {
        $other = Agency::create(['name' => 'Contoso']);
        $theirs = $this->person(Role::AgencyOwner, $other);
        $theirProject = $this->project($other, $theirs, 'Their secret project');
        $this->work(['status' => 'in_review', 'title' => 'Their ticket'], $theirProject);
        $staff = User::factory()->create(['role' => Role::Employee, 'name' => 'Zed Staff']);
        $this->support(['status' => 'waiting_agency', 'waiting_since' => now(), 'assigned_to_id' => $staff->id, 'title' => 'Mine']);

        $mine = $this->read($this->owner)->assertJsonPath('total', 1);

        $this->assertStringNotContainsString('Their', $mine->getContent());
        $this->assertStringNotContainsString('Zed Staff', $mine->getContent());
        $this->read($theirs)->assertJsonPath('total', 1)->assertJsonPath('sections.0.items.0.title', 'Their ticket');
    }

    public function test_a_client_sees_only_their_own_work(): void
    {
        $this->work(['status' => 'in_review', 'title' => 'In my project']);
        $others = $this->project($this->agency, $this->otherClient, 'Gym site');
        $this->work(['status' => 'in_review', 'title' => 'Not mine'], $others);
        $this->support(['status' => 'resolved', 'resolved_at' => now(), 'created_by' => $this->client->id, 'title' => 'My question']);
        $this->support(['status' => 'resolved', 'resolved_at' => now(), 'created_by' => $this->otherClient->id, 'title' => 'Another question']);

        $response = $this->read($this->client)->assertJsonPath('total', 2);

        $this->assertStringContainsString('In my project', $response->getContent());
        $this->assertStringContainsString('My question', $response->getContent());
        $this->assertStringNotContainsString('Not mine', $response->getContent());
        $this->assertStringNotContainsString('Another question', $response->getContent());
        $this->read($this->owner)->assertJsonPath('total', 4);
    }

    public function test_a_project_needing_more_hours_than_are_scheduled_before_its_date_is_flagged_ahead_of_time(): void
    {
        // 12 h scheduled before 11 Dec. Eight 2-hour tickets are 16 h of work, minus 2 h already logged on one of them.
        foreach (range(1, 8) as $n) {
            $ticket = $this->work(['status' => 'todo', 'estimated_hours' => 2, 'title' => "Part {$n}"]);
        }
        DB::table('time_entries')->insert(['ticket_id' => $ticket->id, 'work_item_id' => $this->project->id, 'user_id' => $this->project->employee_id, 'entry_date' => '2026-11-30', 'minutes' => 120, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->read($this->owner)->assertOk();

        $section = collect($response->json('sections'))->firstWhere('key', 'at_risk');
        $this->assertSame(1, $section['count']);
        $this->assertSame('Dentist site', $section['items'][0]['title']);
        $this->assertSame('Emma Employee · Due 11 Dec: about 2 h more work than is scheduled', $section['items'][0]['detail']);
        $this->assertFalse($section['waiting_on_you']);
        $this->assertNull(collect($this->read($this->otherClient)->json('sections'))->firstWhere('key', 'at_risk'), 'Another client never sees this project');
    }

    public function test_a_project_with_enough_time_or_far_off_or_overdue_is_not_flagged(): void
    {
        $this->work(['status' => 'todo', 'estimated_hours' => 5]);
        $far = $this->project($this->agency, $this->client, 'Far away');
        $far->forceFill(['due_date' => '2027-03-01'])->save();
        $this->work(['status' => 'todo', 'estimated_hours' => 30], $far);

        $keys = array_column($this->read($this->owner)->json('sections'), 'key');

        $this->assertNotContains('at_risk', $keys);
    }

    public function test_the_owner_hears_when_the_months_hours_near_the_plan_or_the_plan_is_ending(): void
    {
        \App\Models\AgencyContract::create([
            'agency_id' => $this->agency->id, 'plan_name' => 'Growth', 'status' => 'active', 'hours_per_month' => 13,
            'start_date' => '2026-11-01', 'end_date' => '2026-12-10',
        ]);

        // December: the 12 scheduled hours of the project fall in this month.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', config('app.timezone')));
        $owner = collect($this->read($this->owner)->json('sections'))->firstWhere('key', 'plan');

        $this->assertSame(['Hours this month', 'Plan ending'], array_column($owner['items'], 'title'));
        $this->assertSame('12 h booked of 13 h in your plan', $owner['items'][0]['detail']);
        $this->assertSame('Ends in 9 days', $owner['items'][1]['detail']);
        $this->assertNull(collect($this->read($this->client)->json('sections'))->firstWhere('key', 'plan'), 'Plan business is for the owner');
    }

    public function test_only_active_agency_owners_and_clients_may_read_it(): void
    {
        $this->getJson('/api/agency/daily-summary')->assertUnauthorized();
        foreach ([Role::Admin, Role::Employee] as $role) {
            $this->read(User::factory()->create(['role' => $role]))->assertForbidden();
        }
        $this->agency->forceFill(['status' => 'suspended'])->save();
        $this->read($this->owner->fresh())->assertForbidden();
    }

    public function test_the_morning_reminder_goes_once_in_the_app_only_to_those_with_something_to_see(): void
    {
        $this->work(['status' => 'in_review']);

        $this->artisan('summary:daily --dry-run')->expectsOutput('Would send: 2')->assertSuccessful();
        $this->assertSame(0, DB::table('notifications')->count());

        // The owner and the client whose project it is; the other client has nothing to see.
        $this->artisan('summary:daily')->expectsOutput('Sent: 2')->assertSuccessful();
        $this->artisan('summary:daily')->expectsOutput('Sent: 0')->assertSuccessful();
        $rows = DB::table('notifications')->get();
        $this->assertSame([$this->owner->id, $this->client->id], $rows->pluck('notifiable_id')->sort()->values()->all());
        $this->assertSame('1 item is waiting on you, 0 more to keep an eye on.', json_decode($rows[0]->data)->body);

        $this->travel(1)->days();
        $this->artisan('summary:daily')->expectsOutput('Sent: 2')->assertSuccessful();
    }

    public function test_the_reminder_never_uses_email(): void
    {
        Notification::fake();
        $this->work(['status' => 'in_review']);

        $this->artisan('summary:daily')->assertSuccessful();

        Notification::assertSentTo($this->owner, \App\Notifications\DailyReminder::class, fn ($notice, array $channels): bool => $channels === ['database']);
    }

    private function read(User $user): TestResponse
    {
        return $this->actingAs($user)->getJson('/api/agency/daily-summary');
    }

    private function person(Role $role, Agency $agency): User
    {
        return User::factory()->create(['role' => $role, 'agency_id' => $agency->id, 'is_active' => true]);
    }

    private function project(Agency $agency, User $client, string $title): WorkItem
    {
        $employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Emma Employee']);
        $assignment = EmployeeAssignment::create(['holder_id' => $client->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);

        $project = WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $client->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => $title, 'description' => 'Work.', 'estimated_hours' => 20, 'start_date' => '2026-11-23', 'due_date' => '2026-12-11', 'status' => 'in_progress',
        ]);
        // Plenty of scheduled time before the due date, so only the tests about running short see a project at risk.
        DB::table('work_item_allocations')->insert(['work_item_id' => $project->id, 'employee_id' => $employee->id, 'work_date' => '2026-12-02', 'hours' => 6, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('work_item_allocations')->insert(['work_item_id' => $project->id, 'employee_id' => $employee->id, 'work_date' => '2026-12-03', 'hours' => 6, 'created_at' => now(), 'updated_at' => now()]);

        return $project;
    }

    private function work(array $extra, ?WorkItem $project = null): Ticket
    {
        $project ??= $this->project;
        $this->number++;

        return Ticket::create([
            'agency_id' => $project->agency_id, 'work_item_id' => $project->id, 'created_by' => $project->client_id, 'number' => $this->number,
            'title' => 'Ticket '.$this->number, 'description' => 'Do it.', 'estimated_hours' => 1, 'position' => $this->number, 'status' => 'todo', ...$extra,
        ]);
    }

    private function support(array $extra): Ticket
    {
        $this->number++;

        // Forced: the waiting and solved times are set by the workflow, not by a form.
        return Ticket::forceCreate([
            'agency_id' => $this->agency->id, 'created_by' => $this->owner->id, 'number' => $this->number, 'ref' => 'DG-'.(7000 + $this->number),
            'title' => 'Help '.$this->number, 'description' => 'Please.', 'priority' => 'normal', 'status' => 'new', 'type' => 'technical_support', 'kind' => 'support', ...$extra,
        ]);
    }
}
