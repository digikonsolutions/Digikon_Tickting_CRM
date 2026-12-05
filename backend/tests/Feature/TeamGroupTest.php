<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\TeamGroup;
use App\Models\TeamTask;
use App\Models\User;
use App\Notifications\TeamTaskNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Teams inside a department: the department lead makes them; a team lead assigns and first reviews their people's work. */
class TeamGroupTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $manager;

    private User $head;

    private User $dev;

    private User $other;

    private int $spaceId;

    private int $listId;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = User::factory()->create(['role' => Role::Admin]);
        $this->manager = $this->makeEmployee('Dina Manager');
        $this->head = $this->makeEmployee('Tess Team');
        $this->dev = $this->makeEmployee('Dev Member');
        $this->other = $this->makeEmployee('Olly Other');
        $this->spaceId = $this->actingAs($admin)->postJson('/api/team/spaces', [
            'name' => 'Build', 'members' => [['user_id' => $this->manager->id, 'is_lead' => true], ['user_id' => $this->head->id], ['user_id' => $this->dev->id], ['user_id' => $this->other->id]],
        ])->json('space.id');
        $this->listId = $this->actingAs($this->manager)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Sites'])->json('list.id');
    }

    private function team(): int
    {
        return $this->actingAs($this->manager)->postJson("/api/team/spaces/{$this->spaceId}/teams", ['name' => 'Front end', 'lead_id' => $this->head->id, 'member_ids' => [$this->dev->id]])
            ->assertCreated()->json('teams.0.id');
    }

    private function task(User $by, array $data = [])
    {
        return $this->actingAs($by)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Header', ...$data]);
    }

    public function test_only_the_department_lead_or_admin_sets_up_teams_and_load_is_not_for_everyone(): void
    {
        $this->actingAs($this->head)->postJson("/api/team/spaces/{$this->spaceId}/teams", ['name' => 'Mine'])->assertForbidden();
        $this->team();
        $url = "/api/team/spaces/{$this->spaceId}/teams";

        $this->actingAs($this->head)->getJson($url)->assertOk()->assertJsonPath('teams.0.sees_load', true)->assertJsonCount(2, 'teams.0.members');
        $this->actingAs($this->dev)->getJson($url)->assertOk()->assertJsonPath('teams.0.sees_load', false)->assertJsonMissingPath('teams.0.members.0.load');
        $this->actingAs($this->makeEmployee('Nobody'))->getJson($url)->assertNotFound();
        $this->actingAs($this->manager)->postJson($url, ['name' => 'Bad', 'member_ids' => [$this->makeEmployee('Stranger')->id]])->assertUnprocessable();
    }

    public function test_a_team_lead_assigns_their_own_people_only(): void
    {
        $this->task($this->head, ['assignee_ids' => [$this->dev->id]])->assertForbidden();
        $this->team();

        $this->task($this->head, ['assignee_ids' => [$this->dev->id]])->assertCreated();
        $this->task($this->head, ['assignee_ids' => [$this->other->id]])->assertForbidden();
        $this->task($this->dev, ['assignee_ids' => [$this->head->id]])->assertForbidden();
        $this->actingAs($this->head)->getJson("/api/team/spaces/{$this->spaceId}")->assertJsonPath('space.assignable_ids', [$this->head->id, $this->dev->id]);
    }

    public function test_a_team_lead_reviews_their_peoples_work_unless_a_reviewer_is_named(): void
    {
        $this->team();
        $id = $this->task($this->manager, ['assignee_ids' => [$this->dev->id]])->json('task.id');

        Notification::fake();
        $this->actingAs($this->dev)->patchJson("/api/team/tasks/{$id}", ['status' => 'in_review'])->assertOk();
        Notification::assertSentTo($this->head, TeamTaskNotice::class);
        $this->actingAs($this->head)->getJson('/api/team/dashboard')->assertJsonPath('review.0.id', $id);
        $this->actingAs($this->other)->patchJson("/api/team/tasks/{$id}", ['status' => 'done'])->assertForbidden();
        $this->actingAs($this->head)->patchJson("/api/team/tasks/{$id}", ['status' => 'done'])->assertOk();

        $named = $this->task($this->manager, ['assignee_ids' => [$this->dev->id], 'reviewer_id' => $this->other->id])->json('task.id');
        $this->actingAs($this->dev)->patchJson("/api/team/tasks/{$named}", ['status' => 'in_review'])->assertOk();
        $this->actingAs($this->head)->getJson('/api/team/dashboard')->assertJsonCount(0, 'review');
        $this->actingAs($this->head)->patchJson("/api/team/tasks/{$named}", ['status' => 'done'])->assertForbidden();
        $this->assertSame('in_review', TeamTask::find($named)->status);
    }

    public function test_leaving_the_department_leaves_its_teams(): void
    {
        $team = $this->team();

        $this->actingAs(User::query()->where('role', Role::Admin)->first())->patchJson("/api/team/spaces/{$this->spaceId}", [
            'members' => [['user_id' => $this->manager->id, 'is_lead' => true], ['user_id' => $this->dev->id]],
        ])->assertOk();

        $this->assertNull(TeamGroup::find($team)->lead_id);
        $this->assertSame([$this->dev->id], TeamGroup::find($team)->members()->pluck('users.id')->all());
    }
}
