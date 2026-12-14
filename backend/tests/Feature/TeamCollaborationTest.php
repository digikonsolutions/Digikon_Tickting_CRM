<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Attachment;
use App\Models\TeamTag;
use App\Models\TeamTask;
use App\Models\User;
use App\Notifications\TeamTaskNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks, Stage D: tags, checklists, comments with mentions, and files. */
class TeamCollaborationTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $member;

    private User $mate;

    private int $spaceId;

    private int $listId;

    private TeamTask $task;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        config(['attachments.disk' => 'local']);
        $this->admin = User::factory()->create(['name' => 'Ada Admin', 'role' => Role::Admin]);
        $this->lead = $this->makeEmployee('Lena Lead');
        $this->member = $this->makeEmployee('Mo');
        $this->mate = $this->makeEmployee('Mo Khan');
        $this->spaceId = $this->actingAs($this->admin)->postJson('/api/team/spaces', [
            'name' => 'QA space',
            'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->member->id], ['user_id' => $this->mate->id]],
        ])->json('space.id');
        $this->listId = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Website'])->json('list.id');
        $this->task = $this->task();
    }

    private function task(array $data = []): TeamTask
    {
        $id = $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Fix checkout', ...$data])->assertCreated()->json('task.id');

        return TeamTask::findOrFail($id);
    }

    public function test_a_lead_plans_sprints_and_goals_and_finishing_a_sprint_moves_what_is_left(): void
    {
        $sprint = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/sprints", ['name' => 'Sprint 1', 'goal' => 'Ship the form', 'start_date' => '2026-12-01', 'end_date' => '2026-12-14'])->assertCreated()->json('sprint');
        $next = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/sprints", ['name' => 'Sprint 2', 'start_date' => '2026-12-15', 'end_date' => '2026-12-28'])->assertCreated()->json('sprint');
        $goal = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/goals", ['title' => 'Launch the site', 'owner_id' => $this->member->id])->assertCreated()->json('goal');

        $done = $this->task(['title' => 'Done one']);
        $left = $this->task(['title' => 'Left over']);
        foreach ([$done, $left] as $task) {
            $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$task->id}/planning", ['sprint_id' => $sprint['id'], 'goal_id' => $goal['id']])->assertOk();
        }
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$done->id}", ['status' => 'done'])->assertOk();

        $this->actingAs($this->lead)->postJson("/api/team/sprints/{$sprint['id']}/start")->assertOk();
        $this->actingAs($this->lead)->postJson("/api/team/sprints/{$next['id']}/start")->assertUnprocessable();
        $planning = $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}/planning")->assertOk()->json();
        $this->assertFalse($planning['can_plan']);
        $this->assertSame([1, 2], [$planning['goals'][0]['done'], $planning['goals'][0]['total']]);

        $this->actingAs($this->lead)->postJson("/api/team/sprints/{$sprint['id']}/complete", ['move_to' => $next['id']])->assertOk();
        $this->assertSame($next['id'], $left->fresh()->team_sprint_id);
        $this->assertSame($sprint['id'], $done->fresh()->team_sprint_id);
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$left->id}/planning", ['sprint_id' => $sprint['id']])->assertUnprocessable();
    }

    public function test_a_member_cannot_plan_sprints_or_goals(): void
    {
        $this->actingAs($this->member)->postJson("/api/team/spaces/{$this->spaceId}/sprints", ['name' => 'Mine', 'start_date' => '2026-12-01', 'end_date' => '2026-12-14'])->assertForbidden();
        $this->actingAs($this->member)->postJson("/api/team/spaces/{$this->spaceId}/goals", ['title' => 'Mine'])->assertForbidden();
        $this->actingAs($this->admin)->postJson("/api/team/spaces/{$this->spaceId}/goals", ['title' => 'Admin goal'])->assertCreated();
    }

    public function test_an_assignee_has_a_role_on_the_task_and_a_member_may_only_set_their_own(): void
    {
        $task = $this->task(['assignee_ids' => [$this->member->id, $this->mate->id], 'assignee_roles' => [$this->member->id => 'Frontend developer']]);
        $roles = fn () => collect($this->actingAs($this->lead)->getJson("/api/team/tasks/{$task->id}")->json('task.assignees'))->pluck('role', 'id')->all();
        $this->assertSame('Frontend developer', $roles()[$this->member->id]);
        $this->assertNull($roles()[$this->mate->id]);

        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$task->id}", ['assignee_roles' => [$this->member->id => 'QA tester', $this->mate->id => 'Designer']])->assertOk();
        $this->assertSame(['QA tester', 'Designer'], [$roles()[$this->member->id], $roles()[$this->mate->id]]);

        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$task->id}", ['assignee_roles' => [$this->mate->id => 'Boss']])->assertForbidden();
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$task->id}", ['assignee_roles' => [$this->member->id => '']])->assertOk();
        $this->assertNull($roles()[$this->member->id]);
    }

    public function test_a_list_carries_its_purpose_owner_colour_and_target_date(): void
    {
        $outsider = $this->makeEmployee('Olga Outside');
        $details = ['name' => 'Meta Ads – Spring Sale', 'description' => 'Prospecting and retargeting.', 'color' => '#2b6cb0', 'owner_id' => $this->member->id, 'due_date' => '2027-03-01'];

        $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", [...$details, 'owner_id' => $outsider->id])->assertUnprocessable()->assertJsonValidationErrors('owner_id');
        $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", [...$details, 'color' => 'blue'])->assertUnprocessable()->assertJsonValidationErrors('color');

        $id = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", $details)->assertCreated()
            ->assertJsonPath('list.owner_id', $this->member->id)->assertJsonPath('list.due_date', '2027-03-01')->json('list.id');

        $this->actingAs($this->lead)->patchJson("/api/team/lists/{$id}", ['description' => null, 'owner_id' => null])->assertOk()
            ->assertJsonPath('list.description', null)->assertJsonPath('list.owner_id', null)->assertJsonPath('list.color', '#2b6cb0');
        $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}")->assertOk()->assertJsonFragment(['name' => 'Meta Ads – Spring Sale', 'color' => '#2b6cb0']);
    }

    public function test_the_sidebar_can_list_a_departments_lists_with_open_counts(): void
    {
        $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}/lists")->assertOk()
            ->assertJsonPath('lists.0.name', 'Website')->assertJsonPath('lists.0.open_tasks', 1);
        $this->actingAs($this->makeEmployee('Stranger'))->getJson("/api/team/spaces/{$this->spaceId}/lists")->assertNotFound();
    }

    public function test_the_org_chart_shows_each_visible_department_with_its_lead_first(): void
    {
        $other = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Elsewhere', 'members' => [['user_id' => $this->mate->id, 'is_lead' => true]]])->json('space.id');

        $this->actingAs($this->member)->getJson('/api/team/org')->assertOk()
            ->assertJsonCount(1, 'departments')->assertJsonPath('departments.0.name', 'QA space')
            ->assertJsonPath('departments.0.people.0.name', 'Lena Lead')->assertJsonPath('departments.0.people.0.is_lead', true)
            ->assertJsonFragment(['name' => 'Ada Admin']);
        $this->actingAs($this->admin)->getJson('/api/team/org')->assertOk()->assertJsonFragment(['id' => $other, 'name' => 'Elsewhere']);
    }

    public function test_a_department_summary_counts_the_week_and_the_work_without_loading_tasks(): void
    {
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$this->task->id}", ['priority' => 'urgent', 'assignee_ids' => [$this->member->id]])->assertOk();

        $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}/summary")->assertOk()
            ->assertJsonPath('week.created', 1)->assertJsonPath('total', 1)->assertJsonPath('priorities.0.count', 1)
            ->assertJsonPath('statuses.0.count', 1)->assertJsonPath('load.0.name', 'Mo')->assertJsonPath('activity.0.task', 'Fix checkout');
        $this->actingAs($this->makeEmployee('Stranger'))->getJson("/api/team/spaces/{$this->spaceId}/summary")->assertNotFound();
        // The administrator owns the account: every department opens for them, and they can shape lists and tasks in it.
        $this->actingAs($this->admin)->getJson("/api/team/spaces/{$this->spaceId}/summary")->assertOk();
        $adminList = $this->actingAs($this->admin)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Owner list', 'owner_id' => $this->member->id])->assertCreated()->json('list.id');
        $this->actingAs($this->admin)->postJson("/api/team/lists/{$adminList}/tasks", ['title' => 'Owner task'])->assertCreated();
        $this->actingAs($this->admin)->patchJson("/api/team/lists/{$adminList}", ['archived' => true])->assertOk();
        $this->actingAs($this->admin)->getJson('/api/team/analytics')->assertOk()->assertJsonFragment(['name' => 'QA space', 'open' => 1]);
    }

    public function test_the_team_inbox_collects_mentions_and_assignments_for_the_person_only(): void
    {
        Notification::swap(new \Illuminate\Notifications\ChannelManager($this->app));
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$this->task->id}", ['assignee_ids' => [$this->member->id]])->assertOk();
        $this->say($this->lead, 'Please look @Mo')->assertCreated();

        $inbox = $this->actingAs($this->member)->getJson('/api/team/inbox')->assertOk();
        $kinds = collect($inbox->json('items'))->pluck('kind')->all();
        $this->assertContains('assigned', $kinds);
        $this->assertGreaterThanOrEqual(1, $inbox->json('unread'));
        $this->actingAs($this->member)->getJson('/api/team/inbox?filter=mentions')->assertOk()->assertJsonMissing(['kind' => 'assigned']);
        $this->actingAs($this->mate)->getJson('/api/team/inbox')->assertOk()->assertJsonCount(0, 'items');

        $this->actingAs($this->member)->postJson('/api/team/inbox/read-all')->assertOk()->assertJsonPath('unread', 0);
        $this->actingAs($this->member)->getJson('/api/team/sidebar')->assertJsonPath('inbox_unread', 0);
    }

    private function say(User $who, string $body)
    {
        return $this->actingAs($who)->postJson("/api/team/tasks/{$this->task->id}/comments", ['body' => $body]);
    }

    private function upload(User $who, ?UploadedFile $file = null)
    {
        $file ??= UploadedFile::fake()->createWithContent('notes.txt', 'plain notes');

        return $this->actingAs($who)->post("/api/team/tasks/{$this->task->id}/files", ['files' => [$file]], ['Accept' => 'application/json']);
    }

    public function test_tags_are_shared_in_a_space_and_go_when_unused(): void
    {
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$this->task->id}", ['tags' => ['Urgent fix', ' urgent  FIX ', 'Shop']])->assertOk()
            ->assertJsonPath('task.tags', ['Shop', 'Urgent fix'])->assertJsonPath('task.history.0.changes.0.field', 'Tags');
        $second = $this->task(['title' => 'Second', 'tags' => ['shop']]);
        $this->assertSame(2, TeamTag::count());
        $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}")->assertJsonPath('tags', ['Shop', 'Urgent fix']);
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$this->task->id}", ['tags' => []])->assertOk();
        $this->assertSame(['Shop'], TeamTag::pluck('name')->all());
        // A deleted task keeps its tag for a restore, but the space no longer offers it.
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$second->id}")->assertOk();
        $this->assertSame([], $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}")->json('tags'));
        $this->actingAs($this->lead)->postJson("/api/team/trash/{$second->id}/restore")->assertOk()->assertJsonPath('task.tags', ['Shop']);
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$this->task->id}", ['tags' => [str_repeat('a', 31)]])->assertUnprocessable();
    }

    public function test_the_sidebar_lists_only_departments_a_person_can_open(): void
    {
        $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Other space', 'members' => []])->assertCreated();
        $mine = $this->actingAs($this->member)->getJson('/api/team/sidebar')->assertOk()
            ->assertJsonPath('can_manage', false)->assertJsonPath('leads', false)->assertJsonCount(1, 'departments')
            ->assertJsonPath('departments.0.name', 'QA space')->assertJsonPath('departments.0.mine', true)->assertJsonPath('departments.0.members', 3);
        $this->assertArrayNotHasKey('people', $mine->json('departments.0'));
        $this->actingAs($this->lead)->getJson('/api/team/sidebar')->assertJsonPath('leads', true);
        // The administrator sees every department, including ones that were already there and the one just added.
        $names = array_column($this->actingAs($this->admin)->getJson('/api/team/sidebar')->assertJsonPath('can_manage', true)->json('departments'), 'name');
        $this->assertContains('Other space', $names);
        $this->assertContains('QA space', $names);
    }

    public function test_the_employee_directory_is_paged_searchable_and_limited_to_who_a_lead_looks_after(): void
    {
        $this->task(['title' => 'Mine', 'assignee_ids' => [$this->member->id]]);
        $stranger = $this->makeEmployee('Zed Stranger');

        $this->actingAs($this->member)->getJson('/api/team/employees')->assertForbidden();

        $asLead = $this->actingAs($this->lead)->getJson('/api/team/employees')->assertOk();
        $names = array_column($asLead->json('employees'), 'name');
        $this->assertContains('Mo', $names);
        $this->assertNotContains('Zed Stranger', $names);
        $this->assertSame('lead', collect($asLead->json('employees'))->firstWhere('name', 'Lena Lead')['role']);

        $all = $this->actingAs($this->admin)->getJson('/api/team/employees?per_page=2')->assertOk()->assertJsonCount(2, 'employees');
        $this->assertGreaterThanOrEqual(4, $all->json('meta.total'));
        $this->assertContains('Zed Stranger', array_column($this->actingAs($this->admin)->getJson('/api/team/employees?q=Stranger')->json('employees'), 'name'));
        $this->actingAs($this->admin)->getJson('/api/team/employees?role=lead')->assertJsonPath('employees.0.name', 'Lena Lead');
        $this->actingAs($this->admin)->getJson("/api/team/employees?department={$this->spaceId}")->assertJsonCount(3, 'employees');
        // Administrators manage the team; they are not in the list of employees.
        $this->assertNotContains($this->admin->id, array_column($this->actingAs($this->admin)->getJson('/api/team/employees?per_page=100')->json('employees'), 'id'));
        $this->actingAs($this->admin)->getJson('/api/team/employees?per_page=101')->assertUnprocessable();
        // Most open work first.
        $this->actingAs($this->admin)->getJson('/api/team/employees?sort=open')->assertOk()->assertJsonPath('employees.0.name', 'Mo')->assertJsonPath('employees.0.open_tasks', 1);
        $this->actingAs($this->admin)->getJson('/api/team/employees?sort=bogus')->assertUnprocessable();
        unset($stranger);
    }

    public function test_the_person_page_says_who_they_are_and_where_they_work(): void
    {
        $this->actingAs($this->lead)->getJson("/api/team/people/{$this->member->id}")->assertOk()
            ->assertJsonPath('profile.role', 'member')->assertJsonPath('profile.email', $this->member->email)
            ->assertJsonPath('profile.departments.0.name', 'QA space')->assertJsonPath('profile.departments.0.lead', false);
        $this->actingAs($this->admin)->getJson("/api/team/people/{$this->lead->id}")->assertJsonPath('profile.role', 'lead')->assertJsonPath('profile.departments.0.lead', true);
    }

    public function test_the_search_box_finds_only_what_the_person_can_open(): void
    {
        $this->task(['title' => 'Fix checkout bug']);
        $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Secret checkout space', 'members' => []])->assertCreated();

        $member = $this->actingAs($this->member)->getJson('/api/team/search?q=check')->assertOk();
        // Newest first; the set-up also made a task called "Fix checkout".
        $this->assertSame(['Fix checkout bug', 'Fix checkout'], array_column($member->json('tasks'), 'title'));
        $this->assertSame([], $member->json('departments'), 'a department the person is not in stays hidden');
        $this->assertSame([], $member->json('people'), 'a member does not search for people');

        $this->actingAs($this->lead)->getJson('/api/team/search?q=Mo')->assertOk()->assertJsonPath('people.0.name', 'Mo');
        $this->assertContains('Secret checkout space', array_column($this->actingAs($this->admin)->getJson('/api/team/search?q=secret')->json('departments'), 'name'));
        $this->actingAs($this->member)->getJson('/api/team/search?q=c')->assertOk()->assertJsonPath('tasks', []);
    }

    public function test_the_person_page_reports_progress_over_eight_weeks(): void
    {
        $id = $this->task(['title' => 'Shipped', 'assignee_ids' => [$this->member->id], 'due_date' => now()->addDay()->toDateString()])->id;
        $this->actingAs($this->member)->patchJson("/api/team/tasks/{$id}", ['status' => 'done'])->assertOk();
        $progress = $this->actingAs($this->lead)->getJson("/api/team/people/{$this->member->id}")->assertOk()->json('progress');
        $this->assertCount(8, $progress['weeks']);
        $this->assertSame(1, $progress['done_total']);
        $this->assertSame(1, end($progress['weeks'])['done']);
        $this->assertSame(100, $progress['on_time_rate']);
        $this->assertSame('Shipped', $progress['recent'][0]['title']);
    }

    public function test_a_department_roster_shows_roles_and_work_and_keeps_attendance_for_the_admin(): void
    {
        $this->task(['title' => 'Mine', 'assignee_ids' => [$this->member->id]]);
        $url = "/api/team/spaces/{$this->spaceId}/people";

        $asMember = $this->actingAs($this->member)->getJson($url)->assertOk()->assertJsonCount(3, 'people')
            ->assertJsonPath('can_see_load', false)->assertJsonPath('can_see_attendance', false);
        $mo = collect($asMember->json('people'))->firstWhere('name', 'Mo');
        $this->assertSame('member', $mo['role']);
        $this->assertSame(1, $mo['open_tasks']);
        $this->assertArrayNotHasKey('load', $mo);
        $this->assertArrayNotHasKey('attendance_today', $mo);
        $this->assertSame('lead', collect($asMember->json('people'))->firstWhere('name', 'Lena Lead')['role']);

        $asLead = $this->actingAs($this->lead)->getJson($url)->assertOk()->assertJsonPath('can_see_load', true);
        $this->assertArrayHasKey('load', $asLead->json('people.0'));
        $this->assertArrayNotHasKey('attendance_today', $asLead->json('people.0'));

        $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonPath('can_see_attendance', true)->assertJsonPath('people.0.attendance_today', null);
        $this->actingAs($this->makeEmployee('Outsider'))->getJson($url)->assertNotFound();
    }

    public function test_a_big_department_page_loads_tasks_in_pages(): void
    {
        foreach (range(2, 5) as $n) {
            $this->task(['title' => "Task {$n}"]);
        }
        $url = "/api/team/spaces/{$this->spaceId}";
        // Without a limit everything comes back, as before.
        $this->assertCount(5, $this->actingAs($this->member)->getJson($url)->assertJsonMissingPath('next_cursor')->json('tasks'));

        $first = $this->actingAs($this->member)->getJson("{$url}?limit=2")->assertOk()->assertJsonPath('tasks_total', 5)->assertJsonCount(2, 'tasks');
        $second = $this->actingAs($this->member)->getJson("{$url}?limit=2&cursor=".$first->json('next_cursor'))->assertJsonCount(2, 'tasks');
        $last = $this->actingAs($this->member)->getJson("{$url}?limit=2&cursor=".$second->json('next_cursor'))->assertJsonCount(1, 'tasks')->assertJsonPath('next_cursor', null);
        $ids = array_merge(array_column($first->json('tasks'), 'id'), array_column($second->json('tasks'), 'id'), array_column($last->json('tasks'), 'id'));
        $this->assertCount(5, array_unique($ids));
    }

    public function test_a_checklist_is_ticked_off_and_remembered(): void
    {
        $id = $this->actingAs($this->member)->postJson("/api/team/tasks/{$this->task->id}/checklist", ['title' => 'Test on a phone'])->assertCreated()->json('task.checklist.0.id');
        $this->actingAs($this->mate)->patchJson("/api/team/checklist/{$id}", ['done' => true])->assertOk()
            ->assertJsonPath('task.checklist_done', 1)->assertJsonPath('task.history.0.action', 'checklist_done');
        // A checklist is a reminder list; progress still follows subtasks and status.
        $this->actingAs($this->member)->getJson("/api/team/tasks/{$this->task->id}")->assertJsonPath('task.progress', 0);
        $this->actingAs($this->member)->deleteJson("/api/team/checklist/{$id}")->assertOk()->assertJsonPath('task.checklist_total', 0);
    }

    public function test_a_mention_tells_exactly_the_person_named(): void
    {
        $this->say($this->member, 'Can @Mo Khan look at this?')->assertCreated()->assertJsonPath('task.comments.0.author', 'Mo');
        Notification::assertSentTo($this->mate, TeamTaskNotice::class);
        Notification::assertNotSentTo($this->lead, TeamTaskNotice::class);

        Notification::fake();
        $this->say($this->mate, 'Thanks @mo, and @Ada Admin. Not @Mohammed.')->assertCreated();
        Notification::assertSentTo([$this->member, $this->admin], TeamTaskNotice::class);
        Notification::assertNotSentTo($this->mate, TeamTaskNotice::class);

        Notification::fake();
        $outsider = $this->makeEmployee('Otto');
        $this->say($this->member, '@Otto @Mo nobody hears of this')->assertCreated();
        Notification::assertNotSentTo([$outsider, $this->member], TeamTaskNotice::class);
    }

    public function test_comments_are_removed_by_their_author_or_a_lead(): void
    {
        $id = $this->say($this->member, 'Mine')->json('task.comments.0.id');
        $this->actingAs($this->mate)->deleteJson("/api/team/comments/{$id}")->assertForbidden();
        $this->actingAs($this->lead)->deleteJson("/api/team/comments/{$id}")->assertOk()->assertJsonCount(0, 'task.comments');
    }

    public function test_files_are_checked_stored_privately_and_removed_by_their_owner_or_a_lead(): void
    {
        $this->upload($this->member, UploadedFile::fake()->createWithContent('run.php', '<?php echo 1;'))->assertUnprocessable();
        $id = $this->upload($this->member)->assertCreated()->assertJsonPath('task.files.0.name', 'notes.txt')->json('task.files.0.id');
        $row = Attachment::findOrFail($id);
        Storage::disk('local')->assertExists($row->path);
        $this->actingAs($this->mate)->get("/api/team/files/{$id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->mate)->deleteJson("/api/team/files/{$id}")->assertForbidden();
        $this->actingAs($this->member)->deleteJson("/api/team/files/{$id}")->assertOk()->assertJsonCount(0, 'task.files');
        $this->actingAs($this->member)->getJson("/api/team/files/{$id}")->assertNotFound();
    }

    public function test_the_files_of_a_deleted_task_and_its_subtasks_wait_in_the_trash_and_go_when_it_is_emptied(): void
    {
        $parent = $this->task;
        $this->task = $this->task(['title' => 'Step', 'parent_id' => $parent->id]);
        $id = $this->upload($this->lead)->json('task.files.0.id');
        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$parent->id}")->assertOk();
        $this->assertNotSoftDeleted('attachments', ['id' => $id]);

        $this->actingAs($this->lead)->postJson("/api/team/trash/{$parent->id}/restore")->assertOk();
        $this->actingAs($this->lead)->get("/api/team/files/{$id}")->assertOk();

        $this->actingAs($this->lead)->deleteJson("/api/team/tasks/{$parent->id}")->assertOk();
        TeamTask::onlyTrashed()->update(['deleted_at' => now()->subDays(31)]);
        $this->artisan('team:purge-trash')->expectsOutput('Removed: 1');
        $this->assertSoftDeleted('attachments', ['id' => $id]);
    }

    public function test_outsiders_and_agencies_find_nothing(): void
    {
        $item = $this->actingAs($this->member)->postJson("/api/team/tasks/{$this->task->id}/checklist", ['title' => 'x'])->json('task.checklist.0.id');
        $comment = $this->say($this->member, 'x')->json('task.comments.0.id');
        $file = $this->upload($this->member)->json('task.files.0.id');
        $agency = $this->makeAgency('Acme');
        foreach ([$this->makeEmployee('Otto'), $this->makeOwner($agency)] as $stranger) {
            $this->say($stranger, 'hi')->assertNotFound();
            $this->upload($stranger)->assertNotFound();
            $this->actingAs($stranger)->patchJson("/api/team/checklist/{$item}", ['done' => true])->assertNotFound();
            $this->actingAs($stranger)->deleteJson("/api/team/comments/{$comment}")->assertNotFound();
            $this->actingAs($stranger)->getJson("/api/team/files/{$file}")->assertNotFound();
            $this->actingAs($stranger)->deleteJson("/api/team/files/{$file}")->assertNotFound();
        }
    }

    public function test_nothing_is_added_to_an_archived_list(): void
    {
        $this->actingAs($this->admin)->patchJson("/api/team/lists/{$this->listId}", ['archived' => true])->assertOk();
        $this->say($this->admin, 'late')->assertUnprocessable();
        $this->upload($this->admin)->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/api/team/tasks/{$this->task->id}/checklist", ['title' => 'x'])->assertUnprocessable();
    }
}
