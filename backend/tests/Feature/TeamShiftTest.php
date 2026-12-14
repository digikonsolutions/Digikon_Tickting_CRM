<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Shift work: a department lead or the administrator hands some of one person's open tasks to another. */
class TeamShiftTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $busy;

    private User $calm;

    private User $outsider;

    private TeamList $web;

    private TeamList $ads;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->lead = User::factory()->create(['role' => Role::Employee, 'name' => 'Lena Lead']);
        $this->busy = User::factory()->create(['role' => Role::Employee, 'name' => 'Busy Bee']);
        $this->calm = User::factory()->create(['role' => Role::Employee, 'name' => 'Calm Cat']);
        $this->outsider = User::factory()->create(['role' => Role::Employee, 'name' => 'Ola Other']);
        $this->web = $this->department('QA Web', [[$this->lead, true], [$this->busy, false], [$this->calm, false]]);
        // Ads: Busy Bee works there too, but Calm Cat does not, and Lena does not lead it.
        $this->ads = $this->department('QA Ads', [[$this->busy, false], [$this->outsider, true]]);
    }

    private function department(string $name, array $members): TeamList
    {
        $space = TeamSpace::create(['name' => $name, 'created_by_id' => $this->admin->id]);
        $space->members()->sync(collect($members)->mapWithKeys(fn (array $row): array => [$row[0]->id => ['is_lead' => $row[1]]])->all());

        return $space->lists()->create(['name' => "{$name} list", 'created_by_id' => $this->admin->id]);
    }

    private function task(TeamList $list, string $title, array $on, array $extra = []): TeamTask
    {
        $task = TeamTask::create(['team_list_id' => $list->id, 'title' => $title, 'created_by_id' => $this->admin->id, 'status' => 'todo', 'priority' => 'normal', 'estimate_hours' => 4, ...$extra]);
        $task->assignees()->sync(array_map(fn (User $p): int => $p->id, $on));

        return $task;
    }

    private function shift(User $actor, User $from, User $to, array $tasks)
    {
        return $this->actingAs($actor)->postJson('/api/team/shift', ['from_user_id' => $from->id, 'to_user_id' => $to->id, 'task_ids' => array_map(fn (TeamTask $t): int => $t->id, $tasks)]);
    }

    public function test_a_lead_moves_tasks_in_their_department_and_others_are_skipped_with_a_reason(): void
    {
        $page = $this->task($this->web, 'Fix the footer', [$this->busy]);
        $pair = $this->task($this->web, 'Pair work', [$this->busy, $this->lead]);
        $campaign = $this->task($this->ads, 'Campaign', [$this->busy]);
        $done = $this->task($this->web, 'Finished', [$this->busy], ['status' => 'done']);

        $response = $this->shift($this->lead, $this->busy, $this->calm, [$page, $pair, $campaign, $done])->assertOk();
        $response->assertJsonCount(2, 'moved')->assertJsonPath('hours', 8);
        $this->assertEqualsCanonicalizing(['You do not lead this department.', 'This task is closed or archived.'], array_column($response->json('skipped'), 'reason'));

        $this->assertSame([$this->calm->id], $page->fresh()->assignees->pluck('id')->all());
        // Whoever else was on the task stays on it.
        $this->assertEqualsCanonicalizing([$this->lead->id, $this->calm->id], $pair->fresh()->assignees->pluck('id')->all());
        $this->assertSame([$this->busy->id], $campaign->fresh()->assignees->pluck('id')->all());
    }

    public function test_the_admin_can_shift_anywhere_but_only_to_someone_in_the_department(): void
    {
        $campaign = $this->task($this->ads, 'Campaign', [$this->busy]);
        $other = $this->task($this->ads, 'Ad copy', [$this->busy]);

        $this->shift($this->admin, $this->busy, $this->calm, [$campaign])->assertOk()
            ->assertJsonCount(0, 'moved')->assertJsonPath('skipped.0.reason', 'Calm Cat is not in QA Ads.');
        $this->shift($this->admin, $this->busy, $this->outsider, [$other])->assertOk()->assertJsonCount(1, 'moved');
        $this->assertSame([$this->outsider->id], $other->fresh()->assignees->pluck('id')->all());
    }

    public function test_the_workload_says_where_each_person_is_and_where_their_work_is(): void
    {
        $this->task($this->ads, 'Campaign', [$this->busy]);
        $load = collect($this->actingAs($this->admin)->getJson('/api/team/dashboard')->assertOk()->json('workload'))->keyBy('user.id');

        $this->assertEqualsCanonicalizing([$this->web->team_space_id, $this->ads->team_space_id], $load[$this->busy->id]['departments']);
        $this->assertSame([$this->web->team_space_id], $load[$this->calm->id]['departments']);
        $this->assertSame([$this->ads->team_space_id], $load[$this->busy->id]['work_in']);
        $this->assertSame([], $load[$this->calm->id]['work_in']);
    }

    public function test_an_administrator_in_a_department_is_not_counted_as_workload(): void
    {
        $this->ads->space->members()->attach($this->admin->id, ['is_lead' => false]);
        $dashboard = $this->actingAs($this->admin)->getJson('/api/team/dashboard')->assertOk();

        $people = array_column(array_column($dashboard->json('workload'), 'user'), 'id');
        $this->assertContains($this->busy->id, $people);
        $this->assertNotContains($this->admin->id, $people);
        // The owner's hours are not team capacity.
        $this->assertEquals(array_sum(array_column($dashboard->json('workload'), 'capacity_hours')), $dashboard->json('summary.capacity_hours'));
    }

    public function test_an_administrator_is_shown_as_the_owner_and_not_as_staff(): void
    {
        $this->ads->space->members()->attach($this->admin->id, ['is_lead' => false]);

        $roster = collect($this->actingAs($this->admin)->getJson("/api/team/spaces/{$this->ads->team_space_id}/people")->assertOk()->json('people'))->keyBy('id');
        $this->assertSame('admin', $roster[$this->admin->id]['role']);
        $this->assertArrayNotHasKey('load', $roster[$this->admin->id]);
        $this->assertArrayHasKey('load', $roster[$this->busy->id]);

        $found = $this->actingAs($this->admin)->getJson('/api/team/search?q='.urlencode($this->admin->email))->assertOk()->json('people');
        $this->assertSame([], $found);
    }

    public function test_a_plain_member_cannot_shift_work(): void
    {
        $page = $this->task($this->web, 'Fix the footer', [$this->busy]);
        $this->shift($this->calm, $this->busy, $this->calm, [$page])->assertForbidden();
        $this->assertSame([$this->busy->id], $page->fresh()->assignees->pluck('id')->all());
        $this->shift($this->lead, $this->busy, $this->busy, [$page])->assertUnprocessable();
    }
}
