<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Support\StaffCapability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

class ManagerTicketTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private User $manager;

    private User $sara;

    private User $owner;

    private Agency $alpha;

    private WorkItem $project;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scheduling.require_timeline_review' => true]);
        // A Wednesday morning, before the booking cut-off.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', config('app.timezone')));
        $this->setUpWeek();

        $this->manager = $this->makeEmployee('Mona Manager', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);
        $this->sara = $this->makeEmployee('Sara');
        $this->alpha = $this->makeAgency('Alpha');
        $this->alpha->profile()->updateOrCreate([], ['account_manager_id' => $this->manager->id]);
        $this->owner = $this->makeOwner($this->alpha);
        $this->project = $this->book($this->hold($this->sara, $this->alpha, $this->owner), 'scheduled', [[$this->today, 3], [$this->today->addDay(), 3]]);
    }

    /** @return array<string, mixed> */
    private function body(string $title, float $hours): array
    {
        return ['title' => $title, 'description' => 'Build it.', 'estimated_hours' => $hours];
    }

    private function add(string $title, float $hours): int
    {
        return $this->actingAs($this->manager)->postJson("/api/manager/projects/{$this->project->id}/tickets", $this->body($title, $hours))
            ->assertCreated()->json('ticket.id');
    }

    /** @return array<string, mixed> */
    private function listed(): array
    {
        return $this->actingAs($this->manager)->getJson("/api/manager/projects?employee={$this->sara->id}&date={$this->today->toDateString()}")
            ->assertOk()->json('projects.0');
    }

    public function test_a_manager_clears_time_without_a_ticket(): void
    {
        $before = $this->listed();
        $this->assertEquals([6, 3, $this->today->toDateString()], [$before['room'], $before['to_cover'], $before['uncovered_from']]);

        $id = $this->add('Landing page', 3);

        $ticket = Ticket::findOrFail($id);
        $this->assertSame($this->manager->id, $ticket->created_by);
        $this->assertSame($this->today->toDateString(), $ticket->start_date->toDateString());
        // It waits for the manager or the admin to approve it before work starts.
        $this->assertSame('proposed', $ticket->timeline_status);

        $after = $this->listed();
        $this->assertEquals([3, 0, $this->today->addDay()->toDateString()], [$after['room'], $after['to_cover'], $after['uncovered_from']]);
        $this->assertTrue($after['tickets'][0]['waiting_confirm']);
        $day = $this->actingAs($this->manager)->getJson('/api/manager/day')->assertOk()->json('people.0');
        $this->assertEquals([3, 0], [$day['given'], $day['without_ticket']]);
    }

    public function test_the_manager_approves_a_waiting_ticket_as_the_admin_can(): void
    {
        $id = $this->add('Landing page', 3);
        $other = $this->makeEmployee('Otto Other', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);
        $this->actingAs($other)->postJson("/api/manager/tickets/{$id}/approve")->assertNotFound();

        $this->actingAs($this->manager)->postJson("/api/manager/tickets/{$id}/approve")->assertOk();

        $ticket = Ticket::findOrFail($id);
        $this->assertSame(['confirmed', $this->manager->id], [$ticket->timeline_status, $ticket->timeline_confirmed_by]);
        $this->assertFalse($this->listed()['tickets'][0]['waiting_confirm']);
        $this->actingAs($this->manager)->postJson("/api/manager/tickets/{$id}/approve")->assertStatus(422);

        // While the project's own days wait for the admin, its tickets wait with it.
        $next = $this->add('Footer', 1);
        $this->project->forceFill(['timeline_status' => 'proposed'])->save();
        $this->actingAs($this->manager)->postJson("/api/manager/tickets/{$next}/approve")->assertStatus(422);
    }

    public function test_ticket_hours_stay_inside_the_project(): void
    {
        $this->actingAs($this->manager)->postJson("/api/manager/projects/{$this->project->id}/tickets", $this->body('Too big', 7))
            ->assertStatus(422)->assertJsonValidationErrors('estimated_hours');
        $this->assertSame(0, Ticket::count());
    }

    public function test_the_order_decides_which_ticket_gets_the_first_day(): void
    {
        $first = $this->add('First', 3);
        $second = $this->add('Second', 3);

        $this->actingAs($this->manager)->patchJson("/api/manager/projects/{$this->project->id}/tickets/reorder", ['ticket_ids' => [$second, $first]])
            ->assertOk()->assertJsonPath('order', [$second, $first]);

        $this->assertSame($this->today->toDateString(), Ticket::findOrFail($second)->start_date->toDateString());
        $this->assertSame($this->today->addDay()->toDateString(), Ticket::findOrFail($first)->start_date->toDateString());
    }

    public function test_only_the_account_manager_of_the_agency_may_change_its_tickets(): void
    {
        $url = "/api/manager/projects/{$this->project->id}/tickets";
        $other = $this->makeEmployee('Other manager', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);

        $this->actingAs($other)->postJson($url, $this->body('No', 1))->assertNotFound();
        $this->actingAs($other)->patchJson("{$url}/reorder", ['ticket_ids' => [1]])->assertNotFound();
        $this->actingAs($other)->getJson("/api/manager/projects?employee={$this->sara->id}")->assertOk()->assertJsonCount(0, 'projects');
        $this->actingAs($this->sara)->postJson($url, $this->body('No', 1))->assertNotFound();
        $this->actingAs($this->owner)->postJson($url, $this->body('No', 1))->assertForbidden();

        $this->manager->forceFill(['staff_capabilities' => []])->save();
        $this->actingAs($this->manager->fresh())->postJson($url, $this->body('No', 1))->assertNotFound();
        $this->assertSame(0, Ticket::count());
    }

    public function test_a_finished_project_is_not_reopened_by_a_manager(): void
    {
        $this->project->update(['status' => 'completed']);

        $this->actingAs($this->manager)->postJson("/api/manager/projects/{$this->project->id}/tickets", $this->body('Follow up', 1))->assertStatus(422);
        $this->assertSame('completed', $this->project->fresh()->status);
    }

    public function test_the_agency_sees_the_manager_as_support_and_never_by_name(): void
    {
        $first = $this->add('First', 3);
        $second = $this->add('Second', 3);
        $this->actingAs($this->manager)->patchJson("/api/manager/projects/{$this->project->id}/tickets/reorder", ['ticket_ids' => [$second, $first]])->assertOk();

        $list = $this->actingAs($this->owner)->getJson("/api/agency/projects/{$this->project->id}/tickets")->assertOk();
        $list->assertJsonPath('tickets.0.created_by_name', 'Alpha Support')->assertJsonPath('tickets.0.created_by', null)
            ->assertJsonPath('tickets.0.created_by_role', 'support');
        $history = $this->actingAs($this->owner)->getJson("/api/tickets/{$first}/timeline")->assertOk();
        $review = $this->actingAs($this->owner)->getJson("/api/agency/projects/{$this->project->id}/timeline")->assertOk();

        foreach ([$list, $history, $review] as $response) {
            $this->assertStringNotContainsString('Mona', $response->getContent());
        }
        // The admin sees who it was.
        $admin = User::factory()->create(['role' => Role::Admin]);
        $this->assertStringContainsString('Mona', $this->actingAs($admin)->getJson("/api/tickets/{$first}/timeline")->assertOk()->getContent());
    }
}
