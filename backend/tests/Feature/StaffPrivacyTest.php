<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AgencyProfile;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Employees never see an agency's real name or its people's names and contacts; agencies never see employee emails. */
class StaffPrivacyTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $employee;

    private User $admin;

    private WorkItem $project;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
        $this->agency = Agency::create(['name' => 'Zephyr Marketing Ltd', 'slug' => 'zephyr', 'ticket_prefix' => 'ZEPH']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'name' => 'Olga Zephyrowner', 'email' => 'olga@zephyr-marketing.test', 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $this->employee = $this->makeEmployee('Sam Staffer', ['email' => 'sam.staffer@staff.test']);
        $assignment = $this->hold($this->employee, $this->agency, $this->owner);
        $this->project = $this->book($assignment, 'in_progress', [[$this->today->addDays(2), 2]], null, 'Website rebuild');
        $this->ticket = Ticket::findOrFail($this->actingAs($this->owner)->postJson("/api/agency/projects/{$this->project->id}/tickets", ['title' => 'Header', 'description' => 'd', 'estimated_hours' => 2])->json('ticket.id'));
    }

    public function test_employee_sees_the_alias_and_never_the_real_agency_or_owner(): void
    {
        $this->actingAs($this->owner)->postJson("/api/tickets/{$this->ticket->id}/comments", ['body' => 'Hi from Olga Zephyrowner at Zephyr Marketing Ltd'])->assertCreated();

        $this->actingAs($this->employee);
        foreach (['/api/work-items/mine', '/api/work-items/mine/tickets', "/api/tickets/{$this->ticket->id}/comments", "/api/tickets/{$this->ticket->id}/timeline"] as $path) {
            $body = $this->getJson($path)->assertOk()->getContent();
            foreach (['Zephyr Marketing', 'Olga', 'olga@zephyr', 'Zephyrowner'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, "{$path} leaks {$needle}");
            }
        }
        $this->assertStringContainsString('Client ZEPH', $this->getJson('/api/work-items/mine')->getContent());
    }

    public function test_admin_sets_the_alias_and_employees_see_it(): void
    {
        $this->actingAs($this->admin)->patchJson("/api/admin/agencies/{$this->agency->id}/staff-alias", ['alias' => 'Maple Co'])
            ->assertOk()->assertJsonPath('agency.shown_to_staff', 'Maple Co');
        $this->assertStringContainsString('Maple Co', $this->actingAs($this->employee)->getJson('/api/work-items/mine')->getContent());

        $this->actingAs($this->admin)->patchJson("/api/admin/agencies/{$this->agency->id}/staff-alias", ['alias' => ''])
            ->assertOk()->assertJsonPath('agency.shown_to_staff', 'Client ZEPH');
    }

    public function test_only_admin_can_set_the_alias(): void
    {
        $this->actingAs($this->owner)->patchJson("/api/admin/agencies/{$this->agency->id}/staff-alias", ['alias' => 'X'])->assertForbidden();
        $this->actingAs($this->employee)->patchJson("/api/admin/agencies/{$this->agency->id}/staff-alias", ['alias' => 'X'])->assertForbidden();
    }

    public function test_the_account_manager_still_sees_the_real_name(): void
    {
        $profile = AgencyProfile::query()->firstOrNew(['agency_id' => $this->agency->id]);
        $profile->forceFill(['agency_id' => $this->agency->id, 'account_manager_id' => $this->employee->id])->save();
        $body = $this->actingAs($this->employee)->getJson('/api/work-items/mine')->getContent();
        $this->assertStringContainsString('Zephyr Marketing', $body);
    }

    public function test_agency_pages_never_show_employee_emails(): void
    {
        $this->actingAs($this->owner);
        foreach (['/api/agency/team', '/api/agency/employees/available', '/api/agency/assignments'] as $path) {
            $body = $this->getJson($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('sam.staffer@staff.test', $body, "{$path} leaks an employee email");
        }
        // Agencies know our people by first name only.
        $team = $this->getJson('/api/agency/team')->getContent();
        $this->assertStringContainsString('"Sam"', $team);
        $this->assertStringNotContainsString('Sam Staffer', $team);
    }

    public function test_the_agency_team_lists_only_its_own_people(): void
    {
        $other = Agency::create(['name' => 'Other Co', 'slug' => 'other']);
        $otherOwner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);
        $this->hold($this->makeEmployee('Olivia Elsewhere'), $other, $otherOwner);
        $this->makeEmployee('Pat Unassigned');

        $body = $this->actingAs($this->owner)->getJson('/api/agency/team')->assertOk()->getContent();
        $this->assertStringNotContainsString('Olivia Elsewhere', $body);
        $this->assertStringNotContainsString('Pat Unassigned', $body);
    }
}

