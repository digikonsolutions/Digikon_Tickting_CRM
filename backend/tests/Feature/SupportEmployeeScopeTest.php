<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** With the default settings an employee works what is theirs and routes nothing, whatever capabilities they hold. */
class SupportEmployeeScopeTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    private Ticket $mine;

    private Ticket $other;

    private User $worker;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFixture();
        $this->assertFalse(config('support.employee_dispatch'), 'dispatch is off unless switched on');
        // Every capability, to show that none of them opens the queue.
        $this->worker = User::factory()->create(['role' => Role::Employee, 'is_active' => true, 'staff_capabilities' => ['triage', 'builder', 'qa', 'delivery_manager', 'finance']]);
        $this->colleague = User::factory()->create(['role' => Role::Employee, 'is_active' => true, 'staff_capabilities' => []]);
        [$this->mine, $this->other] = collect(['Mine', 'Theirs'])->map(function (string $title): Ticket {
            $ref = $this->actingAs($this->u['client'])->postJson('/api/agency/support/tickets', ['type' => 'technical_support', 'title' => $title, 'description' => 'Please.', 'expected_result' => 'Fixed.', 'details' => ['goal' => 'x']])->assertCreated()->json('ticket.ref');

            return Ticket::query()->where('ref', $ref)->firstOrFail();
        })->all();
        $this->mine->forceFill(['assigned_to_id' => $this->worker->id, 'status' => 'assigned'])->save();
        $this->other->forceFill(['assigned_to_id' => $this->colleague->id, 'status' => 'assigned'])->save();
    }

    public function test_the_list_holds_only_the_employees_own_tickets(): void
    {
        $this->actingAs($this->worker)->getJson('/api/staff/tickets')->assertOk()
            ->assertJsonPath('can_dispatch', false)->assertJsonCount(1, 'tickets')->assertJsonPath('tickets.0.ref', $this->mine->ref)->assertJsonPath('counts.all', 1);
        $this->getJson("/api/staff/tickets/{$this->other->ref}")->assertNotFound();
        $this->getJson("/api/staff/tickets/{$this->mine->ref}")->assertOk();
    }

    public function test_an_employee_cannot_assign_route_or_bulk_change_anything(): void
    {
        $ref = $this->mine->ref;
        $this->actingAs($this->worker);

        $this->postJson("/api/staff/tickets/{$ref}/assign", ['assigned_to_id' => $this->colleague->id])->assertForbidden();
        $this->patchJson("/api/staff/tickets/{$ref}", ['priority' => 'urgent'])->assertForbidden();
        $this->postJson("/api/staff/tickets/{$ref}/convert", ['to' => 'change_request'])->assertForbidden();
        $this->postJson('/api/staff/tickets/bulk', ['refs' => [$ref], 'action' => 'assign', 'assigned_to_id' => $this->colleague->id])->assertForbidden();
        $this->getJson('/api/staff/workload')->assertForbidden();
        $this->getJson('/api/staff/dashboard')->assertForbidden();
        $this->putJson('/api/staff/settings', [])->assertForbidden();
        $this->assertSame($this->worker->id, $this->mine->fresh()->assigned_to_id);

        // The pickers offer only themselves and people who can review, with no routing powers listed.
        $people = collect($this->getJson('/api/staff/people')->assertOk()->json('people'));
        $this->assertNotContains($this->colleague->id, $people->pluck('id')->all());
        $this->assertSame(['builder', 'qa', 'finance'], $people->firstWhere('id', $this->worker->id)['capabilities']);

        // They still move their own ticket on.
        $this->postJson("/api/staff/tickets/{$ref}/transition", ['to' => 'in_progress'])->assertOk();
    }

    public function test_an_admin_still_sees_and_routes_everything(): void
    {
        $this->actingAs($this->u['admin'])->getJson('/api/staff/tickets')->assertOk()->assertJsonPath('can_dispatch', true)->assertJsonCount(2, 'tickets');
        $this->postJson("/api/staff/tickets/{$this->mine->ref}/assign", ['assigned_to_id' => $this->colleague->id])->assertOk();
    }
}
