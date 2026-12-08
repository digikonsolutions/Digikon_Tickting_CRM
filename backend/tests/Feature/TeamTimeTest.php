<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\TeamTask;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\PlanHours;
use App\Services\TimeTracker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks, Stage B: time on tasks, the dashboards and the person view. */
class TeamTimeTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $member;

    private User $mate;

    private int $spaceId;

    private int $listId;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['attendance.require_check_in_for_work' => false]);
        CarbonImmutable::setTestNow('2026-12-02 09:00:00'); // a Wednesday
        \Carbon\Carbon::setTestNow('2026-12-02 09:00:00');
        $this->admin = User::factory()->create(['name' => 'Admin', 'role' => Role::Admin]);
        $this->lead = $this->makeEmployee('Lena Lead');
        $this->member = $this->makeEmployee('Mo Member');
        $this->mate = $this->makeEmployee('Mia Mate');
        $this->spaceId = $this->actingAs($this->admin)->postJson('/api/team/spaces', [
            'name' => 'QA space',
            'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->member->id], ['user_id' => $this->mate->id]],
        ])->json('space.id');
        $this->listId = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Website'])->json('list.id');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    private function task(array $data = []): TeamTask
    {
        $id = $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Fix checkout', 'assignee_ids' => [$this->member->id], ...$data])->assertCreated()->json('task.id');

        return TeamTask::findOrFail($id);
    }

    private function log(User $by, TeamTask $task, int $minutes, string $date = '2026-12-02')
    {
        return $this->actingAs($by)->postJson("/api/team/tasks/{$task->id}/time", ['entry_date' => $date, 'minutes' => $minutes]);
    }

    private function start(User $by, TeamTask $task)
    {
        return $this->actingAs($by)->postJson("/api/team/tasks/{$task->id}/time/start");
    }

    private function running(User $user): ?TimeEntry
    {
        return TimeEntry::query()->where('user_id', $user->id)->where('source', 'timer')->whereNull('ended_at')->first();
    }

    public function test_only_an_employee_on_the_task_logs_time(): void
    {
        $task = $this->task();
        foreach ([$this->mate, $this->lead] as $person) {
            $this->start($person, $task)->assertForbidden();
            $this->log($person, $task, 30)->assertForbidden();
        }
        $this->start($this->admin, $task)->assertForbidden();
        $this->start($this->makeEmployee('Otto'), $task)->assertNotFound();
        $owner = $this->makeOwner($this->makeAgency('Acme'));
        $this->start($owner, $task)->assertNotFound();
        $this->log($owner, $task, 30)->assertNotFound();
        $this->log($this->member, $task, 30)->assertCreated();
    }

    public function test_one_timer_for_everything_and_finishing_the_task_stops_it(): void
    {
        $first = $this->task();
        $second = $this->task(['title' => 'Second']);
        $this->start($this->member, $first)->assertCreated()->assertJsonPath('task.running', true);
        $this->start($this->member, $first)->assertUnprocessable();
        $this->start($this->member, $second)->assertCreated()->assertJsonPath('stopped', true);
        $this->assertSame($second->id, $this->running($this->member)->team_task_id);
        $this->actingAs($this->member)->getJson('/api/time/active')->assertOk()
            ->assertJsonPath('entry.team_task.title', 'Second')->assertJsonPath('entry.team_task.space_id', $this->spaceId);

        CarbonImmutable::setTestNow('2026-12-02 10:30:00');
        \Carbon\Carbon::setTestNow('2026-12-02 10:30:00');
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$second->id}", ['status' => 'done'])->assertOk()->assertJsonPath('task.logged_minutes', 90);
        $this->assertNull($this->running($this->member));
        $this->start($this->member, $second)->assertUnprocessable();
    }

    public function test_leaving_the_task_the_space_or_work_stops_the_timer(): void
    {
        $task = $this->task();
        $this->start($this->member, $task)->assertCreated();
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$task->id}", ['assignee_ids' => []])->assertOk();
        $this->assertNull($this->running($this->member));

        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$task->id}", ['assignee_ids' => [$this->member->id]])->assertOk();
        $this->start($this->member, $task)->assertCreated();
        app(TimeTracker::class)->stopForUser($this->member, 'check_out');
        $this->assertNull($this->running($this->member));

        $this->start($this->member, $task)->assertCreated();
        $this->actingAs($this->admin)->patchJson("/api/team/lists/{$this->listId}", ['archived' => true])->assertOk();
        $this->assertNull($this->running($this->member));

        $this->actingAs($this->admin)->patchJson("/api/team/lists/{$this->listId}", ['archived' => false])->assertOk();
        $this->start($this->member, $task)->assertCreated();
        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->spaceId}", ['members' => [['user_id' => $this->lead->id, 'is_lead' => true]]])->assertOk();
        $this->assertNull($this->running($this->member));
    }

    public function test_the_manual_entry_rules_are_the_same_as_everywhere(): void
    {
        $task = $this->task();
        $this->log($this->member, $task, 0)->assertUnprocessable();
        $this->log($this->member, $task, 13 * 60)->assertUnprocessable();
        $this->log($this->member, $task, 30, '2026-12-03')->assertUnprocessable();
        $this->log($this->member, $task, 30, '2026-11-01')->assertUnprocessable();
        $id = $this->log($this->member, $task, 30)->assertCreated()->json('task.time_entries.0.id');
        $this->actingAs($this->member)->patchJson("/api/time/{$id}", ['minutes' => 45])->assertOk();
        $this->actingAs($this->admin)->deleteJson("/api/time/{$id}")->assertUnprocessable();
        $this->actingAs($this->admin)->deleteJson("/api/time/{$id}", ['reason' => 'Wrong task'])->assertOk();
    }

    public function test_work_needs_a_check_in_like_all_work(): void
    {
        config(['attendance.require_check_in_for_work' => true]);
        $task = $this->task();
        $this->start($this->member, $task)->assertUnprocessable()->assertJsonValidationErrors('attendance');
        $this->log($this->member, $task, 30)->assertUnprocessable()->assertJsonValidationErrors('attendance');
    }

    public function test_a_task_with_time_is_not_deleted(): void
    {
        $task = $this->task();
        $step = $this->task(['title' => 'Step', 'parent_id' => $task->id]);
        $this->log($this->member, $step, 30)->assertCreated();
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$step->id}")->assertUnprocessable();
        $this->actingAs($this->admin)->deleteJson("/api/team/tasks/{$task->id}")->assertUnprocessable();
        $this->actingAs($this->lead)->getJson("/api/team/tasks/{$task->id}")->assertJsonPath('task.permissions.delete', false);
    }

    public function test_task_time_is_in_the_one_timesheet_counted_once(): void
    {
        $task = $this->task();
        $this->log($this->member, $task, 90)->assertCreated();
        $week = $this->actingAs($this->member)->getJson('/api/time/week')->assertOk()->json();
        $this->assertEquals(1.5, $week['totals']['logged_hours']);
        $this->assertSame('Fix checkout', $week['team_tasks'][0]['title']);
    }

    public function test_project_time_is_counted_once_in_the_timesheet(): void
    {
        $agency = $this->makeAgency('Acme');
        $this->setUpWeek();
        $project = $this->book($this->hold($this->member, $agency, $this->makeOwner($agency)), 'in_progress', [[$this->monday, 4]]);
        TimeEntry::create(['work_item_id' => $project->id, 'user_id' => $this->member->id, 'entry_date' => '2026-12-02', 'minutes' => 60, 'source' => 'manual']);

        $this->assertEquals(1.0, $this->actingAs($this->member)->getJson('/api/time/week')->assertOk()->json('totals.logged_hours'));
    }

    public function test_the_dashboard_gives_each_person_their_own_view(): void
    {
        $task = $this->task(['due_date' => '2026-12-01', 'estimate_hours' => 4]);
        $this->task(['title' => 'Today', 'due_date' => '2026-12-02']);
        $this->task(['title' => 'Friday', 'due_date' => '2026-12-04']);
        $this->task(['title' => 'Next month', 'due_date' => '2027-01-04']);
        $theirs = $this->task(['title' => 'Mate work', 'assignee_ids' => [$this->mate->id], 'estimate_hours' => 2]);
        $this->log($this->member, $task, 60)->assertCreated();
        $this->log($this->mate, $theirs, 30)->assertCreated();
        $this->start($this->mate, $theirs)->assertCreated();

        $mine = $this->actingAs($this->member)->getJson('/api/team/dashboard')->assertOk()->json();
        $this->assertSame(['Fix checkout'], array_column($mine['my_tasks']['overdue'], 'title'));
        $this->assertSame(['Today'], array_column($mine['my_tasks']['today'], 'title'));
        $this->assertSame(['Friday'], array_column($mine['my_tasks']['week'], 'title'));
        $this->assertSame(['Next month'], array_column($mine['my_tasks']['later'], 'title'));
        $this->assertSame(60, $mine['me']['week_minutes']);
        $this->assertFalse($mine['sees_team']);
        $this->assertSame([[], []], [$mine['working_now'], $mine['workload']]);
        $this->assertSame(['Mo Member'], array_column(array_column($mine['hours']['people'], 'user'), 'name'));
        $this->assertSame(60, $mine['hours']['total_minutes']);
        $this->assertNull($mine['hours']['lists'][0]['estimate_hours']);
        $this->assertSame(5, $mine['progress'][0]['open']);
        $this->assertSame(1, $mine['progress'][0]['overdue']);

        foreach ([$this->lead, $this->admin] as $viewer) {
            $all = $this->actingAs($viewer)->getJson('/api/team/dashboard')->assertOk()->json();
            $this->assertSame('Mate work', $all['working_now'][0]['task']['title']);
            $this->assertSame(90, $all['hours']['total_minutes']);
            $this->assertSame(90, $all['hours']['lists'][0]['total_minutes']);
            $this->assertEquals(6, $all['hours']['lists'][0]['estimate_hours']);
            $load = collect($all['workload'])->keyBy('user.name');
            $this->assertSame(4, $load['Mo Member']['open_tasks']);
            $this->assertEquals(4, $load['Mo Member']['estimated_hours']);
            // Who is timing right now shows on their own row, for the Team today panel.
            $timing = collect($all['workload'])->firstWhere('working_on.task.title', 'Mate work');
            $this->assertNotNull($timing);
            $this->assertNull($load['Mo Member']['working_on']);
            $this->assertIsInt($load['Mo Member']['today_minutes']);
            $this->assertIsNumeric($load['Mo Member']['today_hours']);
            $this->assertIsInt($load['Mo Member']['due_today']);
        }
        $this->assertNull($this->actingAs($this->admin)->getJson('/api/team/dashboard')->json('me'));
        $this->assertSame(0, $this->actingAs($this->member)->getJson('/api/team/dashboard?period=day&date=2026-12-01')->json('hours.total_minutes'));
        $this->actingAs($this->makeOwner($this->makeAgency('Acme')))->getJson('/api/team/dashboard')->assertNotFound();
    }

    public function test_the_lead_and_admin_see_a_summary_and_what_needs_attention_and_a_member_does_not(): void
    {
        $this->task(['title' => 'Late', 'due_date' => '2026-12-01']);
        $this->task(['title' => 'Today', 'due_date' => '2026-12-02']);
        $stuck = $this->task(['title' => 'Stuck']);
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$stuck->id}", ['status' => 'blocked', 'blocked_reason' => 'Waiting for the logo'])->assertOk();
        $this->start($this->mate, $this->task(['title' => 'Busy', 'assignee_ids' => [$this->mate->id]]))->assertCreated();

        foreach ([$this->lead, $this->admin] as $viewer) {
            $all = $this->actingAs($viewer)->getJson('/api/team/dashboard')->assertOk()->json();
            $this->assertEquals(['open' => 4, 'in_review' => 0, 'blocked' => 1, 'overdue' => 1, 'due_today' => 1, 'timing_now' => 1, 'over_capacity' => 0, 'capacity_hours' => 108, 'planned_hours' => 0, 'free_hours' => 108, 'overload_hours' => 0], $all['summary']);
            $this->assertSame(['Stuck'], array_column($all['attention']['blocked'], 'title'));
            $this->assertSame(['Late'], array_column($all['attention']['overdue'], 'title'));
        }

        $mine = $this->actingAs($this->member)->getJson('/api/team/dashboard')->assertOk()->json();
        $this->assertNull($mine['summary']);
        $this->assertSame(['blocked' => [], 'overdue' => []], $mine['attention']);
        $this->assertSame([], $mine['spaces_without_lead']);
    }

    public function test_the_people_on_a_task_hear_when_a_lead_approves_it_or_sends_it_back(): void
    {
        $approved = $this->task(['title' => 'Logo']);
        $sentBack = $this->task(['title' => 'Banner']);
        foreach ([$approved, $sentBack] as $task) {
            $this->actingAs($this->member)->patchJson("/api/team/tasks/{$task->id}", ['status' => 'in_review'])->assertOk();
        }

        Notification::fake();
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$approved->id}", ['status' => 'done'])->assertOk();
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$sentBack->id}", ['status' => 'in_progress'])->assertOk();
        Notification::assertSentTo($this->member, \App\Notifications\TeamTaskNotice::class, fn ($n) => $n->payload['title'] === 'Your task was approved' && str_contains($n->payload['body'], 'Logo'));
        Notification::assertSentTo($this->member, \App\Notifications\TeamTaskNotice::class, fn ($n) => $n->payload['title'] === 'Your task was sent back' && str_contains($n->payload['body'], 'In progress'));
        Notification::assertNotSentTo($this->lead, \App\Notifications\TeamTaskNotice::class);

        // A person moving their own task out of review is not a decision, and nobody is told about it.
        $own = $this->task(['title' => 'Own']);
        Notification::fake();
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$own->id}", ['status' => 'in_review'])->assertOk();
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$own->id}", ['status' => 'in_progress'])->assertOk();
        Notification::assertNotSentTo($this->member, \App\Notifications\TeamTaskNotice::class);
    }

    public function test_workload_and_the_summary_count_the_same_tasks(): void
    {
        $parent = $this->task(['title' => 'Checkout']);
        $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Step', 'parent_id' => $parent->id, 'assignee_ids' => [$this->member->id]])->assertCreated();
        $this->task(['title' => 'Other']);

        $all = $this->actingAs($this->lead)->getJson('/api/team/dashboard')->assertOk()->json();
        $this->assertSame(2, $all['summary']['open']);
        $this->assertSame(2, collect($all['workload'])->firstWhere('user.name', 'Mo Member')['open_tasks']);
        $this->assertSame(2, $all['progress'][0]['open']);
    }

    public function test_a_lead_sees_the_tasks_waiting_for_review_and_can_approve_or_send_one_back(): void
    {
        $first = $this->task(['title' => 'Logo']);
        $second = $this->task(['title' => 'Banner']);
        $this->task(['title' => 'Not yet']);
        foreach ([$first, $second] as $task) {
            $this->actingAs($this->member)->patchJson("/api/team/tasks/{$task->id}", ['status' => 'in_review'])->assertOk();
        }

        foreach ([$this->lead, $this->admin] as $viewer) {
            $this->assertEqualsCanonicalizing(['Logo', 'Banner'], array_column($this->actingAs($viewer)->getJson('/api/team/dashboard')->json('review'), 'title'));
        }
        $this->assertSame([], $this->actingAs($this->member)->getJson('/api/team/dashboard')->json('review'));

        // Approving finishes it; sending it back moves it to In progress. Either way it leaves the queue.
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$first->id}", ['status' => 'done'])->assertOk();
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$second->id}", ['status' => 'in_progress'])->assertOk();
        $this->actingAs($this->lead)->postJson("/api/team/tasks/{$second->id}/comments", ['body' => 'Sent back: make the logo bigger'])->assertSuccessful();
        $this->assertSame([], $this->actingAs($this->lead)->getJson('/api/team/dashboard')->json('review'));
    }

    public function test_the_admin_is_shown_spaces_that_nobody_leads(): void
    {
        // The three starting spaces have no lead yet; the space made in setUp has one.
        $names = fn () => array_column($this->actingAs($this->admin)->getJson('/api/team/dashboard')->json('spaces_without_lead'), 'name');
        $this->assertSame(['Ads', 'Company', 'Web'], $names());
        $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Leaderless', 'members' => [['user_id' => $this->member->id]]])->assertCreated();
        $this->assertContains('Leaderless', $names());
        $this->assertNotContains('QA space', $names());
        $this->assertSame([], $this->actingAs($this->lead)->getJson('/api/team/dashboard')->json('spaces_without_lead'));
    }

    public function test_the_admin_is_shown_empty_departments_and_unassigned_work_but_a_lead_is_not(): void
    {
        $needs = $this->actingAs($this->admin)->getJson('/api/team/dashboard')->json('needs_you');
        $this->assertContains('Ads', array_column($needs['empty_spaces'], 'name'));
        $this->assertArrayHasKey('unassigned_tasks', $needs);
        $this->assertIsArray($needs['overloaded']);
        $this->assertSame($needs['unassigned_tasks'], array_sum(array_column($needs['unassigned_by_space'], 'count')));
        $workload = $this->actingAs($this->admin)->getJson('/api/team/dashboard')->json('workload');
        $this->assertNotEmpty($workload);
        $this->assertArrayHasKey('capacity_hours', $workload[0]);
        $this->assertNull($this->actingAs($this->lead)->getJson('/api/team/dashboard')->json('needs_you'));
    }

    public function test_a_task_on_the_dashboard_carries_its_spaces_own_steps(): void
    {
        $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/statuses", ['name' => 'Waiting for client', 'base' => 'in_progress'])->assertSuccessful();
        $this->task(['title' => 'Own step', 'due_date' => '2026-12-04']);
        $row = $this->actingAs($this->member)->getJson('/api/team/dashboard')->assertOk()->json('my_tasks.week.0');
        $this->assertSame('Waiting for client', $row['space']['steps'][0]['name']);
        $this->assertSame('in_progress', $row['space']['steps'][0]['base']);
    }

    public function test_timing_a_team_task_adds_nothing_to_what_an_agency_sees_of_activity(): void
    {
        $agency = $this->makeAgency('Acme');
        $owner = $this->makeOwner($agency);
        $this->hold($this->member, $agency, $owner)->forceFill(['started_at' => '2026-11-01 00:00:00'])->save();
        $before = \App\Models\EmployeeActivityLog::query()->count();
        $this->start($this->member, $this->task())->assertCreated();
        $this->log($this->member, $this->task(['title' => 'Other']), 30)->assertCreated();
        $this->assertSame($before, \App\Models\EmployeeActivityLog::query()->count());
        $this->assertSame([], $this->actingAs($owner)->getJson('/api/agency/monitoring/activity?from=2026-12-01&to=2026-12-02')->assertOk()->json('events'));
    }

    public function test_the_person_view_is_for_the_lead_of_their_space_and_the_admin(): void
    {
        $task = $this->task();
        $this->log($this->member, $task, 60)->assertCreated();
        foreach ([$this->lead, $this->admin] as $viewer) {
            $this->actingAs($viewer)->getJson("/api/team/people/{$this->member->id}")->assertOk()
                ->assertJsonPath('total_minutes', 60)->assertJsonPath('tasks.0.person_minutes', 60)->assertJsonPath('entries.0.task.title', 'Fix checkout');
        }
        $this->actingAs($this->mate)->getJson("/api/team/people/{$this->member->id}")->assertNotFound();
        $this->actingAs($this->lead)->getJson("/api/team/people/{$this->makeEmployee('Otto')->id}")->assertNotFound();
        $owner = $this->makeOwner($this->makeAgency('Acme'));
        $this->actingAs($owner)->getJson("/api/team/people/{$this->member->id}")->assertNotFound();
        $this->actingAs($this->admin)->getJson("/api/team/people/{$owner->id}")->assertNotFound();
    }

    public function test_a_member_sees_only_their_own_time_on_a_task(): void
    {
        $task = $this->task(['assignee_ids' => [$this->member->id, $this->mate->id]]);
        $this->log($this->member, $task, 60)->assertCreated();
        $this->log($this->mate, $task, 30)->assertCreated();
        $this->actingAs($this->member)->getJson("/api/team/tasks/{$task->id}")->assertJsonPath('task.logged_minutes', 60)->assertJsonCount(1, 'task.time_entries');
        $this->actingAs($this->lead)->getJson("/api/team/tasks/{$task->id}")->assertJsonPath('task.logged_minutes', 90)->assertJsonCount(2, 'task.time_entries');
    }

    public function test_only_the_admin_exports_hours(): void
    {
        $this->log($this->member, $this->task(['title' => '=cmd']), 60)->assertCreated();
        $this->actingAs($this->lead)->get('/api/team/hours/export')->assertForbidden();
        $csv = $this->actingAs($this->admin)->get('/api/team/hours/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Mo Member', $csv);
        $this->assertStringContainsString("'=cmd", $csv);
    }

    public function test_no_agency_plan_or_agency_screen_sees_task_time(): void
    {
        $agency = Agency::create(['name' => 'Acme']);
        $owner = $this->makeOwner($agency);
        $this->hold($this->member, $agency, $owner)->forceFill(['started_at' => '2026-11-01 00:00:00'])->save();
        $period = ['start' => '2026-12-01', 'end' => '2026-12-31'];
        $task = $this->task();
        $this->start($this->member, $task)->assertCreated();
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
        \Carbon\Carbon::setTestNow('2026-12-02 10:00:00');
        $this->assertSame(0, app(PlanHours::class)->usedMinutes($agency->id, $period, true));
        $this->actingAs($this->member)->postJson('/api/time/stop')->assertOk()->assertJsonPath('entry.minutes', 60);
        $this->assertSame(0, app(PlanHours::class)->usedMinutes($agency->id, $period, true));

        $performance = $this->actingAs($owner)->getJson("/api/agency/employees/{$this->member->id}/performance?from=2026-12-01&to=2026-12-02")->assertOk();
        $this->assertEquals(0, $performance->json('totals.logged_hours'));

    }
}
