<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Tasks page: tasks of every department the person can open, with the counts of each tab. */
class TeamAllTasksTest extends TestCase
{
    use RefreshDatabase;

    private function department(string $name, User $creator, array $members): TeamList
    {
        $space = TeamSpace::create(['name' => $name, 'created_by_id' => $creator->id]);
        $space->members()->sync(collect($members)->mapWithKeys(fn (array $row): array => [$row[0]->id => ['is_lead' => $row[1]]])->all());

        return $space->lists()->create(['name' => "{$name} list", 'created_by_id' => $creator->id]);
    }

    private function task(TeamList $list, User $creator, string $title, array $extra = [], array $on = []): TeamTask
    {
        $task = TeamTask::create(['team_list_id' => $list->id, 'title' => $title, 'created_by_id' => $creator->id, 'status' => 'todo', 'priority' => 'normal', ...$extra]);
        $task->assignees()->sync(array_map(fn (User $p): int => $p->id, $on));

        return $task;
    }

    public function test_each_person_sees_their_departments_with_counts_and_filters(): void
    {
        $this->travelTo('2027-02-10 09:00:00');
        $admin = User::factory()->create(['role' => Role::Admin]);
        $lead = User::factory()->create(['role' => Role::Employee]);
        $member = User::factory()->create(['role' => Role::Employee]);
        $web = $this->department('QA Web', $admin, [[$lead, true], [$member, false]]);
        $ads = $this->department('QA Ads', $admin, [[$lead, false]]);
        $this->task($web, $admin, 'Late page', ['due_date' => '2027-02-01'], [$member]);
        $this->task($web, $admin, 'Nobody has this', ['due_date' => '2027-02-10']);
        $this->task($web, $admin, 'Finished', ['status' => 'done'], [$member]);
        $this->task($ads, $admin, 'Campaign', ['status' => 'blocked'], [$lead]);

        $all = $this->actingAs($admin)->getJson('/api/team/tasks')->assertOk();
        $all->assertJsonPath('counts.open', 3)->assertJsonPath('counts.overdue', 1)->assertJsonPath('counts.due_today', 1)
            ->assertJsonPath('counts.unassigned', 1)->assertJsonPath('counts.blocked', 1)->assertJsonPath('counts.done', 1)->assertJsonPath('counts.all', 4);
        // The task added last is first; by due date on request.
        $this->assertSame(['Campaign', 'Nobody has this', 'Late page'], array_column($all->json('tasks'), 'title'));
        $this->assertSame(['Late page', 'Nobody has this', 'Campaign'], array_column($this->getJson('/api/team/tasks?sort=due')->json('tasks'), 'title'));

        $this->getJson('/api/team/tasks?view=unassigned')->assertJsonPath('tasks.0.title', 'Nobody has this')->assertJsonCount(1, 'tasks');
        $this->getJson("/api/team/tasks?assignee={$member->id}&view=all")->assertJsonCount(2, 'tasks');
        $this->getJson('/api/team/tasks?q=camp')->assertJsonCount(1, 'tasks');

        // A lead's cards count only what they lead; the page without that shows every department they are in.
        $this->actingAs($lead)->getJson('/api/team/tasks?led=1')->assertJsonPath('counts.open', 2)->assertJsonCount(1, 'departments');
        $this->getJson('/api/team/tasks')->assertJsonPath('counts.open', 3);
        $this->actingAs($member)->getJson('/api/team/tasks')->assertJsonPath('counts.open', 2)->assertJsonCount(1, 'departments');
        $this->getJson('/api/team/tasks?space='.$ads->team_space_id)->assertJsonCount(0, 'tasks');
    }

    public function test_someone_outside_the_team_gets_not_found(): void
    {
        $owner = User::factory()->create(['role' => Role::AgencyOwner]);
        $this->actingAs($owner)->getJson('/api/team/tasks')->assertNotFound();
    }
}
