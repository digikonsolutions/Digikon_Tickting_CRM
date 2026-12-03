<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "This may already be asked": open tickets saying nearly the same, by plain word matching, in the reader's own view only. */
class SimilarTicketsTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $carl;

    private User $cara;

    private WorkItem $carls;

    private WorkItem $caras;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agency = Agency::create(['name' => 'Northwind', 'ticket_prefix' => 'NW']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->carl = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->cara = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->carls = $this->project($this->agency, $this->carl);
        $this->caras = $this->project($this->agency, $this->cara);
    }

    public function test_an_open_ticket_that_says_the_same_is_shown_with_a_link_and_a_different_one_is_not(): void
    {
        $same = $this->ticket($this->carls, 'Fix the booking form reminder emails', 'Reminder emails for the booking form are not sent.');
        $this->ticket($this->carls, 'Update the pricing page photos', 'Swap the hero photos on the pricing page.');

        $found = $this->suggest($this->owner, 'Booking form reminder emails not sent', 'The reminder emails of our booking form stopped.')->assertOk()->json('similar');

        $this->assertCount(1, $found);
        $this->assertSame($same->title, $found[0]['title']);
        $this->assertSame("/tickets/{$same->key}", $found[0]['link']);
        $this->assertContains('booking', $found[0]['shared']);
    }

    public function test_finished_tickets_and_short_or_unrelated_titles_are_left_alone(): void
    {
        $this->ticket($this->carls, 'Fix the booking form reminder emails', 'Reminder emails.', 'done');
        $this->ticket($this->carls, 'Fix the booking form reminder emails', 'Reminder emails.', 'cancelled');
        $this->ticket($this->carls, 'Build a long onboarding workflow with many automation steps and tags', 'Many words that mention booking once.');

        $this->suggest($this->owner, 'Booking form reminder emails')->assertJsonPath('similar', []);
        $this->suggest($this->owner, 'Booking form')->assertJsonPath('similar', []);
    }

    public function test_a_client_sees_only_their_own_tickets_and_no_other_agency_is_read(): void
    {
        $this->ticket($this->caras, 'Fix the booking form reminder emails', 'Reminder emails are not sent.');
        $other = Agency::create(['name' => 'Contoso', 'ticket_prefix' => 'CT']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);
        $this->ticket($this->project($other, $theirs), 'Fix the booking form reminder emails', 'Reminder emails are not sent.');

        $this->suggest($this->carl, 'Fix the booking form reminder emails')->assertJsonPath('similar', []);
        $this->assertCount(1, $this->suggest($this->owner, 'Fix the booking form reminder emails')->json('similar'));
        $this->assertCount(1, $this->suggest($this->cara, 'Fix the booking form reminder emails')->json('similar'));
    }

    private function suggest(User $user, string $title, ?string $description = null)
    {
        return $this->actingAs($user)->postJson('/api/agency/ticket-suggestions', ['title' => $title] + ($description === null ? [] : ['description' => $description]));
    }

    private function project(Agency $agency, User $client): WorkItem
    {
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $client->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);

        return WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $client->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => 'Site', 'description' => 'Work.', 'estimated_hours' => 20, 'start_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'in_progress',
        ]);
    }

    private function ticket(WorkItem $project, string $title, string $description, string $status = 'todo'): Ticket
    {
        $this->number++;

        return Ticket::create([
            'agency_id' => $project->agency_id, 'work_item_id' => $project->id, 'created_by' => $project->client_id, 'number' => $this->number,
            'title' => $title, 'description' => $description, 'estimated_hours' => 1, 'position' => $this->number, 'status' => $status,
        ]);
    }
}
