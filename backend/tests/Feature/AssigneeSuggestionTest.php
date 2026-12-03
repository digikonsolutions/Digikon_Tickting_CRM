<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AssigneeSuggestion;
use App\Models\EmployeeAssignment;
use App\Models\LeaveRequest;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** "Who should take this?" for a support ticket: rules rank the staff, a person assigns, and the outcome is counted. */
class AssigneeSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $admin;

    private User $owner;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00', config('app.timezone')));
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id]);
        $this->alice = $this->employee('Alice Able');
        $this->bob = $this->employee('Bob Baker');
    }

    public function test_the_person_who_knows_the_agency_and_the_skill_comes_first_with_reasons(): void
    {
        EmployeeAssignment::create(['holder_id' => $this->owner->id, 'agency_id' => $this->agency->id, 'employee_id' => $this->bob->id, 'status' => 'active', 'active_employee_id' => $this->bob->id, 'started_at' => now()]);
        $this->bob->skills()->create(['name' => 'Booking Calendars', 'level' => 'expert']);
        $ticket = $this->ticket(['title' => 'Calendar will not open', 'service' => 'ghl']);
        $this->bob->employeeProfile()->create(['department' => 'ghl']);

        $response = $this->suggest($ticket);

        $response->assertOk()->assertJsonPath('suggestions.0.id', $this->bob->id)->assertJsonPath('suggestions.1.id', $this->alice->id)
            ->assertJsonPath('clear', true)->assertJsonPath('message', null);
        $reasons = implode(' | ', $response->json('suggestions.0.reasons'));
        foreach (['Already works with Northwind.', 'Matching skills: Booking Calendars (expert).', 'Their department handles GoHighLevel.', '36 h not yet booked in the next 7 days.', 'No open support tickets.'] as $expected) {
            $this->assertStringContainsString($expected, $reasons);
        }
        $this->assertNull($ticket->fresh()->assigned_to_id);
    }

    public function test_experience_counts_and_a_busy_or_absent_person_drops(): void
    {
        $this->ticket(['service' => 'ghl', 'status' => 'resolved', 'assigned_to_id' => $this->bob->id]);
        $first = $this->ticket(['service' => 'ghl']);
        $this->suggest($first)->assertJsonPath('suggestions.0.id', $this->bob->id)->assertJsonPath('suggestions.0.reasons.0', 'Finished 1 similar ticket before.');

        foreach (range(1, 3) as $n) {
            $this->ticket(['priority' => 'urgent', 'status' => 'in_progress', 'assigned_to_id' => $this->bob->id]);
        }
        $busy = $this->suggest($this->ticket(['service' => 'ghl']));
        $busy->assertJsonPath('suggestions.0.id', $this->alice->id);
        $this->assertContains('3 open support tickets (3 urgent).', $busy->json('suggestions.1.reasons'));

        LeaveRequest::create(['user_id' => $this->alice->id, 'type' => 'sick', 'start_date' => '2026-11-30', 'end_date' => '2026-12-05', 'days' => 6, 'reason' => 'Private', 'status' => 'approved']);
        $away = $this->suggest($this->ticket(['service' => 'ghl']));
        $away->assertJsonPath('suggestions.0.id', $this->bob->id)->assertJsonPath('suggestions.1.warnings.0', 'Away until 5 Dec.');
        $this->assertStringNotContainsStringIgnoringCase('sick', $away->getContent());
        $this->assertStringNotContainsString('Private', $away->getContent());
    }

    public function test_a_billing_ticket_goes_to_someone_with_the_finance_capability(): void
    {
        $this->bob->forceFill(['staff_capabilities' => ['finance']])->save();

        $this->suggest($this->ticket(['type' => 'billing', 'assigned_team' => 'finance']))
            ->assertJsonPath('suggestions.0.id', $this->bob->id)->assertJsonPath('clear', true);
    }

    public function test_only_active_employees_are_suggested(): void
    {
        $this->bob->forceFill(['is_active' => false])->save();
        User::factory()->create(['role' => Role::Admin, 'name' => 'Second Admin']);

        $response = $this->suggest($this->ticket())->assertJsonCount(1, 'suggestions')->assertJsonPath('suggestions.0.id', $this->alice->id);

        $response->assertJsonPath('clear', false);
        $this->assertStringContainsString('no single clear choice', $response->json('message'));
    }

    public function test_a_checker_is_suggested_only_when_the_ticket_needs_one_and_is_never_the_owner(): void
    {
        $plain = $this->ticket(['type' => 'technical_support']);
        $this->suggest($plain)->assertJsonPath('reviewer', null)->assertJsonPath('reviewer_message', null);

        $bug = $this->ticket(['type' => 'bug']);
        $this->assertStringContainsString('no other employee has the QA capability', $this->suggest($bug)->json('reviewer_message'));

        $this->alice->forceFill(['staff_capabilities' => ['qa']])->save();
        $this->bob->forceFill(['staff_capabilities' => ['qa']])->save();
        $response = $this->suggest($bug);
        $this->assertNotSame($response->json('suggestions.0.id'), $response->json('reviewer.id'));
    }

    public function test_taking_the_suggestion_or_choosing_someone_else_is_counted(): void
    {
        $first = $this->ticket();
        $suggested = $this->suggest($first)->json('suggestions.0.id');
        // Looking twice is still one suggestion.
        $this->suggest($first)->assertJsonPath('record', ['decided' => 0, 'accepted' => 0]);
        $this->assertSame(1, AssigneeSuggestion::query()->count());
        $this->assign($first, $suggested)->assertOk();
        $row = AssigneeSuggestion::query()->sole();
        $this->assertTrue($row->accepted);
        $this->assertSame([$suggested, $suggested, $this->admin->id], [$row->suggested_user_id, $row->chosen_user_id, $row->requested_by_id]);

        $second = $this->ticket();
        $top = $this->suggest($second)->json('suggestions.0.id');
        $this->assign($second, $top === $this->alice->id ? $this->bob->id : $this->alice->id)->assertOk();

        $this->suggest($this->ticket())->assertJsonPath('record', ['decided' => 2, 'accepted' => 1]);
    }

    public function test_looking_at_an_owned_ticket_or_assigning_without_asking_counts_nothing(): void
    {
        $owned = $this->ticket(['assigned_to_id' => $this->alice->id, 'status' => 'in_progress']);
        $this->suggest($owned)->assertOk();
        $this->assign($this->ticket(), $this->bob->id)->assertOk();

        $this->assertSame(0, AssigneeSuggestion::query()->count());
    }

    public function test_only_those_who_route_work_may_ask_and_only_about_unfinished_tickets(): void
    {
        $ticket = $this->ticket();
        $this->postJson("/api/staff/tickets/{$ticket->ref}/assignee-suggestion")->assertUnauthorized();
        $this->actingAs($this->owner)->postJson("/api/staff/tickets/{$ticket->ref}/assignee-suggestion")->assertForbidden();
        // An employee who does not own it cannot even see it.
        $this->actingAs($this->alice)->postJson("/api/staff/tickets/{$ticket->ref}/assignee-suggestion")->assertNotFound();
        $mine = $this->ticket(['assigned_to_id' => $this->alice->id, 'status' => 'assigned']);
        $this->actingAs($this->alice)->postJson("/api/staff/tickets/{$mine->ref}/assignee-suggestion")->assertForbidden();

        $this->suggest($this->ticket(['status' => 'closed']))->assertUnprocessable();
    }

    private function employee(string $name): User
    {
        return User::factory()->create(['role' => Role::Employee, 'name' => $name, 'is_active' => true]);
    }

    private function ticket(array $extra = []): Ticket
    {
        static $number = 0;
        $number++;

        return Ticket::create([
            'agency_id' => $this->agency->id, 'created_by' => $this->owner->id, 'number' => $number, 'ref' => 'DG-'.(5000 + $number),
            'title' => 'Something is wrong', 'description' => 'Please look.', 'priority' => 'normal', 'status' => 'new', 'type' => 'technical_support', 'kind' => 'support',
            ...$extra,
        ]);
    }

    private function suggest(Ticket $ticket): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/api/staff/tickets/{$ticket->ref}/assignee-suggestion");
    }

    private function assign(Ticket $ticket, int $userId): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/api/staff/tickets/{$ticket->ref}/assign", ['assigned_to_id' => $userId]);
    }
}
