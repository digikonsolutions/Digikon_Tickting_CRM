<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\EmployeeSkill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks: warnings about a missing skill or an over-planned week before someone is given a task. */
class TeamAssignmentCheckTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    public function test_it_warns_without_refusing_and_only_about_people_the_asker_may_assign(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $lead = $this->makeEmployee('Lena');
        $person = $this->makeEmployee('Pat');
        EmployeeSkill::create(['user_id' => $person->id, 'name' => 'Figma', 'level' => 'expert']);
        $space = $this->actingAs($admin)->postJson('/api/team/spaces', ['name' => 'Skills', 'members' => [['user_id' => $lead->id, 'is_lead' => true], ['user_id' => $person->id]]])->json('space.id');
        $list = $this->actingAs($lead)->postJson("/api/team/spaces/{$space}/lists", ['name' => 'Work'])->json('list.id');
        $url = "/api/team/spaces/{$space}/assignment-check";

        $this->actingAs($lead)->postJson($url, ['assignee_ids' => [$person->id], 'required_skills' => ['figma'], 'estimate_hours' => 1])->assertOk()->assertExactJson(['people' => []]);

        $warnings = $this->actingAs($lead)->postJson($url, ['assignee_ids' => [$person->id], 'required_skills' => ['Figma', 'Webflow'], 'estimate_hours' => 500])
            ->assertOk()->json('people.0.warnings');
        $this->assertStringContainsString('does not list Webflow.', $warnings[0]);
        $this->assertStringContainsString('500 h', $warnings[1]);

        // A member asks about themselves only; nothing is said about anyone else.
        $this->actingAs($person)->postJson($url, ['assignee_ids' => [$lead->id], 'estimate_hours' => 500])->assertOk()->assertExactJson(['people' => []]);
        $this->actingAs($this->makeEmployee('Out'))->postJson($url, ['assignee_ids' => [$person->id]])->assertNotFound();

        // The warning never stops the work, and the skills are kept tidy on the task.
        $this->actingAs($lead)->postJson("/api/team/lists/{$list}/tasks", ['title' => 'Build', 'assignee_ids' => [$person->id], 'required_skills' => [' Webflow ', 'webflow', ''], 'estimate_hours' => 500])
            ->assertCreated()->assertJsonPath('task.required_skills', ['Webflow']);
    }
}
