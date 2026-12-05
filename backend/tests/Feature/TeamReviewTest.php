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

/** Team tasks: a named reviewer and acceptance criteria on a task. */
class TeamReviewTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $maker;

    private User $checker;

    private int $spaceId;

    private int $listId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['name' => 'Ada Admin', 'role' => Role::Admin]);
        $this->lead = $this->makeEmployee('Lena Lead');
        $this->maker = $this->makeEmployee('Mia Maker');
        $this->checker = $this->makeEmployee('Chet Checker');
        $this->spaceId = $this->actingAs($this->admin)->postJson('/api/team/spaces', [
            'name' => 'Review space',
            'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->maker->id], ['user_id' => $this->checker->id]],
        ])->json('space.id');
        $this->listId = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Site'])->json('list.id');
    }

    private function task(array $data = []): TeamTask
    {
        $id = $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->listId}/tasks", [
            'title' => 'Landing page', 'assignee_ids' => [$this->maker->id], 'reviewer_id' => $this->checker->id,
            'acceptance_criteria' => 'Loads on a phone', ...$data,
        ])->assertCreated()->json('task.id');

        return TeamTask::findOrFail($id);
    }

    public function test_only_the_reviewer_or_a_lead_counts_a_reviewed_task_as_done(): void
    {
        $task = $this->task();
        $url = "/api/team/tasks/{$task->id}";

        $this->actingAs($this->maker)->getJson($url)->assertJsonPath('task.reviewer.name', 'Chet Checker')
            ->assertJsonPath('task.acceptance_criteria', 'Loads on a phone')->assertJsonPath('task.permissions.approve', false);
        $this->actingAs($this->maker)->patchJson($url, ['status' => 'done'])->assertForbidden();
        // Before it waits for review, the reviewer has no say over its status.
        $this->actingAs($this->checker)->patchJson($url, ['status' => 'blocked', 'blocked_reason' => 'x'])->assertForbidden();

        Notification::fake();
        $this->actingAs($this->maker)->patchJson($url, ['status' => 'in_review'])->assertOk();
        Notification::assertSentTo($this->checker, TeamTaskNotice::class);
        Notification::assertNotSentTo($this->lead, TeamTaskNotice::class);

        $this->actingAs($this->checker)->getJson('/api/team/dashboard')->assertOk()->assertJsonPath('review.0.id', $task->id);
        $this->actingAs($this->checker)->patchJson($url, ['status' => 'done'])->assertOk()->assertJsonPath('task.status', 'done');
        Notification::assertSentTo($this->maker, TeamTaskNotice::class);

        $second = $this->task(['title' => 'Second']);
        $this->actingAs($this->lead)->patchJson("/api/team/tasks/{$second->id}", ['status' => 'done'])->assertOk();
    }

    public function test_without_a_reviewer_the_people_on_the_task_finish_it_as_before(): void
    {
        $task = $this->task(['reviewer_id' => null]);

        $this->actingAs($this->maker)->patchJson("/api/team/tasks/{$task->id}", ['status' => 'done'])->assertOk();
    }

    public function test_who_may_name_a_reviewer_and_who_can_be_one(): void
    {
        $task = $this->task();
        $url = "/api/team/tasks/{$task->id}";

        $this->actingAs($this->maker)->patchJson($url, ['reviewer_id' => null])->assertForbidden();
        $this->actingAs($this->maker)->patchJson($url, ['acceptance_criteria' => 'Anything'])->assertForbidden();
        $this->actingAs($this->lead)->patchJson($url, ['reviewer_id' => $this->maker->id])->assertUnprocessable()->assertJsonValidationErrors('reviewer_id');
        $this->actingAs($this->lead)->patchJson($url, ['assignee_ids' => [$this->checker->id]])->assertUnprocessable()->assertJsonValidationErrors('reviewer_id');
        $this->actingAs($this->lead)->patchJson($url, ['reviewer_id' => $this->makeEmployee('Out Sider')->id])->assertUnprocessable();
        // An administrator can review without being a member.
        $this->actingAs($this->lead)->patchJson($url, ['reviewer_id' => $this->admin->id])->assertOk()->assertJsonPath('task.reviewer.id', $this->admin->id);
        // The creator may write their own criteria.
        $own = $this->actingAs($this->maker)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Mine', 'acceptance_criteria' => 'Done means done'])->assertCreated()->json('task.id');
        $this->actingAs($this->maker)->patchJson("/api/team/tasks/{$own}", ['acceptance_criteria' => 'Changed'])->assertOk();
        $this->actingAs($this->maker)->patchJson("/api/team/tasks/{$own}", ['reviewer_id' => $this->checker->id])->assertForbidden();
    }

    public function test_a_reviewer_who_leaves_the_department_comes_off_unfinished_tasks(): void
    {
        $task = $this->task();

        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->spaceId}", [
            'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->maker->id]],
        ])->assertOk();

        $this->assertNull($task->refresh()->reviewer_id);
        $this->assertSame('Reviewer', $task->events()->first()->changes[0]['field']);
    }
}
