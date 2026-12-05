<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\TeamKind;
use App\Models\TeamList;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\User;
use App\Notifications\TeamTaskNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks, Stage A: the access table of docs/team-tasks-plan.md (section 4), tasks, history and notifications. */
class TeamTasksTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $member;

    private User $mate;

    private User $outsider;

    private TeamSpace $space;

    private TeamList $list;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->create(['name' => 'Admin', 'role' => Role::Admin]);
        $this->lead = $this->makeEmployee('Lena Lead');
        $this->member = $this->makeEmployee('Mo Member');
        $this->mate = $this->makeEmployee('Mia Mate');
        $this->outsider = $this->makeEmployee('Otto Outsider');

        $id = $this->actingAs($this->admin)->postJson('/api/team/spaces', [
            'name' => 'QA space',
            'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->member->id], ['user_id' => $this->mate->id]],
        ])->assertCreated()->json('space.id');
        $this->space = TeamSpace::findOrFail($id);
        $listId = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$id}/lists", ['name' => 'Company website'])->assertCreated()->json('list.id');
        $this->list = TeamList::findOrFail($listId);
    }

    private function task(User $by, array $data = []): TeamTask
    {
        $id = $this->actingAs($by)->postJson("/api/team/lists/{$this->list->id}/tasks", ['title' => 'Fix the checkout page', ...$data])->assertCreated()->json('task.id');

        return TeamTask::findOrFail($id);
    }

    private function patchTask(User $by, TeamTask $task, array $data)
    {
        return $this->actingAs($by)->patchJson("/api/team/tasks/{$task->id}", $data);
    }

    public function test_the_starting_spaces_and_kinds_exist(): void
    {
        $this->assertSame(['Ads', 'Company', 'QA space', 'Web'], $this->actingAs($this->admin)->getJson('/api/team')->assertOk()->json('spaces.*.name'));
        $this->assertSame(['Web', 'Ads', 'Design', 'Content', 'Operations', 'Other'], TeamKind::orderBy('id')->pluck('name')->all());
    }

    public function test_agency_accounts_get_not_found_on_every_team_address(): void
    {
        $agency = $this->makeAgency('Acme');
        $task = $this->task($this->lead);
        $kind = TeamKind::first();
        $addresses = [
            ['getJson', '/api/team'], ['getJson', '/api/team/people'], ['postJson', '/api/team/spaces'],
            ['getJson', "/api/team/spaces/{$this->space->id}"], ['patchJson', "/api/team/spaces/{$this->space->id}"],
            ['postJson', "/api/team/spaces/{$this->space->id}/lists"], ['patchJson', "/api/team/lists/{$this->list->id}"],
            ['postJson', "/api/team/lists/{$this->list->id}/tasks"], ['getJson', "/api/team/tasks/{$task->id}"],
            ['patchJson', "/api/team/tasks/{$task->id}"], ['deleteJson', "/api/team/tasks/{$task->id}"],
            ['postJson', '/api/team/kinds'], ['patchJson', "/api/team/kinds/{$kind->id}"], ['deleteJson', "/api/team/kinds/{$kind->id}"],
        ];

        foreach ([$this->makeOwner($agency), $this->makeClient($agency), User::factory()->create(['role' => Role::AgencyMember, 'agency_id' => $agency->id])] as $person) {
            foreach ($addresses as [$method, $url]) {
                $this->actingAs($person)->{$method}($url)->assertNotFound();
            }
        }
        $this->assertDatabaseHas('team_tasks', ['id' => $task->id]);
    }

    public function test_an_employee_outside_the_space_sees_none_of_it(): void
    {
        $task = $this->task($this->lead);
        $this->assertSame([], $this->actingAs($this->outsider)->getJson('/api/team')->assertOk()->json('spaces'));
        $this->actingAs($this->outsider)->getJson("/api/team/spaces/{$this->space->id}")->assertNotFound();
        $this->actingAs($this->outsider)->postJson("/api/team/spaces/{$this->space->id}/lists", ['name' => 'X'])->assertNotFound();
        $this->actingAs($this->outsider)->postJson("/api/team/lists/{$this->list->id}/tasks", ['title' => 'X'])->assertNotFound();
        $this->actingAs($this->outsider)->getJson("/api/team/tasks/{$task->id}")->assertNotFound();
        $this->patchTask($this->outsider, $task, ['status' => 'done'])->assertNotFound();
        $this->actingAs($this->outsider)->deleteJson("/api/team/tasks/{$task->id}")->assertNotFound();
    }

    public function test_only_the_admin_creates_spaces_and_chooses_members_and_leads(): void
    {
        foreach ([$this->lead, $this->member] as $person) {
            $this->actingAs($person)->postJson('/api/team/spaces', ['name' => 'Mine'])->assertForbidden();
            $this->actingAs($person)->patchJson("/api/team/spaces/{$this->space->id}", ['members' => []])->assertForbidden();
            $this->actingAs($person)->getJson('/api/team/people')->assertForbidden();
            $this->actingAs($person)->postJson('/api/team/kinds', ['name' => 'Video'])->assertForbidden();
        }

        $owner = $this->makeOwner($this->makeAgency('Acme'));
        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->space->id}", ['members' => [['user_id' => $owner->id]]])->assertUnprocessable();
        $this->assertNotContains($owner->id, $this->actingAs($this->admin)->getJson('/api/team/people')->assertOk()->json('people.*.id'));
        $this->actingAs($this->admin)->postJson('/api/team/kinds', ['name' => 'Video'])->assertCreated();
    }

    public function test_each_standing_sees_the_space_with_its_own_permissions(): void
    {
        foreach ([[$this->admin, 'admin', true, true], [$this->lead, 'lead', true, false], [$this->member, 'member', false, false]] as [$person, $standing, $lists, $manage]) {
            $space = $this->actingAs($person)->getJson("/api/team/spaces/{$this->space->id}")->assertOk()->json('space');
            $this->assertSame($standing, $space['standing']);
            $this->assertSame($lists, $space['permissions']['create_list']);
            $this->assertSame($lists, $space['permissions']['assign_others']);
            $this->assertSame($manage, $space['permissions']['manage']);
        }
        $this->actingAs($this->member)->postJson("/api/team/spaces/{$this->space->id}/lists", ['name' => 'Mine'])->assertForbidden();
        $this->actingAs($this->member)->patchJson("/api/team/lists/{$this->list->id}", ['name' => 'Mine'])->assertForbidden();
        $this->actingAs($this->lead)->patchJson("/api/team/lists/{$this->list->id}", ['name' => 'Website'])->assertOk();
        $this->actingAs($this->lead)->patchJson("/api/team/lists/{$this->list->id}", ['archived' => true])->assertForbidden();
    }

    public function test_a_lead_assigns_anyone_in_the_space_and_a_member_only_themselves(): void
    {
        $task = $this->task($this->lead, ['assignee_ids' => [$this->member->id, $this->mate->id]]);
        $this->assertCount(2, $task->assignees);
        $this->patchTask($this->lead, $task, ['assignee_ids' => [$this->outsider->id]])->assertUnprocessable();

        $open = $this->task($this->member);
        $this->actingAs($this->member)->postJson("/api/team/lists/{$this->list->id}/tasks", ['title' => 'X', 'assignee_ids' => [$this->mate->id]])->assertForbidden();
        $this->patchTask($this->member, $open, ['assignee_ids' => [$this->mate->id]])->assertForbidden();
        $this->patchTask($this->member, $open, ['assignee_ids' => [$this->member->id]])->assertOk();
        $this->patchTask($this->member, $task, ['assignee_ids' => [$this->mate->id]])->assertOk();
        $this->patchTask($this->member, $task, ['assignee_ids' => []])->assertForbidden();
    }

    public function test_a_member_edits_any_task_but_changes_status_only_on_their_own(): void
    {
        $task = $this->task($this->lead, ['assignee_ids' => [$this->mate->id]]);
        $this->patchTask($this->member, $task, ['title' => 'Fix checkout', 'priority' => 'high'])->assertOk();
        $this->patchTask($this->member, $task, ['status' => 'done'])->assertForbidden();
        $this->patchTask($this->mate, $task, ['status' => 'in_progress'])->assertOk();
        $this->patchTask($this->lead, $task, ['status' => 'done'])->assertOk();
        $this->patchTask($this->admin, $task, ['status' => 'todo'])->assertOk();
        $this->patchTask($this->member, $this->task($this->member), ['status' => 'done'])->assertOk();
    }

    public function test_a_member_deletes_only_what_they_created(): void
    {
        $theirs = $this->task($this->lead, ['assignee_ids' => [$this->member->id]]);
        $this->actingAs($this->member)->deleteJson("/api/team/tasks/{$theirs->id}")->assertForbidden();

        $mine = $this->task($this->member);
        $this->task($this->mate, ['title' => 'Step', 'parent_id' => $mine->id]);
        $this->actingAs($this->member)->deleteJson("/api/team/tasks/{$mine->id}")->assertForbidden();
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$mine->id}")->assertOk();
        $this->assertSoftDeleted('team_tasks', ['title' => 'Step']);

        $alone = $this->task($this->member);
        $this->actingAs($this->member)->deleteJson("/api/team/tasks/{$alone->id}")->assertOk();
    }

    public function test_a_deleted_task_waits_in_a_trash_where_a_lead_can_bring_it_back(): void
    {
        $task = $this->task($this->lead, ['assignee_ids' => [$this->mate->id]]);
        $step = $this->task($this->mate, ['title' => 'Step', 'parent_id' => $task->id]);
        $single = $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->list->id}/tasks", ['title' => 'Own step', 'parent_id' => $task->id])->assertCreated()->json('task.id');
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$single}")->assertOk();
        $this->travel(5)->minutes();
        $this->actingAs($this->member)->deleteJson("/api/team/tasks/{$task->id}")->assertForbidden();
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$task->id}")->assertOk();
        $trash = "/api/team/spaces/{$this->space->id}/trash";

        // Gone from every view, and from the counts.
        $this->actingAs($this->lead)->getJson("/api/team/tasks/{$task->id}")->assertNotFound();
        $this->assertSame([], $this->actingAs($this->lead)->getJson("/api/team/spaces/{$this->space->id}")->json('tasks'));
        $this->assertSame(0, $this->actingAs($this->admin)->getJson('/api/team')->json('spaces.2.open_tasks'));

        // Only a lead or the admin sees and uses the trash; a stranger finds nothing.
        $this->actingAs($this->member)->getJson($trash)->assertForbidden();
        $this->actingAs($this->member)->postJson("/api/team/trash/{$task->id}/restore")->assertForbidden();
        $this->actingAs($this->outsider)->getJson($trash)->assertNotFound();
        $titles = $this->actingAs($this->lead)->getJson($trash)->assertOk()->assertJsonPath('keep_days', 30)->json('tasks.*.title');
        $this->assertSame(['Fix the checkout page'], $titles, 'a subtask that went with its task comes back with it, not on its own');

        // A subtask cannot come back before its task.
        $this->actingAs($this->lead)->postJson("/api/team/trash/{$single}/restore")->assertUnprocessable();
        $this->actingAs($this->lead)->postJson("/api/team/trash/{$task->id}/restore")->assertOk()->assertJsonPath('task.title', 'Fix the checkout page');

        $this->assertNull($task->fresh()->deleted_at);
        $this->assertNull($step->fresh()->deleted_at, 'the subtask that was deleted with it');
        $this->assertSoftDeleted('team_tasks', ['id' => $single]);
        $this->assertSame('restored', $task->events()->first()->action);
        $this->actingAs($this->lead)->postJson("/api/team/trash/{$single}/restore")->assertOk();
        $this->assertNull(TeamTask::findOrFail($single)->deleted_at);
        $this->actingAs($this->lead)->postJson("/api/team/trash/{$task->id}/restore")->assertNotFound();
    }

    public function test_the_trash_is_emptied_after_thirty_days_and_not_before(): void
    {
        $old = $this->task($this->lead, ['title' => 'Old']);
        $recent = $this->task($this->lead, ['title' => 'Recent']);
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$old->id}")->assertOk();
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$recent->id}")->assertOk();
        TeamTask::onlyTrashed()->whereKey($old->id)->update(['deleted_at' => now()->subDays(31)]);

        $this->artisan('team:purge-trash --dry-run')->expectsOutput('Would remove: 1');
        $this->artisan('team:purge-trash')->expectsOutput('Removed: 1');

        $this->assertDatabaseMissing('team_tasks', ['id' => $old->id]);
        $this->assertSoftDeleted('team_tasks', ['id' => $recent->id]);
    }

    public function test_the_task_rules(): void
    {
        $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->list->id}/tasks", [])->assertUnprocessable();
        $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->list->id}/tasks", ['title' => str_repeat('a', 161)])->assertUnprocessable();

        $task = $this->task($this->lead);
        $this->assertSame('todo', $task->status);
        $this->assertSame('normal', $task->priority);

        $this->patchTask($this->lead, $task, ['start_date' => '2027-03-10', 'due_date' => '2027-03-09'])->assertUnprocessable();
        $this->patchTask($this->lead, $task, ['start_date' => '2027-03-10'])->assertOk();
        $this->patchTask($this->lead, $task, ['due_date' => '2027-03-01'])->assertUnprocessable();

        $this->patchTask($this->lead, $task, ['status' => 'blocked'])->assertUnprocessable();
        $this->patchTask($this->lead, $task, ['status' => 'blocked', 'blocked_reason' => 'Waiting for the logo'])->assertOk();
        $this->patchTask($this->lead, $task, ['status' => 'in_progress'])->assertOk()->assertJsonPath('task.blocked_reason', null);

        $this->assertNotNull($this->task($this->lead, ['status' => 'done'])->completed_at);
        $this->patchTask($this->lead, $task, ['status' => 'done'])->assertOk();
        $this->assertNotNull($task->refresh()->completed_at);
        $this->patchTask($this->lead, $task, ['status' => 'todo'])->assertOk();
        $this->assertNull($task->refresh()->completed_at);
    }

    public function test_subtasks_are_one_level_and_drive_the_progress(): void
    {
        $task = $this->task($this->lead);
        $first = $this->task($this->lead, ['title' => 'On a phone', 'parent_id' => $task->id]);
        $this->task($this->lead, ['title' => 'On a laptop', 'parent_id' => $task->id]);
        $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->list->id}/tasks", ['title' => 'Deeper', 'parent_id' => $first->id])->assertUnprocessable();

        $this->patchTask($this->lead, $first, ['status' => 'done'])->assertOk();
        $this->actingAs($this->lead)->getJson("/api/team/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('task.progress', 50)->assertJsonPath('task.subtasks_done', 1)->assertJsonPath('task.subtasks_total', 2);
        $this->patchTask($this->lead, $task, ['status' => 'done'])->assertOk()->assertJsonPath('task.progress', 100);
        $this->assertSame(['Fix the checkout page'], $this->actingAs($this->lead)->getJson("/api/team/spaces/{$this->space->id}")->json('tasks.*.title'));
    }

    public function test_history_says_who_changed_what(): void
    {
        $task = $this->task($this->lead);
        $history = $this->patchTask($this->lead, $task, ['status' => 'in_progress', 'assignee_ids' => [$this->member->id]])->assertOk()->json('task.history');

        $this->assertSame(['changed', 'created'], array_column($history, 'action'));
        $this->assertSame('Lena Lead', $history[0]['actor']);
        $this->assertContains(['field' => 'Status', 'from' => 'To do', 'to' => 'In progress'], $history[0]['changes']);
        $this->assertContains(['field' => 'Assignees', 'from' => null, 'to' => 'Mo Member'], $history[0]['changes']);
        // Saving the same values again adds nothing.
        $this->assertCount(2, $this->patchTask($this->lead, $task, ['status' => 'in_progress'])->json('task.history'));
    }

    public function test_the_right_people_are_told_and_never_the_one_acting(): void
    {
        $task = $this->task($this->lead, ['assignee_ids' => [$this->lead->id, $this->member->id]]);
        Notification::assertSentTo($this->member, TeamTaskNotice::class, fn ($n) => str_contains($n->payload['url_path'], "/team/spaces/{$this->space->id}?task={$task->id}"));
        Notification::assertNotSentTo([$this->lead, $this->mate], TeamTaskNotice::class);

        Notification::fake();
        $this->patchTask($this->member, $task, ['status' => 'blocked', 'blocked_reason' => 'Waiting for access'])->assertOk();
        Notification::assertSentTo($this->lead, TeamTaskNotice::class, fn ($n) => str_contains($n->payload['body'], 'Waiting for access'));
        Notification::assertNotSentTo([$this->member, $this->mate, $this->admin], TeamTaskNotice::class);

        Notification::fake();
        $mine = $this->task($this->member);
        $this->patchTask($this->mate, $mine, ['assignee_ids' => [$this->mate->id]])->assertOk();
        $this->patchTask($this->mate, $mine, ['status' => 'blocked', 'blocked_reason' => 'No brief'])->assertOk();
        Notification::assertSentTo([$this->member, $this->lead], TeamTaskNotice::class);
        Notification::assertNotSentTo($this->mate, TeamTaskNotice::class);

        Notification::fake();
        $this->patchTask($this->mate, $mine, ['status' => 'in_review'])->assertOk();
        Notification::assertSentTo($this->lead, TeamTaskNotice::class);
        Notification::assertNotSentTo([$this->member, $this->mate], TeamTaskNotice::class);
    }

    public function test_leaving_a_space_closes_it_and_takes_the_person_off_its_tasks(): void
    {
        $task = $this->task($this->lead, ['assignee_ids' => [$this->member->id]]);
        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->space->id}", ['members' => [['user_id' => $this->lead->id, 'is_lead' => true]]])->assertOk();

        $this->assertSame(0, $task->assignees()->count());
        $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->space->id}")->assertNotFound();
        $this->actingAs($this->member)->getJson("/api/team/tasks/{$task->id}")->assertNotFound();
    }

    public function test_open_tasks_of_someone_who_leaves_can_be_handed_to_a_person_who_stays(): void
    {
        $open = $this->task($this->lead, ['assignee_ids' => [$this->member->id]]);
        $finished = $this->task($this->lead, ['title' => 'Old one', 'assignee_ids' => [$this->member->id]]);
        $this->patchTask($this->lead, $finished, ['status' => 'done'])->assertOk();
        $stay = [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->mate->id]];
        $url = "/api/team/spaces/{$this->space->id}";

        // Only a person who stays, and who is active, can receive the work.
        $this->actingAs($this->admin)->patchJson($url, ['members' => $stay, 'hand_over_to' => $this->member->id])->assertUnprocessable()->assertJsonValidationErrors('hand_over_to');
        $this->actingAs($this->admin)->patchJson($url, ['members' => $stay, 'hand_over_to' => $this->outsider->id])->assertUnprocessable();
        $this->assertSame([$this->member->id], $open->assignees()->pluck('users.id')->all());

        Notification::fake();
        $this->actingAs($this->admin)->patchJson($url, ['members' => $stay, 'hand_over_to' => $this->mate->id])->assertOk();

        $this->assertSame([$this->mate->id], $open->assignees()->pluck('users.id')->all());
        $this->assertSame([], $finished->assignees()->pluck('users.id')->all(), 'a finished task is not handed on');
        $this->assertSame('Mia Mate', $open->events()->latest('id')->first()->changes[0]['to']);
        Notification::assertSentTo($this->mate, TeamTaskNotice::class);
    }

    public function test_the_admin_sees_an_employees_team_spaces_next_to_their_agency_work(): void
    {
        $this->task($this->lead, ['assignee_ids' => [$this->member->id]]);
        $done = $this->task($this->lead, ['title' => 'Old one', 'assignee_ids' => [$this->member->id]]);
        $this->patchTask($this->lead, $done, ['status' => 'done'])->assertOk();

        $work = $this->actingAs($this->admin)->getJson("/api/admin/employees/{$this->member->id}")->assertOk()->json('employee.work');
        $this->assertSame([['id' => $this->space->id, 'name' => 'QA space', 'archived' => false, 'is_lead' => false, 'open_tasks' => 1]], $work['team_spaces']);
        $this->assertSame([], $work['assignments']);
        $this->assertNull($work['tied_agency']);

        $lead = $this->actingAs($this->admin)->getJson("/api/admin/employees/{$this->lead->id}")->json('employee.work.team_spaces.0');
        $this->assertTrue($lead['is_lead']);
        $this->assertSame(0, $lead['open_tasks']);
    }

    public function test_deactivating_someone_frees_their_open_team_tasks_and_tells_the_lead(): void
    {
        $open = $this->task($this->lead, ['assignee_ids' => [$this->member->id, $this->mate->id]]);
        $finished = $this->task($this->lead, ['title' => 'Old one', 'assignee_ids' => [$this->member->id]]);
        $this->patchTask($this->lead, $finished, ['status' => 'done'])->assertOk();
        Notification::fake();

        $this->actingAs($this->admin)->patchJson("/api/admin/users/{$this->member->id}", ['is_active' => false])->assertOk();

        $this->assertSame([$this->mate->id], $open->assignees()->pluck('users.id')->all(), 'the others on the task stay');
        $this->assertSame([$this->member->id], $finished->assignees()->pluck('users.id')->all(), 'a finished task keeps its people');
        $this->assertSame('Mia Mate', $open->events()->latest('id')->first()->changes[0]['to']);
        $this->assertTrue($this->space->members()->whereKey($this->member->id)->exists(), 'still a member, so the record of who was there stays');
        Notification::assertSentTo($this->lead, TeamTaskNotice::class);
        Notification::assertNotSentTo($this->admin, TeamTaskNotice::class);
    }

    public function test_a_task_moves_to_another_space_only_by_someone_who_leads_both(): void
    {
        $other = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Other space', 'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->mate->id]]])->assertCreated()->json('space.id');
        $otherList = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$other}/lists", ['name' => 'Moved here'])->assertCreated()->json('list.id');
        $ledByMate = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Not ours', 'members' => [['user_id' => $this->lead->id], ['user_id' => $this->mate->id, 'is_lead' => true]]])->assertCreated()->json('space.id');
        $notOurs = $this->actingAs($this->mate)->postJson("/api/team/spaces/{$ledByMate}/lists", ['name' => 'Their list'])->assertCreated()->json('list.id');
        $hidden = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Hidden', 'members' => [['user_id' => $this->mate->id, 'is_lead' => true]]])->assertCreated()->json('space.id');
        $hiddenList = $this->actingAs($this->mate)->postJson("/api/team/spaces/{$hidden}/lists", ['name' => 'Secret'])->assertCreated()->json('list.id');

        $task = $this->task($this->lead, ['assignee_ids' => [$this->member->id, $this->mate->id], 'tags' => ['urgent']]);
        $sub = $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->list->id}/tasks", ['title' => 'Part one', 'parent_id' => $task->id])->assertCreated()->json('task.id');
        $move = fn (User $by, int $list) => $this->actingAs($by)->postJson("/api/team/tasks/{$task->id}/move", ['team_list_id' => $list]);

        $move($this->member, $otherList)->assertForbidden();
        $move($this->lead, $notOurs)->assertForbidden();
        $move($this->lead, $hiddenList)->assertNotFound();
        $move($this->lead, $this->list->id)->assertUnprocessable();
        $this->assertSame($this->list->id, $task->fresh()->team_list_id);

        Notification::fake();
        $move($this->lead, $otherList)->assertOk()->assertJsonPath('task.list.id', $otherList);

        $this->assertSame($otherList, $task->fresh()->team_list_id);
        $this->assertSame($otherList, TeamTask::findOrFail($sub)->team_list_id, 'subtasks go along');
        $this->assertSame([$this->mate->id], $task->assignees()->pluck('users.id')->all(), 'someone who is not in the new space comes off');
        $this->assertSame(['urgent'], $task->tags()->pluck('name')->all());
        $this->assertSame($other, $task->tags()->first()->team_space_id);
        $this->assertSame(0, \App\Models\TeamTag::where('team_space_id', $this->space->id)->count(), 'the old space keeps no unused tag');
        $this->assertSame(['Department', 'Assignees'], array_column($task->events()->first()->changes, 'field'));
        Notification::assertSentTo($this->mate, TeamTaskNotice::class);
        $this->actingAs($this->member)->getJson("/api/team/tasks/{$task->id}")->assertNotFound();
    }

    public function test_archiving_hides_without_erasing(): void
    {
        $task = $this->task($this->lead);
        $this->actingAs($this->admin)->patchJson("/api/team/lists/{$this->list->id}", ['archived' => true])->assertOk();
        $this->actingAs($this->lead)->getJson("/api/team/tasks/{$task->id}")->assertNotFound();
        $this->assertSame([], $this->actingAs($this->lead)->getJson("/api/team/spaces/{$this->space->id}")->json('tasks'));
        $this->patchTask($this->admin, $task, ['title' => 'X'])->assertUnprocessable();
        $this->actingAs($this->admin)->patchJson("/api/team/lists/{$this->list->id}", ['archived' => false])->assertOk();

        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->space->id}", ['archived' => true])->assertOk();
        $this->actingAs($this->lead)->getJson("/api/team/spaces/{$this->space->id}")->assertNotFound();
        $this->actingAs($this->admin)->getJson("/api/team/spaces/{$this->space->id}")->assertOk()->assertJsonPath('space.archived', true);
        $this->assertDatabaseHas('team_tasks', ['id' => $task->id]);
    }

    public function test_the_notification_setting_exists_only_for_the_team(): void
    {
        $owner = $this->makeOwner($this->makeAgency('Acme'));
        $this->assertContains('team_task', $this->actingAs($this->member)->getJson('/api/notifications/preferences')->assertOk()->json('preferences.*.type'));
        $this->assertNotContains('team_task', $this->actingAs($owner)->getJson('/api/notifications/preferences')->assertOk()->json('preferences.*.type'));
    }
}
