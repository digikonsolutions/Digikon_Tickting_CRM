<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AiUsage;
use App\Models\AssistantTurn;
use App\Models\User;
use App\Services\Ai\ChatModel;
use App\Services\Ai\ModelTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The AI conversation for our own staff: administrators and employees. Read-only, off unless switched on, a limit each. */
class StaffAiChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '', 'ai.chat.enabled' => true, 'ai.staff.enabled' => true,
            'ai.daily_call_limit' => 500, 'ai.budget_usd' => 6.0, 'ai.staff.employee_daily_limit' => 3, 'ai.staff.admin_daily_limit' => 5,
        ]);
    }

    private function person(Role $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'agency_id' => null]);
    }

    private function talk(User $user, string $message = 'what should I do today?', array $extra = [])
    {
        return $this->actingAs($user)->postJson('/api/assistant/talk', ['message' => $message, 'history' => []] + $extra);
    }

    public function test_the_staff_switch_is_off_by_default_and_hides_the_conversation(): void
    {
        config(['ai.staff.enabled' => false]);
        foreach ([Role::Admin, Role::Employee] as $role) {
            $user = $this->person($role);
            $this->actingAs($user)->getJson('/api/assistant/chat/ai')->assertOk()->assertJsonPath('talk', false)->assertJsonPath('usage', null);
            $this->talk($user)->assertNotFound();
        }
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_an_employee_gets_the_conversation_with_their_own_count_and_no_agency_needed(): void
    {
        $employee = $this->person(Role::Employee);

        $this->actingAs($employee)->getJson('/api/assistant/chat/ai')->assertOk()
            ->assertJsonPath('talk', true)->assertJsonPath('test_mode', true)->assertJsonPath('usage.limit', 3)->assertJsonPath('usage.left', 3);

        $reply = $this->talk($employee)->assertOk()->assertJsonPath('ai', true);
        $this->assertNotEmpty($reply->json('answers'));
        $usage = AiUsage::query()->sole();
        $this->assertSame($employee->id, $usage->user_id);
        $this->assertNull($usage->agency_id);
        $this->assertSame('chat_talk', $usage->purpose);
        $this->actingAs($employee)->getJson('/api/assistant/chat/ai')->assertJsonPath('usage.left', 2);
    }

    public function test_an_administrator_gets_it_too_with_a_larger_share(): void
    {
        $admin = $this->person(Role::Admin);

        $this->actingAs($admin)->getJson('/api/assistant/chat/ai')->assertJsonPath('talk', true)->assertJsonPath('usage.limit', 5);
        $this->talk($admin)->assertOk()->assertJsonPath('ai', true);
        $this->assertSame($admin->id, AiUsage::query()->sole()->user_id);
    }

    public function test_each_person_has_a_daily_limit_and_then_the_rules_answer(): void
    {
        $employee = $this->person(Role::Employee);
        $other = $this->person(Role::Employee);
        foreach (range(1, 3) as $i) {
            $this->talk($employee, "plan my day {$i}")->assertOk()->assertJsonPath('ai', true);
        }

        $over = $this->talk($employee, 'and more please')->assertOk();
        $over->assertJsonPath('ai', false);
        $this->assertStringContainsString('share', (string) $over->json('notice'));
        $this->assertSame(3, AiUsage::query()->where('user_id', $employee->id)->count());
        // One person using their share leaves the next person's untouched.
        $this->talk($other, 'plan my day')->assertOk()->assertJsonPath('ai', true);
    }

    public function test_a_message_that_looks_like_a_password_is_never_sent(): void
    {
        $employee = $this->person(Role::Employee);

        $this->talk($employee, 'my password is hunter2hunter2 please help')->assertUnprocessable()->assertJsonValidationErrors('message');
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_a_greeting_or_a_preset_question_typed_word_for_word_costs_nothing(): void
    {
        $employee = $this->person(Role::Employee);

        $this->talk($employee, 'hello')->assertOk()->assertJsonPath('ai', false);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_the_model_is_given_read_only_tools_and_role_scoped_instructions(): void
    {
        $spy = new class implements ChatModel
        {
            public array $seen = [];

            public function ready(): bool
            {
                return true;
            }

            public function next(string $instructions, array $messages, array $tools): ModelTurn
            {
                $this->seen[] = ['instructions' => $instructions, 'tools' => array_column($tools, 'name'), 'schemas' => json_encode($tools)];

                return new ModelTurn('Nothing to add.');
            }
        };
        $this->app->instance(ChatModel::class, $spy);

        $this->talk($this->person(Role::Employee), 'create a new project for me please')->assertOk();
        $this->talk($this->person(Role::Admin), 'give me an overview of the platform')->assertOk();

        [$employee, $admin] = $spy->seen;
        // No form can be filled for staff: nothing is created or sent from here.
        $this->assertSame(['look_up', 'find_ticket', 'how_to'], $employee['tools']);
        $this->assertSame(['look_up', 'find_ticket', 'how_to'], $admin['tools']);
        $this->assertStringContainsString('an employee of the company', $employee['instructions']);
        $this->assertStringContainsString('only about this employee', $employee['instructions']);
        $this->assertStringContainsString('other people', $employee['instructions']);
        // It must not offer what it cannot give: no pay or salary information exists for it.
        $this->assertStringContainsString('no pay or salary information', $employee['instructions']);
        $this->assertStringNotContainsString('no pay or salary information', $admin['instructions']);
        $this->assertStringContainsString('an administrator of the company', $admin['instructions']);
        $this->assertStringContainsString('cannot change, assign, approve, cancel, delete or create', $employee['instructions']);
        // An employee is offered only their own kind of question, never the administrators' or an owner's.
        $this->assertStringContainsString('employee_today', $employee['schemas']);
        $this->assertStringNotContainsString('admin_platform_overview', $employee['schemas']);
        $this->assertStringNotContainsString('owner_today', $employee['schemas']);
        $this->assertStringContainsString('admin_platform_overview', $admin['schemas']);
    }

    public function test_the_model_cannot_make_an_employee_look_up_what_is_not_theirs(): void
    {
        $employee = $this->person(Role::Employee);
        $tools = app(\App\Services\Ai\ConversationTools::class);

        foreach (['admin_platform_overview', 'owner_today', 'client_today'] as $forbidden) {
            $run = $tools->run($employee, 'look_up', ['question' => $forbidden]);
            $this->assertTrue($run['failed'], $forbidden);
            $this->assertNull($run['answer']);
        }
        $this->assertTrue($tools->run($employee, 'fill_form', ['form' => 'ticket', 'title' => 'x'])['failed']);
        $this->assertFalse($tools->run($employee, 'look_up', ['question' => 'employee_today'])['failed']);
    }

    public function test_the_staff_ai_follows_the_installations_budget(): void
    {
        config(['ai.driver' => 'fake', 'ai.daily_call_limit' => 1]);
        $a = $this->person(Role::Employee);
        $b = $this->person(Role::Employee);

        $this->talk($a, 'plan my day')->assertOk()->assertJsonPath('ai', true);
        $this->talk($b, 'plan my day')->assertOk()->assertJsonPath('ai', false);
    }

    public function test_the_staff_turn_is_logged_for_the_thumbs(): void
    {
        $employee = $this->person(Role::Employee);

        $id = $this->talk($employee, 'plan my day')->assertOk()->json('turn');

        $turn = AssistantTurn::findOrFail($id);
        $this->assertSame('talk', $turn->channel);
        $this->assertTrue($turn->used_ai);
        $this->assertSame('employee', $turn->role);
    }

    public function test_other_roles_still_cannot_reach_it(): void
    {
        $lead = $this->person(Role::TeamLead);

        $this->actingAs($lead)->getJson('/api/assistant/chat/ai')->assertForbidden();
        $this->talk($lead)->assertForbidden();
    }
}
