<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Ai\ChatModel;
use App\Services\Ai\ClaudeChatModel;
use App\Services\Ai\ClaudeRequest;
use App\Services\Ai\Conversation;
use App\Services\Ai\ModelTurn;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The AI conversation. Nothing here reaches a network: the model is scripted, or answers over a mock transport.
 *
 *   Agency Alpha: owner, clients Carl (project "Dentist site", Alice Able) and Cara (project "Gym newsletter", Bob Baker)
 *   Agency Beta: a project "Secret launch"
 */
class TalkTest extends TestCase
{
    use RefreshDatabase;

    private Agency $alpha;

    private User $owner;

    private User $carl;

    private User $cara;

    private WorkItem $dentist;

    private EmployeeAssignment $alice;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.enabled' => true, 'ai.driver' => 'claude', 'ai.agencies' => '*', 'ai.api_key' => 'test-key-not-real', 'ai.model' => 'claude-haiku-5-5', 'ai.chat.enabled' => true]);

        $this->alpha = Agency::create(['name' => 'Alpha', 'ticket_prefix' => 'ALPH']);
        $beta = Agency::create(['name' => 'Beta', 'ticket_prefix' => 'BETA']);
        $make = fn (string $name, Role $role, ?Agency $agency = null) => User::factory()->create(['name' => $name, 'role' => $role, 'agency_id' => $agency?->id]);
        $this->owner = $make('Olive Owner', Role::AgencyOwner, $this->alpha);
        $this->carl = $make('Carl One', Role::AgencyClient, $this->alpha);
        $this->cara = $make('Cara Two', Role::AgencyClient, $this->alpha);
        $betaOwner = $make('Otto Beta', Role::AgencyOwner, $beta);

        [$this->alice, $this->dentist] = $this->work($this->alpha, $this->owner, $this->carl, $make('Alice Able', Role::Employee), 'Dentist site');
        $this->work($this->alpha, $this->owner, $this->cara, $make('Bob Baker', Role::Employee), 'Gym newsletter');
        $this->work($beta, $betaOwner, $betaOwner, $make('Zed Zero', Role::Employee), 'Secret launch');
    }

    // ---- switches -------------------------------------------------------------------------------------

    public function test_it_is_off_until_its_own_switch_is_on(): void
    {
        config(['ai.chat.enabled' => false]);
        $this->script();

        $this->actingAs($this->owner)->getJson('/api/assistant/chat/ai')->assertJsonPath('talk', false)->assertJsonPath('available', true);
        $this->talk($this->owner, 'how are we doing')->assertNotFound();
        config(['ai.chat.enabled' => true, 'ai.agencies' => '999']);
        $this->actingAs($this->owner)->getJson('/api/assistant/chat/ai')->assertJsonPath('talk', false);
    }

    public function test_only_agency_owners_and_clients_may_talk(): void
    {
        $this->postJson('/api/assistant/talk', ['message' => 'hi'])->assertUnauthorized();
        foreach ([Role::Admin, Role::Employee] as $role) {
            // Administrators and employees get it only when the staff switch is on (see StaffAiChatTest): off, it is not there.
            $this->talk(User::factory()->create(['role' => $role]), 'banana')->assertNotFound();
        }
        // Other roles never reach it.
        $this->talk(User::factory()->create(['role' => Role::TeamLead]), 'banana')->assertForbidden();
    }

    public function test_what_the_rules_answer_exactly_costs_nothing(): void
    {
        $model = $this->script();
        foreach (['Hello', 'ALPH-1', 'What needs me today?'] as $message) {
            $this->talk($this->owner, $message)->assertOk()->assertJsonPath('ai', false);
        }

        $this->assertSame([], $model->seen);
        $this->assertSame(0, AiUsage::query()->count());
    }

    // ---- smart fill -----------------------------------------------------------------------------------

    public function test_one_sentence_fills_a_ticket_with_one_request_and_creates_nothing(): void
    {
        $model = $this->script($this->use('fill_form', ['form' => 'ticket', 'project' => 'dentist', 'title' => 'Fix booking reminders', 'description' => 'Texts are not sent.', 'hours' => 1.5, 'priority' => 'high']));

        $this->talk($this->owner, 'booking reminders broke on the dentist site, urgent-ish, about 90 minutes')->assertOk()
            ->assertJsonPath('flow.key', 'ticket')->assertJsonPath('reply', Conversation::FILLED)->assertJsonPath('ai', true)
            ->assertJsonPath('flow.prefill', ['project' => (string) $this->dentist->id, 'title' => 'Fix booking reminders', 'description' => 'Texts are not sent.', 'hours' => 1.5, 'priority' => 'high'])
            ->assertJsonPath('usage.used', 1);

        $this->assertCount(1, $model->seen);
        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame('chat_talk', AiUsage::query()->sole()->purpose);
    }

    public function test_a_project_is_filled_with_only_values_the_form_accepts(): void
    {
        $this->script($this->use('fill_form', [
            'form' => 'project', 'description' => 'Manage new leads by email', 'service' => 'campaign', 'title' => 'Lead emails', 'employee' => 'Alice', 'priority' => 'sky-high',
            'details' => [['field' => 'campaign_type', 'value' => 'email'], ['field' => 'launch', 'value' => 'whenever'], ['field' => 'made_up', 'value' => 'x']],
        ]));

        $prefill = $this->talk($this->owner, 'email campaign to manage leads with Alice')->assertOk()->json('flow.prefill');

        $this->assertSame(['description', 'service', 'title', 'assignment', 'detail:campaign_type'], array_keys($prefill));
        $this->assertSame((string) $this->alice->id, $prefill['assignment']);
        $this->assertSame('email', $prefill['detail:campaign_type']);
    }

    public function test_choices_given_in_the_words_people_see_are_understood(): void
    {
        $this->script($this->use('fill_form', ['form' => 'request', 'request_type' => 'employee', 'role' => 'automation specialist', 'hours_per_week' => 20, 'duration_weeks' => 8]));
        $this->talk($this->owner, 'we need an automation specialist 20 hours a week for 8 weeks')
            ->assertJsonPath('flow.prefill', ['type' => 'employee', 'role' => 'automation_specialist', 'hours_per_week' => 20, 'duration_weeks' => 8]);

        $this->script($this->use('fill_form', [
            'form' => 'project', 'service' => 'Email / SMS campaign', 'description' => 'Leads', 'details' => [['field' => 'campaign_type', 'value' => 'Email']],
        ]));
        $prefill = $this->talk($this->owner, 'an email campaign for leads')->json('flow.prefill');
        $this->assertSame(['campaign', 'email'], [$prefill['service'], $prefill['detail:campaign_type']]);
    }

    public function test_the_model_is_told_to_fill_first_and_how_to_choose(): void
    {
        $model = $this->script($this->say('Sure.'));

        $this->talk($this->owner, 'hello there friend');

        $this->assertStringContainsString('call fill_form at once', $model->seen[0]['instructions']);
        $form = collect($model->seen[0]['tools'])->firstWhere('name', 'fill_form')['description'];
        $this->assertStringContainsString('employee when they want another person', $form);
        $this->assertStringContainsString('automation_specialist = Automation specialist', $form);
    }

    public function test_only_this_persons_projects_and_employees_can_be_chosen(): void
    {
        foreach ([[$this->owner, 'Secret launch'], [$this->cara, 'Dentist site']] as [$user, $project]) {
            $this->script($this->use('fill_form', ['form' => 'ticket', 'project' => $project, 'title' => 'x']));
            $this->assertArrayNotHasKey('project', $this->talk($user, 'new ticket please for that')->json('flow.prefill'), $project);
        }
        $this->script($this->use('fill_form', ['form' => 'project', 'employee' => 'Zed Zero', 'title' => 'x']));
        $this->assertArrayNotHasKey('assignment', $this->talk($this->owner, 'new project with Zed')->json('flow.prefill'));
    }

    public function test_a_client_cannot_be_given_the_owners_request_form(): void
    {
        $model = $this->script($this->use('fill_form', ['form' => 'request', 'request_type' => 'renewal']), $this->say('I cannot do that.'));

        $this->talk($this->carl, 'renew the contract for me')->assertOk()->assertJsonPath('flow', null)->assertJsonPath('reply', 'I cannot do that.');

        $this->assertNotContains('request', collect($model->seen[0]['tools'])->firstWhere('name', 'fill_form')['inputSchema']['properties']['form']['enum']);
        $this->assertTrue($model->seen[1]['messages'][2]['content'][0]['isError']);
    }

    public function test_an_open_form_is_described_so_it_can_be_corrected(): void
    {
        $model = $this->script($this->use('fill_form', ['form' => 'ticket', 'priority' => 'urgent']));

        $this->talk($this->owner, 'make it urgent', ['draft' => ['form' => 'ticket', 'filled' => ['Title' => 'Fix reminders']]])->assertJsonPath('flow.prefill', ['priority' => 'urgent']);

        $this->assertStringContainsString('[Form open: ticket. Filled so far: {"Title":"Fix reminders"}] make it urgent', $model->seen[0]['messages'][0]['content']);
    }

    // ---- questions ------------------------------------------------------------------------------------

    public function test_a_question_is_looked_up_as_the_person_and_answered_in_words(): void
    {
        $model = $this->script($this->use('look_up', ['question' => 'client_my_projects']), $this->say('You have one open project.'));

        $response = $this->talk($this->carl, 'how is my work coming along')->assertOk()
            ->assertJsonPath('reply', 'You have one open project.')->assertJsonPath('answers.0.question_key', 'client_my_projects');

        $sent = $model->seen[1]['messages'][2]['content'][0]['content'];
        $this->assertStringContainsString('Dentist site', $sent);
        $this->assertStringNotContainsString('Gym newsletter', $sent);
        $this->assertStringNotContainsString('href', $sent);
        $this->assertStringContainsString('/agency/projects/', json_encode($response->json('answers'), JSON_UNESCAPED_SLASHES));
        $this->assertSame(1, AiUsage::query()->count());
    }

    public function test_another_roles_question_or_a_foreign_ticket_gives_nothing(): void
    {
        $model = $this->script(
            new ModelTurn('', [
                ['id' => 'a', 'name' => 'look_up', 'input' => ['question' => 'admin_platform_overview']],
                ['id' => 'b', 'name' => 'find_ticket', 'input' => ['reference' => 'BETA-1']],
                ['id' => 'c', 'name' => 'delete_everything', 'input' => []],
            ], []),
            $this->say('I do not know.'),
        );

        $this->talk($this->owner, 'tell me about the other agency')->assertOk();

        $results = $model->seen[1]['messages'][2]['content'];
        $this->assertSame(['That is not available.', 'That is not available.'], [$results[0]['content'], $results[2]['content']]);
        $this->assertStringContainsString('could not find ticket BETA-1', $results[1]['content']);
        $this->assertStringNotContainsString('Secret launch', json_encode($results));
    }

    public function test_the_rounds_are_capped(): void
    {
        $again = $this->use('look_up', ['question' => 'owner_today']);
        $model = $this->script($again, $again, $again, $again, $again);

        $this->talk($this->owner, 'keep looking')->assertOk();

        $this->assertCount(3, $model->seen);
    }

    public function test_the_model_is_told_the_rules_and_sent_a_short_history(): void
    {
        config(['ai.chat.history' => 3]);
        $model = $this->script($this->say('Sure.'));
        $history = [
            ['role' => 'user', 'text' => 'too old'], ['role' => 'user', 'text' => 'my password: Hunter2hunter2'],
            ['role' => 'user', 'text' => 'show projects'], ['role' => 'assistant', 'text' => 'Here they are.'],
        ];

        $this->talk($this->owner, 'and now?', ['history' => $history])->assertOk();

        $this->assertSame([
            ['role' => 'user', 'content' => 'show projects'], ['role' => 'assistant', 'content' => 'Here they are.'], ['role' => 'user', 'content' => 'and now?'],
        ], $model->seen[0]['messages']);
        $this->assertStringContainsString('cannot change, assign, approve', $model->seen[0]['instructions']);
        $this->assertStringContainsString('agency owner', $model->seen[0]['instructions']);
    }

    // ---- safety and limits ----------------------------------------------------------------------------

    public function test_a_password_is_never_sent(): void
    {
        $model = $this->script();

        $this->talk($this->owner, 'the login is password: Hunter2hunter2')->assertStatus(422)->assertJsonValidationErrors('message');

        $this->assertSame([], $model->seen);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_a_looked_up_secret_stays_here(): void
    {
        DB::table('work_items')->where('id', $this->dentist->id)->update(['title' => 'password: Hunter2hunter2']);
        $model = $this->script($this->use('look_up', ['question' => 'client_my_projects']), $this->say('See below.'));

        $this->talk($this->carl, 'my work?')->assertOk()->assertJsonPath('answers.0.question_key', 'client_my_projects');

        $this->assertStringNotContainsString('Hunter2', json_encode($model->seen[1]['messages']));
    }

    public function test_past_the_limit_the_rules_answer_instead(): void
    {
        config(['ai.agency_daily_limit' => 1]);
        $model = $this->script($this->say('One.'), $this->say('Two.'));

        $this->talk($this->owner, 'first thing');
        $this->talk($this->owner, 'show overdue tickets')->assertOk()->assertJsonPath('ai', false)
            ->assertJsonPath('notice', 'AI chat has reached its limit for today.')->assertJsonPath('answer.question_key', 'owner_overdue_tickets');

        $this->assertCount(1, $model->seen);
    }

    public function test_a_client_has_a_limit_of_their_own_and_cannot_take_the_uses_kept_for_the_owner(): void
    {
        config(['ai.agency_daily_limit' => 5, 'ai.client_daily_limit' => 3, 'ai.owner_reserve' => 2]);
        $this->script();

        foreach (['first thing', 'second thing', 'third thing'] as $message) {
            $this->talk($this->carl, $message)->assertOk()->assertJsonPath('ai', true);
        }
        // Carl has used his own three.
        $this->talk($this->carl, 'fourth thing')->assertOk()->assertJsonPath('ai', false)->assertJsonPath('notice', 'You have used your share of AI chat for today.');
        // Three of the agency's five are gone and two are the owner's, so Cara has none.
        $this->talk($this->cara, 'first thing')->assertOk()->assertJsonPath('ai', false)->assertJsonPath('notice', 'AI chat has reached its limit for today.');
        $this->actingAs($this->cara)->getJson('/api/assistant/chat/ai')->assertJsonPath('usage.left', 0);
        // The owner still has the kept uses.
        $this->actingAs($this->owner)->getJson('/api/assistant/chat/ai')->assertJsonPath('usage.left', 2);
        $this->talk($this->owner, 'first thing')->assertOk()->assertJsonPath('ai', true);
        $this->talk($this->owner, 'second thing')->assertOk()->assertJsonPath('ai', true);
        $this->talk($this->owner, 'third thing')->assertOk()->assertJsonPath('ai', false);
    }

    public function test_the_open_form_is_sent_short_and_without_its_empty_fields(): void
    {
        $model = $this->script();

        $this->talk($this->owner, 'make it clearer', ['draft' => ['form' => 'ticket', 'filled' => ['title' => 'Booking fix', 'description' => str_repeat('a', 4000), 'notes' => '   ']]])->assertOk();

        $sent = (string) end($model->seen[0]['messages'])['content'];
        $this->assertStringContainsString('Booking fix', $sent);
        $this->assertStringContainsString(str_repeat('a', 500), $sent);
        $this->assertStringNotContainsString(str_repeat('a', 501), $sent);
        $this->assertStringNotContainsString('notes', $sent);
    }

    public function test_when_claude_fails_the_rules_answer_instead_and_the_use_is_counted(): void
    {
        $this->script(new RuntimeException('down'));

        $this->talk($this->owner, 'create a ticket')->assertOk()->assertJsonPath('ai', false)->assertJsonPath('notice', 'Claude could not be reached.')->assertJsonPath('flow.key', 'ticket');

        $this->assertSame('failed', AiUsage::query()->sole()->status);
        $this->assertGreaterThan(0, AiUsage::query()->sole()->cost_usd);
    }

    public function test_the_real_request_carries_the_tools_and_the_results_back(): void
    {
        $history = [];
        $reply = fn (array $content, string $stop): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => $stop, 'stop_sequence' => null,
            'content' => $content, 'usage' => ['input_tokens' => 1000, 'output_tokens' => 50],
        ]));
        $stack = HandlerStack::create(new MockHandler([
            $reply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'look_up', 'input' => ['question' => 'owner_today']]], 'tool_use'),
            $reply([['type' => 'text', 'text' => 'All clear.']], 'end_turn'),
        ]));
        $stack->push(Middleware::history($history));
        $this->app->instance(ChatModel::class, new ClaudeChatModel(new ClaudeRequest(new Guzzle(['handler' => $stack]))));

        $this->talk($this->owner, 'anything for me?')->assertOk()->assertJsonPath('reply', 'All clear.');

        [$first, $second] = array_map(fn (array $sent): array => json_decode((string) $sent['request']->getBody(), true), $history);
        $this->assertSame(['look_up', 'find_ticket', 'how_to', 'fill_form'], array_column($first['tools'], 'name'));
        $this->assertSame('object', $first['tools'][0]['input_schema']['type']);
        $this->assertSame([700, ['type' => 'disabled']], [$first['max_tokens'], $first['thinking']]);
        $this->assertSame('tool_use', $second['messages'][1]['content'][0]['type']);
        $this->assertSame(['tool_result', 'toolu_1'], [$second['messages'][2]['content'][0]['type'], $second['messages'][2]['content'][0]['tool_use_id']]);
        $usage = AiUsage::query()->sole();
        $this->assertSame([2000, 100], [$usage->input_tokens, $usage->output_tokens]);
        $this->assertEqualsWithDelta((2000 * 0.10 + 100 * 0.50) / 1_000_000, $usage->cost_usd, 1e-8);
    }

    // ---- helpers --------------------------------------------------------------------------------------

    private function talk(User $user, string $message, array $extra = [])
    {
        return $this->actingAs($user)->postJson('/api/assistant/talk', ['message' => $message] + $extra);
    }

    private function say(string $text): ModelTurn
    {
        return new ModelTurn($text);
    }

    /** @param  array<string, mixed>  $input */
    private function use(string $name, array $input): ModelTurn
    {
        return new ModelTurn('', [['id' => 'toolu_'.$name, 'name' => $name, 'input' => $input]], []);
    }

    /** A model that plays these turns in order and remembers what it was given. */
    private function script(ModelTurn|RuntimeException ...$turns): object
    {
        $model = new class($turns) implements ChatModel
        {
            /** @var list<array<string, mixed>> */
            public array $seen = [];

            public function __construct(private array $turns) {}

            public function ready(): bool
            {
                return true;
            }

            public function next(string $instructions, array $messages, array $tools): ModelTurn
            {
                $this->seen[] = compact('instructions', 'messages', 'tools');
                $turn = array_shift($this->turns) ?? new ModelTurn('Done.');

                return $turn instanceof RuntimeException ? throw $turn : $turn;
            }
        };
        $this->app->instance(ChatModel::class, $model);

        return $model;
    }

    /** @return array{0: EmployeeAssignment, 1: WorkItem} */
    private function work(Agency $agency, User $holder, User $client, User $employee, string $title): array
    {
        $assignment = EmployeeAssignment::create(['holder_id' => $holder->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);
        $project = WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $client->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id, 'title' => $title,
            'description' => 'x', 'estimated_hours' => 10, 'start_date' => now()->toDateString(), 'due_date' => now()->addDays(14)->toDateString(), 'status' => 'scheduled',
        ]);

        return [$assignment, $project];
    }
}
