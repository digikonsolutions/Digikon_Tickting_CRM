<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks: the manager scorecard. */
class TeamScorecardTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    public function test_it_counts_delivery_review_and_blocks_for_the_departments_a_person_manages(): void
    {
        $this->travelTo('2027-03-01 08:00:00');
        $admin = User::factory()->create(['role' => Role::Admin]);
        $lead = $this->makeEmployee('Lena');
        $person = $this->makeEmployee('Pat');
        $space = $this->actingAs($admin)->postJson('/api/team/spaces', ['name' => 'Scored', 'members' => [['user_id' => $lead->id, 'is_lead' => true], ['user_id' => $person->id]]])->json('space.id');
        $list = $this->actingAs($lead)->postJson("/api/team/spaces/{$space}/lists", ['name' => 'Work'])->json('list.id');
        $make = fn (array $data) => $this->actingAs($lead)->postJson("/api/team/lists/{$list}/tasks", ['assignee_ids' => [$person->id], ...$data])->assertCreated()->json('task.id');
        $move = fn (User $by, int $id, array $change) => $this->actingAs($by)->patchJson("/api/team/tasks/{$id}", $change)->assertOk();

        $reviewed = $make(['title' => 'Reviewed', 'due_date' => '2027-03-10']);
        $make(['title' => 'Late', 'due_date' => '2027-02-25', 'start_date' => '2027-02-20']);

        $move($person, $reviewed, ['status' => 'in_review']);
        $this->travel(2)->hours();
        $move($lead, $reviewed, ['status' => 'in_progress']);
        $move($person, $reviewed, ['status' => 'blocked', 'blocked_reason' => 'Waiting']);
        $this->travel(4)->hours();
        $move($person, $reviewed, ['status' => 'in_review']);
        $this->travel(4)->hours();
        $move($lead, $reviewed, ['status' => 'done']);

        $card = $this->actingAs($lead)->getJson('/api/team/scorecard')->assertOk()->json('departments');
        $row = collect($card)->firstWhere('id', $space);
        $this->assertSame(['Lena'], $row['managers']);
        $this->assertSame(100, $row['on_time']['rate']);
        $this->assertSame(1, $row['overdue']['count']);
        $this->assertEquals(4, $row['overdue']['oldest_days']);
        $this->assertSame(['reviewed' => 2, 'sent_back' => 1, 'rate' => 50], $row['rework']);
        $this->assertEquals(3, $row['review_hours']);
        $this->assertSame(1, $row['blocked']['cleared']);
        $this->assertEquals(4, $row['blocked']['average_hours']);
        $this->assertCount(1, $card);

        $this->actingAs($person)->getJson('/api/team/scorecard')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/team/scorecard?days=90')->assertOk()->assertJsonPath('days', 90);
        $this->actingAs($admin)->getJson('/api/team/scorecard?days=7')->assertUnprocessable();
    }
}
