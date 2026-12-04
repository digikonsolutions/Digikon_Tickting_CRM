<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\TeamTask;
use App\Models\User;
use App\Notifications\TeamTaskNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks, Stage F: a space's own steps and fields, waiting, templates and rules. */
class TeamStageFTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $member;

    private int $spaceId;

    private int $listId;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->create(['name' => 'Ada Admin', 'role' => Role::Admin]);
        $this->lead = $this->makeEmployee('Lena Lead');
        $this->member = $this->makeEmployee('Mo');
        $this->spaceId = $this->actingAs($this->admin)->postJson('/api/team/spaces', [
            'name' => 'QA space',
            'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->member->id]],
        ])->json('space.id');
        $this->listId = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Website'])->json('list.id');
    }

    private function task(array $data = []): TeamTask
    {
        $id = $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Landing page', ...$data])->assertCreated()->json('task.id');

        return TeamTask::findOrFail($id);
    }

    private function change(User $who, TeamTask $task, array $data)
    {
        return $this->actingAs($who)->patchJson("/api/team/tasks/{$task->id}", $data);
    }

    private function add(string $what, array $data, ?User $who = null)
    {
        return $this->actingAs($who ?? $this->lead)->postJson("/api/team/spaces/{$this->spaceId}/{$what}", $data);
    }

    public function test_only_a_lead_or_admin_sets_up_a_space(): void
    {
        $this->add('statuses', ['name' => 'Client approval', 'base' => 'in_review'], $this->member)->assertForbidden();
        $this->add('fields', ['name' => 'Link', 'type' => 'text'], $this->member)->assertForbidden();
        $this->add('automations', ['trigger' => 'done', 'action' => 'tell_leads'], $this->member)->assertForbidden();
        $this->add('statuses', ['name' => 'Client approval', 'base' => 'in_review'], $this->makeEmployee('Out'))->assertNotFound();
        $this->add('statuses', ['name' => 'Done', 'base' => 'done'])->assertStatus(422);
        $id = $this->add('statuses', ['name' => 'Client approval', 'base' => 'in_review'], $this->admin)->assertCreated()->json('setup.statuses.0.id');
        $this->actingAs($this->member)->deleteJson("/api/team/statuses/{$id}")->assertForbidden();
        $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}")->assertJsonPath('setup.statuses.0.name', 'Client approval')->assertJsonPath('space.permissions.setup', false);
    }

    public function test_a_step_sets_its_status_and_is_left_with_a_plain_one(): void
    {
        $step = $this->add('statuses', ['name' => 'Client approval', 'base' => 'in_review'])->json('setup.statuses.0.id');
        $task = $this->task(['assignee_ids' => [$this->member->id]]);
        $this->change($this->member, $task, ['team_status_id' => $step])->assertOk()->assertJsonPath('task.status', 'in_review')->assertJsonPath('task.step.name', 'Client approval');
        $this->change($this->member, $task, ['title' => 'Landing page v2'])->assertOk()->assertJsonPath('task.step.name', 'Client approval');
        $this->change($this->member, $task, ['status' => 'in_review'])->assertOk()->assertJsonPath('task.step', null);
        $this->change($this->member, $task, ['team_status_id' => 999999])->assertStatus(422);
        $this->change($this->member, $task, ['team_status_id' => $step])->assertOk();
        $this->actingAs($this->lead)->deleteJson("/api/team/statuses/{$step}")->assertOk();
        $this->assertSame(['in_review', null], [$task->fresh()->status, $task->fresh()->team_status_id]);
    }

    public function test_a_step_of_one_list_is_only_for_that_lists_tasks(): void
    {
        $other = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Ads'])->json('list.id');
        $this->add('statuses', ['name' => 'Creative review', 'base' => 'in_review', 'team_list_id' => 999999])->assertStatus(422);
        $step = $this->add('statuses', ['name' => 'Creative review', 'base' => 'in_review', 'team_list_id' => $this->listId])->assertCreated()
            ->assertJsonPath('setup.statuses.0.team_list_id', $this->listId)->json('setup.statuses.0.id');

        $mine = $this->task(['assignee_ids' => [$this->member->id]]);
        $this->change($this->member, $mine, ['team_status_id' => $step])->assertOk()->assertJsonPath('task.step.name', 'Creative review');

        $elsewhere = TeamTask::findOrFail($this->actingAs($this->lead)->postJson("/api/team/lists/{$other}/tasks", ['title' => 'Other', 'assignee_ids' => [$this->member->id]])->json('task.id'));
        $this->change($this->member, $elsewhere, ['team_status_id' => $step])->assertStatus(422);
    }

    public function test_fields_are_checked_by_their_type(): void
    {
        $this->add('fields', ['name' => 'Platform', 'type' => 'choice', 'options' => ['One']])->assertStatus(422);
        $this->add('fields', ['name' => 'Platform', 'type' => 'choice', 'options' => ['WordPress', 'Shopify']])->assertCreated();
        $fields = $this->add('fields', ['name' => 'Pages', 'type' => 'number'])->json('setup.fields');
        [$platform, $pages] = array_column($fields, 'id');
        $task = $this->task();
        $this->change($this->member, $task, ['fields' => [$platform => 'Wix']])->assertStatus(422);
        $this->change($this->member, $task, ['fields' => [$pages => 'many']])->assertStatus(422);
        $this->change($this->member, $task, ['fields' => [$platform => 'Shopify', $pages => '5']])->assertOk()
            ->assertJsonPath("task.fields.{$platform}", 'Shopify')->assertJsonPath('task.history.0.changes.0.field', 'Platform');
        $this->change($this->member, $task, ['fields' => [$pages => '']])->assertOk();
        $this->assertSame(1, $task->fieldValues()->count());
        $csv = $this->actingAs($this->lead)->get("/api/team/spaces/{$this->spaceId}/export")->streamedContent();
        $this->assertStringContainsString('Platform,Pages', $csv);
        $this->assertStringContainsString('Shopify', $csv);
    }

    public function test_a_task_is_not_finished_before_what_it_waits_for(): void
    {
        $design = $this->task(['title' => 'Design']);
        $build = $this->task(['title' => 'Build', 'assignee_ids' => [$this->member->id]]);
        $url = "/api/team/tasks/{$build->id}/waits";
        $this->actingAs($this->member)->postJson($url, ['task_id' => $build->id])->assertStatus(422);
        $this->actingAs($this->member)->postJson($url, ['task_id' => $design->id])->assertCreated()
            ->assertJsonPath('task.waiting_on', 1)->assertJsonPath('task.waits_for.0.title', 'Design');
        // No circles, and nothing from another department.
        $this->actingAs($this->lead)->postJson("/api/team/tasks/{$design->id}/waits", ['task_id' => $build->id])->assertStatus(422);
        $other = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'Other'])->json('space.id');
        $list = $this->actingAs($this->admin)->postJson("/api/team/spaces/{$other}/lists", ['name' => 'L'])->json('list.id');
        $foreign = $this->actingAs($this->admin)->postJson("/api/team/lists/{$list}/tasks", ['title' => 'Elsewhere'])->json('task.id');
        $this->actingAs($this->member)->postJson($url, ['task_id' => $foreign])->assertStatus(422);

        $this->change($this->member, $build, ['status' => 'done'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->change($this->lead, $design, ['status' => 'done'])->assertOk()->assertJsonPath('task.holds.0.title', 'Build');
        $this->change($this->member, $build, ['status' => 'done'])->assertOk();
        $this->actingAs($this->member)->deleteJson("{$url}/{$design->id}")->assertOk()->assertJsonPath('task.waits_for', []);
    }

    public function test_a_template_starts_a_task_with_its_checklist_and_subtasks(): void
    {
        $task = $this->task(['title' => 'New campaign', 'priority' => 'high', 'tags' => ['Ads'], 'assignee_ids' => [$this->member->id], 'due_date' => '2027-01-20']);
        $this->actingAs($this->lead)->postJson("/api/team/tasks/{$task->id}/checklist", ['title' => 'Get the budget'])->assertCreated();
        $this->task(['title' => 'Write the ads', 'parent_id' => $task->id]);
        $this->actingAs($this->member)->postJson("/api/team/tasks/{$task->id}/template", ['name' => 'Campaign'])->assertForbidden();
        $id = $this->actingAs($this->lead)->postJson("/api/team/tasks/{$task->id}/template", ['name' => 'Campaign'])->assertCreated()->json('setup.templates.0.id');

        $this->actingAs($this->member)->postJson("/api/team/lists/{$this->listId}/from-template", ['template_id' => $id, 'title' => 'Spring campaign'])->assertCreated()
            ->assertJsonPath('task.title', 'Spring campaign')->assertJsonPath('task.priority', 'high')->assertJsonPath('task.tags', ['Ads'])
            ->assertJsonPath('task.assignees', [])->assertJsonPath('task.due_date', null)
            ->assertJsonPath('task.checklist.0.title', 'Get the budget')->assertJsonPath('task.subtasks.0.title', 'Write the ads');
    }

    public function test_rules_act_once_and_do_not_set_each_other_off(): void
    {
        $this->add('automations', ['trigger' => 'created', 'action' => 'assign', 'action_value' => (string) $this->makeEmployee('Out')->id])->assertStatus(422);
        $this->add('automations', ['trigger' => 'created', 'action' => 'assign', 'action_value' => (string) $this->member->id])->assertCreated();
        $this->add('automations', ['trigger' => 'created', 'action' => 'tag', 'action_value' => 'New'])->assertCreated();
        $this->add('automations', ['trigger' => 'in_review', 'action' => 'priority', 'action_value' => 'urgent'])->assertCreated();
        $this->add('automations', ['trigger' => 'in_review', 'action' => 'checklist', 'action_value' => 'Check on a phone'])->assertCreated();
        $this->add('automations', ['trigger' => 'done', 'action' => 'tell_leads'])->assertCreated();

        $task = $this->task();
        $this->assertSame([$this->member->id], $task->assignees->pluck('id')->all());
        $this->assertSame(['New'], $task->tags->pluck('name')->all());
        Notification::assertSentTo($this->member, TeamTaskNotice::class);

        $this->change($this->member, $task, ['status' => 'in_review'])->assertOk()->assertJsonPath('task.priority', 'urgent')->assertJsonPath('task.checklist.0.title', 'Check on a phone');
        $this->change($this->member, $task, ['status' => 'in_progress'])->assertOk();
        $this->change($this->member, $task, ['status' => 'in_review'])->assertOk()->assertJsonPath('task.checklist_total', 1);
        Notification::fake();
        $this->change($this->member, $task, ['status' => 'done'])->assertOk();
        Notification::assertSentTo($this->lead, TeamTaskNotice::class);
    }
}
