<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AssistantTurn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatTurnFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['role' => Role::Employee, 'agency_id' => null]);
    }

    public function test_a_typed_message_is_logged_and_its_id_returned(): void
    {
        $employee = $this->employee();

        $id = $this->actingAs($employee)->postJson('/api/assistant/chat', ['message' => 'what should I do today'])
            ->assertOk()->json('turn');

        $turn = AssistantTurn::findOrFail($id);
        $this->assertSame($employee->id, $turn->user_id);
        $this->assertSame('employee', $turn->role);
        $this->assertSame('rules', $turn->channel);
        $this->assertSame('what should I do today', $turn->message);
        $this->assertTrue($turn->understood);
        $this->assertFalse($turn->used_ai);
        $this->assertNotNull($turn->answer_title);
    }

    public function test_a_message_that_looks_like_a_password_is_not_kept(): void
    {
        $id = $this->actingAs($this->employee())->postJson('/api/assistant/chat', ['message' => 'my password is hunter2hunter2'])->json('turn');

        $this->assertNull(AssistantTurn::findOrFail($id)->message);
    }

    public function test_a_message_the_rules_did_not_understand_is_logged_as_such(): void
    {
        $id = $this->actingAs($this->employee())->postJson('/api/assistant/chat', ['message' => 'zzqx blorp'])->json('turn');

        $this->assertFalse(AssistantTurn::findOrFail($id)->understood);
    }

    public function test_a_person_can_rate_change_and_take_back_their_rating(): void
    {
        $employee = $this->employee();
        $id = $this->actingAs($employee)->postJson('/api/assistant/chat', ['message' => 'today'])->json('turn');

        $this->actingAs($employee)->postJson("/api/assistant/turns/{$id}/feedback", ['rating' => 'down', 'comment' => 'Missed my ticket'])
            ->assertOk()->assertJsonPath('rating', 'down');
        $turn = AssistantTurn::findOrFail($id);
        $this->assertSame('down', $turn->rating);
        $this->assertSame('Missed my ticket', $turn->comment);
        $this->assertNotNull($turn->rated_at);

        $this->actingAs($employee)->postJson("/api/assistant/turns/{$id}/feedback", ['rating' => 'up'])->assertJsonPath('rating', 'up');
        $this->actingAs($employee)->postJson("/api/assistant/turns/{$id}/feedback", ['rating' => 'none'])->assertJsonPath('rating', null);
        $turn->refresh();
        $this->assertNull($turn->rating);
        $this->assertNull($turn->comment);
        $this->assertNull($turn->rated_at);
    }

    public function test_only_the_person_who_got_the_answer_can_rate_it(): void
    {
        $id = $this->actingAs($this->employee())->postJson('/api/assistant/chat', ['message' => 'today'])->json('turn');

        $this->actingAs($this->employee())->postJson("/api/assistant/turns/{$id}/feedback", ['rating' => 'up'])->assertNotFound();
        $this->assertNull(AssistantTurn::findOrFail($id)->rating);
    }

    public function test_a_rating_must_be_up_or_down_and_a_secret_comment_is_dropped(): void
    {
        $employee = $this->employee();
        $id = $this->actingAs($employee)->postJson('/api/assistant/chat', ['message' => 'today'])->json('turn');

        $this->actingAs($employee)->postJson("/api/assistant/turns/{$id}/feedback", ['rating' => 'great'])->assertUnprocessable();
        $this->actingAs($employee)->postJson("/api/assistant/turns/{$id}/feedback", ['rating' => 'down', 'comment' => 'password is hunter2hunter2'])->assertOk();
        $this->assertNull(AssistantTurn::findOrFail($id)->comment);
    }
}
