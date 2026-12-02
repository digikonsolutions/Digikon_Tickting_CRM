<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AssistantTurn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAssistantTurnTest extends TestCase
{
    use RefreshDatabase;

    private function turn(User $user, array $extra = []): AssistantTurn
    {
        return AssistantTurn::create($extra + ['user_id' => $user->id, 'role' => $user->role->value, 'channel' => 'rules', 'message' => 'today', 'understood' => true]);
    }

    public function test_only_an_administrator_can_read_the_chat_log(): void
    {
        $employee = User::factory()->create(['role' => Role::Employee, 'agency_id' => null]);
        $lead = User::factory()->create(['role' => Role::TeamLead, 'agency_id' => null]);

        $this->actingAs($employee)->getJson('/api/admin/assistant-turns')->assertForbidden();
        $this->actingAs($lead)->getJson('/api/admin/assistant-turns')->assertForbidden();
    }

    public function test_the_log_counts_and_filters_weak_answers(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin, 'agency_id' => null]);
        $employee = User::factory()->create(['role' => Role::Employee, 'agency_id' => null, 'name' => 'Ed']);
        $this->turn($employee, ['rating' => 'up']);
        $this->turn($employee, ['rating' => 'down', 'comment' => 'Missed my ticket', 'message' => 'what is stuck']);
        $this->turn($employee, ['understood' => false, 'message' => 'blorp']);
        $old = $this->turn($employee, ['message' => 'old one']);
        $old->forceFill(['created_at' => now()->subDays(45)])->save();

        $all = $this->actingAs($admin)->getJson('/api/admin/assistant-turns')->assertOk();
        $all->assertJsonPath('counts', ['total' => 3, 'missed' => 1, 'up' => 1, 'down' => 1])->assertJsonCount(3, 'turns');

        $down = $this->getJson('/api/admin/assistant-turns?filter=down')->assertOk();
        $down->assertJsonCount(1, 'turns')->assertJsonPath('turns.0.comment', 'Missed my ticket')->assertJsonPath('turns.0.person', 'Ed');
        $this->getJson('/api/admin/assistant-turns?filter=missed')->assertJsonCount(1, 'turns')->assertJsonPath('turns.0.message', 'blorp');
        $this->getJson('/api/admin/assistant-turns?filter=nonsense')->assertUnprocessable();
    }
}
