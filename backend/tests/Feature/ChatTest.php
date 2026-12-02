<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\DeskSetting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ai\ClaudeQuestionMatcher;
use App\Services\Ai\ClaudeRequest;
use App\Services\Ai\QuestionHelp;
use App\Services\Ai\QuestionMatcher;
use App\Services\Ai\WriterReply;
use App\Services\Assistant\Chat;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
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
 * Typed questions in the Ask panel. "Today" is Wednesday 2026-03-04.
 *
 *   Agency Alpha: owner, clients Carl (project "Website", employee Eve One) and Cara (project "Landing page", Eli Two)
 *   ALPH-1 (Website, in progress, due 03-02: late), ALPH-2 (Landing page, blocked), ALPH-1001 support, waiting on the agency
 *   Agency Beta: BETA-1
 */
class ChatTest extends TestCase
{
    use RefreshDatabase;

    private Agency $alpha;

    private User $owner;

    private User $carl;

    private User $cara;

    private User $eve;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-04 10:00:00');
        CarbonImmutable::setTestNow('2026-03-04 10:00:00');
        config(['ai.enabled' => false, 'ai.driver' => 'none', 'ai.agencies' => '', 'ai.api_key' => null]);

        $this->alpha = Agency::create(['name' => 'Alpha', 'ticket_prefix' => 'ALPH']);
        $beta = Agency::create(['name' => 'Beta', 'ticket_prefix' => 'BETA']);
        $make = fn (string $name, Role $role, ?Agency $agency = null) => User::factory()->create(['name' => $name, 'role' => $role, 'agency_id' => $agency?->id]);
        $this->owner = $make('Olive Owner', Role::AgencyOwner, $this->alpha);
        $this->carl = $make('Carl One', Role::AgencyClient, $this->alpha);
        $this->cara = $make('Cara Two', Role::AgencyClient, $this->alpha);
        $this->eve = $make('Eve One', Role::Employee);
        $eli = $make('Eli Two', Role::Employee);
        $betaClient = $make('Bea Client', Role::AgencyClient, $beta);

        foreach ([$this->eve, $eli] as $employee) {
            DB::table('employee_assignments')->insert([
                'holder_id' => $this->owner->id, 'agency_id' => $this->alpha->id, 'employee_id' => $employee->id, 'status' => 'active',
                'active_employee_id' => $employee->id, 'started_at' => '2026-03-01 00:00:00', 'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00',
            ]);
        }
        $website = $this->project($this->alpha, $this->carl, $this->eve, 'Website');
        $landing = $this->project($this->alpha, $this->cara, $eli, 'Landing page');
        $other = $this->project($beta, $betaClient, $this->eve, 'Beta app');
        $this->ticket($website, $this->alpha, 1, 'Fix header', 'in_progress', '2026-03-02');
        $this->ticket($landing, $this->alpha, 2, 'Connect form', 'blocked', '2026-03-20');
        $this->ticket($other, $beta, 1, 'Beta secret plan', 'todo', '2026-03-01');
        Ticket::query()->forceCreate([
            'agency_id' => $this->alpha->id, 'created_by' => $this->carl->id, 'number' => 1001, 'ref' => 'ALPH-1001', 'title' => 'Email not arriving', 'description' => 'x',
            'priority' => 'normal', 'status' => 'waiting_agency', 'waiting_since' => '2026-03-03 09:00:00', 'waiting_reason' => 'Send us the address', 'type' => 'technical_support', 'kind' => 'support',
            'assigned_to_id' => $this->eve->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---- who may type ---------------------------------------------------------------------------------

    public function test_only_agency_owners_clients_and_admins_can_type_a_question(): void
    {
        $this->postJson('/api/assistant/chat', ['message' => 'today'])->assertUnauthorized();
        $this->actingAs($this->owner)->getJson('/api/assistant/questions')->assertJsonPath('chat', true);
        $this->actingAs($this->carl)->getJson('/api/assistant/questions')->assertJsonPath('chat', true);
        // Administrators and employees may type too: by rules, and by the AI only where the staff switch is on (see StaffAiChatTest).
        foreach ([Role::Admin, Role::Employee] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->getJson('/api/assistant/questions')->assertJsonPath('chat', true);
            $this->actingAs($user)->postJson('/api/assistant/chat', ['message' => 'today'])->assertOk();
            $this->actingAs($user)->postJson('/api/assistant/chat/ai', ['message' => 'today'])->assertNotFound();
            $this->actingAs($user)->postJson('/api/assistant/talk', ['message' => 'today', 'history' => [], 'form' => null])->assertNotFound();
        }
        $this->alpha->update(['status' => 'suspended']);
        $this->actingAs($this->owner->fresh())->postJson('/api/assistant/chat', ['message' => 'today'])->assertForbidden();
    }

    public function test_a_message_is_required_and_kept_short(): void
    {
        $this->actingAs($this->owner)->postJson('/api/assistant/chat', [])->assertStatus(422);
        $this->actingAs($this->owner)->postJson('/api/assistant/chat', ['message' => str_repeat('a', 301)])->assertStatus(422);
    }

    // ---- employees: their own work, by rules only -------------------------------------------------------

    public function test_employee_wording_reaches_the_right_question(): void
    {
        $expected = [
            'What should I work on today?' => 'employee_today',
            'what is my week like' => 'employee_my_week',
            'show my open tickets' => 'employee_open_tickets',
            'how much time have I logged' => 'employee_logged_time',
            'anything blocked or overdue?' => 'employee_attention',
            'which tickets wait on the client' => 'employee_waiting',
            'what deadlines are coming' => 'employee_deadlines',
        ];
        foreach ($expected as $message => $key) {
            $this->assertSame($key, $this->say($this->eve, $message)['answer']['question_key'] ?? null, $message);
        }
        foreach (app(Chat::class)->choices($this->eve) as $key => $label) {
            $this->assertSame($key, $this->say($this->eve, $label)['answer']['question_key'] ?? null, $label);
        }
    }

    public function test_an_employee_is_greeted_and_refused_changes_in_their_own_words(): void
    {
        $hello = $this->say($this->eve, 'hello');
        $this->assertSame(Chat::EMPLOYEE_GREETING, $hello['reply']);
        $this->assertSame(['employee_today', 'employee_attention', 'employee_deadlines', 'employee_waiting'], array_column($hello['suggestions'], 'key'));

        foreach (['delete ALPH-1', 'approve the ticket', 'close it'] as $message) {
            $result = $this->say($this->eve, $message);
            $this->assertSame([Chat::EMPLOYEE_READ_ONLY, null], [$result['reply'], $result['flow']], $message);
        }
        // Nothing for creating work: that is the agency's side.
        $this->assertNull($this->say($this->eve, 'create a new ticket')['flow']);
        $this->assertFalse($this->say($this->eve, 'create a new ticket')['understood']);
    }

    public function test_employee_answers_cover_only_their_own_tickets(): void
    {
        $website = (int) DB::table('work_items')->where('title', 'Website')->value('id');
        $this->ticket($website, $this->alpha, 3, 'Add footer', 'todo', '2026-03-06');
        $this->ticket($website, $this->alpha, 4, 'Wait for copy', 'waiting_on_client', '2026-03-25');
        Ticket::query()->where('number', 3)->where('agency_id', $this->alpha->id)->first()->allocations()->create(['work_date' => '2026-03-04', 'hours' => 3]);

        $titles = fn (array $answer): string => json_encode(array_column(array_merge(...array_column($answer['blocks'], 'items')), 'title'));

        $attention = $this->say($this->eve, 'what needs my attention')['answer'];
        $this->assertStringContainsString('Fix header', $titles($attention));        // overdue, mine
        $this->assertStringContainsString('Beta secret plan', $titles($attention));  // overdue, mine (another agency's project is still my work)
        $this->assertStringNotContainsString('Connect form', $titles($attention));   // Eli's blocked ticket

        $today = $this->say($this->eve, 'what should I work on today')['answer'];
        $this->assertStringContainsString('Add footer', $titles($today));
        $this->assertStringContainsString('3 h planned', json_encode(array_column(array_merge(...array_column($today['blocks'], 'items')), 'meta')));

        $deadlines = $this->say($this->eve, 'what is due in the next 7 days')['answer'];
        $this->assertStringContainsString('Add footer', $titles($deadlines));
        $this->assertStringNotContainsString('Wait for copy', $titles($deadlines));

        $waiting = $this->say($this->eve, 'what is waiting on the client')['answer'];
        $this->assertStringContainsString('Wait for copy', $titles($waiting));

        // The other employee sees none of this.
        $eli = User::query()->where('name', 'Eli Two')->first();
        $this->assertStringNotContainsString('Add footer', $titles($this->say($eli, 'what should I work on today')['answer']));
        $this->assertSame('Nothing is waiting on the client.', $this->say($eli, 'what is waiting on the client')['answer']['empty_message']);
    }

    public function test_an_employee_opens_only_tickets_on_their_own_projects(): void
    {
        $mine = $this->say($this->eve, 'ALPH-1')['answer'];
        $this->assertSame('ALPH-1 · Fix header', $mine['title']);
        $this->assertSame('Agency', $mine['blocks'][0]['items'][1]['label']);
        $this->assertSame('/tickets/ALPH-1', $mine['blocks'][1]['items'][0]['href']);

        // Another employee's ticket, a support ticket and a made-up one all read the same.
        foreach (['ALPH-2', 'ALPH-1001', 'ZZZ-9'] as $reference) {
            $answer = $this->say($this->eve, $reference)['answer'];
            $this->assertSame([], $answer['blocks'], $reference);
            $this->assertStringContainsString('could not find', $answer['empty_message'], $reference);
        }
        // The owner still sees the employee, not the agency.
        $this->assertSame('Employee', $this->say($this->owner, 'ALPH-1')['answer']['blocks'][0]['items'][1]['label']);
    }

    public function test_employees_get_their_own_how_to_answers_and_not_the_agency_ones(): void
    {
        $timer = $this->say($this->eve, 'how do I start a timer')['answer'];
        $this->assertSame('help_emp_timer', $timer['question_key']);
        $this->assertSame('help_emp_review', $this->say($this->eve, 'how do I send work for review')['answer']['question_key']);
        $this->assertSame('help_password', $this->say($this->eve, 'how do I change my password')['answer']['question_key']);

        // "How to create a ticket" is written for agencies: an employee is not given it.
        $agencyOnly = $this->say($this->eve, 'how do I create a ticket');
        $this->assertFalse($agencyOnly['understood']);
        $this->assertNull($agencyOnly['answer']);
        // And an owner never gets the employee how-to.
        $this->assertNotSame('help_emp_timer', $this->say($this->owner, 'how do I start a timer')['answer']['question_key'] ?? null);
    }

    public function test_the_employee_assistant_has_its_own_name_and_no_create_actions(): void
    {
        $bot = $this->bot($this->eve);

        $this->assertSame('Work assistant', $bot['name']);
        $this->assertSame([], $bot['actions']);
        $this->assertNull($bot['agency']);
    }
    // ---- rules ----------------------------------------------------------------------------------------

    public function test_owner_wording_reaches_the_right_question(): void
    {
        $expected = [
            'What needs me today?' => 'owner_today',
            'show me overdue tickets' => 'owner_overdue_tickets',
            'Which projects are late?' => 'owner_overdue_projects',
            'anything stuck?' => 'owner_blocked_tickets',
            'which tickets are waiting on a client' => 'owner_waiting_on_client',
            'How busy are my employees?' => 'owner_employee_capacity',
            'who is free this week' => 'owner_employee_capacity',
            'How much work does each client have?' => 'owner_client_workload',
            'how is my agency doing' => 'owner_agency_overview',
            'how many hours are left' => 'owner_contract',
            'when does our contract end' => 'owner_contract',
            'show my account' => 'my_account',
            'who is busy today' => 'owner_employee_capacity',
        ];
        foreach ($expected as $message => $key) {
            $this->assertSame($key, $this->say($this->owner, $message)['answer']['question_key'] ?? null, $message);
        }
    }

    public function test_client_wording_reaches_the_right_question(): void
    {
        $expected = [
            'What needs me today?' => 'client_today',
            'any overdue work?' => 'client_overdue_tickets',
            'What is the status of my projects?' => 'client_my_projects',
            'do you need my input' => 'client_needs_my_input',
            'what deadlines are coming' => 'client_upcoming_deadlines',
            'how busy are my employees' => 'client_my_specialists',
            'what was finished recently' => 'client_recently_done',
            'what are you working on right now' => 'client_in_progress',
        ];
        foreach ($expected as $message => $key) {
            $this->assertSame($key, $this->say($this->carl, $message)['answer']['question_key'] ?? null, $message);
        }
    }

    public function test_every_preset_question_label_is_understood_when_typed(): void
    {
        foreach ([$this->owner, $this->carl] as $user) {
            foreach (app(Chat::class)->choices($user) as $key => $label) {
                $this->assertSame($key, $this->say($user, $label)['answer']['question_key'] ?? null, $label);
            }
        }
    }

    public function test_overdue_alone_offers_both_choices_to_an_owner(): void
    {
        $result = $this->say($this->owner, 'what is overdue');

        $this->assertFalse($result['understood']);
        $this->assertNull($result['answer']);
        $this->assertSame(Chat::WHICH, $result['reply']);
        $this->assertEqualsCanonicalizing(['owner_overdue_tickets', 'owner_overdue_projects'], array_column($result['suggestions'], 'key'));
    }

    public function test_an_employee_name_narrows_the_capacity_answer(): void
    {
        foreach (['How busy is Eve?', 'eli two'] as $message) {
            $answer = $this->say($this->owner, $message)['answer'];
            $this->assertSame('owner_employee_capacity', $answer['question_key'], $message);
            $this->assertCount(1, $answer['blocks'][0]['items'], $message);
        }
    }

    public function test_greetings_actions_and_nonsense_are_answered_in_words(): void
    {
        $hello = $this->say($this->owner, 'Hello');
        $this->assertSame([Chat::GREETING, true], [$hello['reply'], $hello['understood']]);
        $this->assertNotEmpty($hello['suggestions']);

        foreach (['Please can you assign ALPH-1 to Eli', 'delete my project', 'approve ALPH-1', 'cancel the new ticket'] as $message) {
            $result = $this->say($this->owner, $message);
            $this->assertSame([Chat::READ_ONLY, null], [$result['reply'], $result['flow']], $message);
        }
        $unknown = $this->say($this->owner, 'banana weather');
        $this->assertSame([Chat::UNKNOWN, false], [$unknown['reply'], $unknown['understood']]);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_asking_changes_nothing(): void
    {
        $before = Ticket::query()->orderBy('id')->get()->toArray();
        foreach (['today', 'close ALPH-1', 'ALPH-1', 'overdue tickets'] as $message) {
            $this->say($this->owner, $message);
        }

        $this->assertSame($before, Ticket::query()->orderBy('id')->get()->toArray());
    }

    // ---- creating and how-to --------------------------------------------------------------------------

    public function test_asking_to_create_something_starts_the_right_flow_and_creates_nothing(): void
    {
        $expected = [
            'create a ticket' => 'ticket',
            'Please can you make a new ticket' => 'ticket',
            'I want to start a new project' => 'project',
            'my website is down' => 'support',
            'I need help' => 'support',
            'open a support ticket' => 'support',
            'we need more hours' => 'request',
            'request an employee' => 'request',
            'renew my contract' => 'request',
        ];
        $before = [Ticket::query()->count(), DB::table('work_items')->count()];
        foreach ($expected as $message => $flow) {
            $result = $this->say($this->owner, $message);
            $this->assertSame($flow, $result['flow']['key'] ?? null, $message);
            $this->assertSame([Chat::STARTING, null], [$result['reply'], $result['answer']], $message);
        }
        $this->assertSame($before, [Ticket::query()->count(), DB::table('work_items')->count()]);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_what_the_ticket_is_about_is_carried_into_the_flow(): void
    {
        $this->assertSame(['title' => 'The booking form'], $this->say($this->carl, 'create a ticket for the booking form.')['flow']['prefill']);
        $this->assertSame([], $this->say($this->carl, 'create a ticket')['flow']['prefill']);
    }

    public function test_a_client_is_not_offered_what_only_the_owner_may_do(): void
    {
        $this->assertNull($this->say($this->carl, 'request an employee')['flow']);
        $this->assertSame(['ticket', 'project', 'support'], array_column($this->bot($this->carl)['actions'], 'key'));
        $this->assertSame(['ticket', 'project', 'support', 'request'], array_column($this->bot($this->owner)['actions'], 'key'));
        $this->assertNull($this->say($this->carl, 'how do I add a client')['answer']['question_key'] ?? null);
    }

    public function test_how_to_questions_are_answered_for_free_with_an_offer_to_start(): void
    {
        $expected = [
            'How do I create a ticket?' => ['help_ticket', 'ticket'],
            'how can I start a project' => ['help_project', 'project'],
            'what are your support hours' => ['help_hours', 'support'],
            'what do the priorities mean' => ['help_priority', null],
            'I forgot my password' => ['help_password', null],
        ];
        foreach ($expected as $message => [$topic, $flow]) {
            $result = $this->say($this->owner, $message);
            $this->assertSame($topic, $result['answer']['question_key'] ?? null, $message);
            $this->assertSame($flow, $result['flow']['key'] ?? null, $message);
        }
        $this->assertStringContainsString('Mon to Sat, 10:00 to 17:00 (Asia/Karachi)', json_encode($this->say($this->owner, 'support hours')['answer'], JSON_UNESCAPED_SLASHES));
    }

    public function test_the_bot_says_who_it_is_and_whether_support_is_working(): void
    {
        // Wednesday 10:00 UTC is 15:00 in Karachi.
        $bot = $this->bot($this->owner);
        $this->assertSame(['Alpha assistant', true, null], [$bot['name'], $bot['support']['open'], $bot['agency']]);
        $this->assertNotEmpty($bot['cannot']);

        Carbon::setTestNow('2026-03-04 20:00:00');
        CarbonImmutable::setTestNow('2026-03-04 20:00:00');
        $closed = $this->bot($this->owner)['support'];
        $this->assertFalse($closed['open']);
        $this->assertStringContainsString('Back Thu 5 Mar, 10:00', $closed['note']);

        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->getJson('/api/assistant/questions')->assertJsonPath('bot.name', 'Admin assistant');
    }

    public function test_a_client_is_told_about_their_agency_only_when_messages_are_on(): void
    {
        $this->assertNull($this->bot($this->carl)['agency']);
        DeskSetting::query()->create(['agency_id' => $this->alpha->id, 'enabled' => true, 'away_now' => true, 'work_days' => [1], 'work_start' => '09:00', 'work_end' => '17:00', 'timezone' => 'UTC']);

        $this->assertSame(['name' => 'Alpha', 'away' => true], $this->bot($this->carl)['agency']);
    }

    // ---- scope ----------------------------------------------------------------------------------------

    public function test_today_and_ticket_lists_stay_inside_what_the_asker_owns(): void
    {
        $owner = json_encode($this->say($this->owner, 'today')['answer']);
        $this->assertStringContainsString('ALPH-1 ', $owner.' ');
        $this->assertStringContainsString('ALPH-2', $owner);
        $this->assertStringNotContainsString('Beta secret', $owner);

        $cara = json_encode($this->say($this->cara, 'today')['answer']);
        $this->assertStringContainsString('ALPH-2', $cara);
        $this->assertStringNotContainsString('Fix header', $cara);
        $this->assertStringNotContainsString('Email not arriving', $cara);
    }

    public function test_a_ticket_number_shows_that_ticket(): void
    {
        $answer = $this->say($this->owner, 'where is alph-1?')['answer'];
        $stats = collect($answer['blocks'][0]['items'])->pluck('value', 'label');
        $this->assertSame('ALPH-1 · Fix header', $answer['title']);
        $this->assertSame(['In progress', 'Eve One', '2 Mar 2026', 'Website'], [$stats['Status'], $stats['Employee'], $stats['Due'], $stats['Project']]);
        $this->assertSame('/tickets/ALPH-1', $answer['blocks'][1]['items'][0]['href']);

        $support = $this->say($this->owner, 'ALPH-1001')['answer'];
        $this->assertSame('/agency/support/ALPH-1001', $support['blocks'][2]['items'][0]['href']);
        $this->assertStringContainsString('Send us the address', json_encode($support));
        $this->assertStringNotContainsString('Eve One', json_encode($support));
    }

    public function test_a_ticket_that_is_not_theirs_reads_as_not_found(): void
    {
        foreach ([[$this->owner, 'BETA-1'], [$this->owner, 'ALPH-999'], [$this->cara, 'ALPH-1'], [$this->cara, 'ALPH-1001']] as [$user, $reference]) {
            $answer = $this->say($user, $reference)['answer'];
            $this->assertSame([], $answer['blocks'], $reference);
            $this->assertSame("I could not find ticket {$reference} among the tickets you can see.", $answer['empty_message']);
        }
        $this->assertNotSame([], $this->say($this->carl, 'ALPH-1')['answer']['blocks']);
    }

    public function test_contract_answer_without_a_contract(): void
    {
        $this->assertSame('No contract is recorded for your agency.', $this->say($this->owner, 'contract')['answer']['empty_message']);
    }

    // ---- Claude, only on the button -------------------------------------------------------------------

    public function test_the_ai_button_is_hidden_until_the_helper_is_switched_on(): void
    {
        $this->actingAs($this->owner)->getJson('/api/assistant/chat/ai')->assertExactJson(['available' => false, 'talk' => false, 'test_mode' => false, 'usage' => null]);
        $this->actingAs($this->owner)->postJson('/api/assistant/chat/ai', ['message' => 'banana'])->assertNotFound();

        $this->switchOn();
        $this->actingAs($this->owner)->getJson('/api/assistant/chat/ai')->assertJsonPath('available', true)->assertJsonPath('usage.used', 0);
        config(['ai.agencies' => '999']);
        $this->actingAs($this->owner)->getJson('/api/assistant/chat/ai')->assertJsonPath('available', false);
    }

    public function test_one_press_makes_one_call_and_sends_only_the_question_and_the_choices(): void
    {
        $this->switchOn();
        $matcher = $this->matcher('owner_contract');

        $this->askClaude($this->owner, 'kitna time bacha hai')->assertOk()
            ->assertJsonPath('answer.question_key', 'owner_contract')->assertJsonPath('usage.used', 1)->assertJsonPath('reused', false);

        $this->assertCount(1, $matcher->sent);
        $this->assertSame(['question', 'choices'], array_keys($matcher->sent[0]));
        $this->assertSame(app(Chat::class)->intents($this->owner), $matcher->sent[0]['choices']);
        $this->assertStringNotContainsString('Fix header', json_encode($matcher->sent[0]));
        $this->assertStringNotContainsString('Eve One', json_encode($matcher->sent[0]));
        $this->assertSame('chat_question', AiUsage::query()->sole()->purpose);

        // The same question again is answered from the saved reply.
        $this->askClaude($this->owner, 'kitna time bacha hai')->assertJsonPath('reused', true)->assertJsonPath('usage.used', 1);
        $this->assertCount(1, $matcher->sent);
    }

    public function test_a_question_the_rules_understand_costs_nothing_even_from_the_ai_button(): void
    {
        $this->switchOn();
        $matcher = $this->matcher('owner_contract');

        $this->askClaude($this->owner, 'overdue tickets')->assertJsonPath('answer.question_key', 'owner_overdue_tickets')->assertJsonPath('usage.used', 0);
        $this->assertSame([], $matcher->sent);
    }

    public function test_claude_cannot_reach_another_roles_question(): void
    {
        $this->switchOn();
        $this->matcher('admin_platform_overview');

        $this->askClaude($this->owner, 'banana')->assertOk()->assertJsonPath('answer', null)->assertJsonPath('reply', QuestionHelp::UNCLEAR);
    }

    public function test_claude_can_start_a_flow_or_pick_a_how_to_but_only_one_this_person_has(): void
    {
        $this->switchOn();
        $this->matcher('flow_ticket');
        $this->askClaude($this->owner, 'ek naya kaam banana hai')->assertJsonPath('flow.key', 'ticket')->assertJsonPath('answer', null);

        $this->matcher('flow_request');
        $this->askClaude($this->carl, 'banana')->assertJsonPath('flow', null)->assertJsonPath('reply', QuestionHelp::UNCLEAR);
    }

    public function test_a_password_is_never_sent(): void
    {
        $this->switchOn();
        $matcher = $this->matcher('owner_today');

        $this->askClaude($this->owner, 'banana password: Hunter2hunter2')->assertStatus(422)->assertJsonValidationErrors('message');
        $this->assertSame([], $matcher->sent);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_the_daily_limit_is_shared_and_enforced(): void
    {
        $this->switchOn();
        config(['ai.agency_daily_limit' => 1]);
        $matcher = $this->matcher(null);

        $this->askClaude($this->owner, 'banana one')->assertJsonPath('usage.left', 0);
        $this->askClaude($this->owner, 'banana two')->assertOk()->assertJsonPath('answer', null)->assertJsonPath('usage.used', 1);
        $this->assertCount(1, $matcher->sent);
    }

    public function test_a_failure_is_counted_and_said_plainly(): void
    {
        $this->switchOn();
        $this->app->instance(QuestionMatcher::class, new class implements QuestionMatcher
        {
            public function ready(): bool
            {
                return true;
            }

            public function match(array $request): WriterReply
            {
                throw new RuntimeException('down');
            }
        });

        $this->askClaude($this->owner, 'banana')->assertOk()->assertJsonPath('reply', QuestionHelp::FAILED)->assertJsonPath('usage.used', 1);
        $this->assertSame('failed', AiUsage::query()->sole()->status);
    }

    public function test_the_claude_request_is_small_and_closed(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'claude', 'ai.agencies' => '*', 'ai.api_key' => 'test-key-not-real', 'ai.model' => 'claude-haiku-5-5']);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'content' => [['type' => 'text', 'text' => '{"question":"owner_contract"}']],
            'usage' => ['input_tokens' => 400, 'output_tokens' => 12],
        ]))]));
        $stack->push(Middleware::history($history));
        $this->app->instance(QuestionMatcher::class, new ClaudeQuestionMatcher(new ClaudeRequest(new Guzzle(['handler' => $stack]))));

        $this->askClaude($this->owner, 'banana')->assertJsonPath('answer.question_key', 'owner_contract');

        $this->assertCount(1, $history);
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame(100, $body['max_tokens']);
        $this->assertSame(['type' => 'disabled'], $body['thinking']);
        $this->assertContains('owner_contract', $body['output_config']['format']['schema']['properties']['question']['anyOf'][0]['enum']);
        $usage = AiUsage::query()->sole();
        $this->assertSame([400, 12], [$usage->input_tokens, $usage->output_tokens]);
        $this->assertEqualsWithDelta((400 * 0.10 + 12 * 0.50) / 1_000_000, $usage->cost_usd, 1e-8);
    }

    // ---- helpers --------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function say(User $user, string $message): array
    {
        return $this->actingAs($user)->postJson('/api/assistant/chat', ['message' => $message])->assertOk()->json();
    }

    /** @return array<string, mixed> */
    private function bot(User $user): array
    {
        return $this->actingAs($user)->getJson('/api/assistant/questions')->assertOk()->json('bot');
    }

    private function askClaude(User $user, string $message)
    {
        return $this->actingAs($user)->postJson('/api/assistant/chat/ai', ['message' => $message]);
    }

    private function switchOn(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => (string) $this->alpha->id]);
    }

    /** A matcher that always picks the same question and remembers what it was sent. */
    private function matcher(?string $key): object
    {
        $matcher = new class($key) implements QuestionMatcher
        {
            /** @var list<array<string, mixed>> */
            public array $sent = [];

            public function __construct(private ?string $key) {}

            public function ready(): bool
            {
                return true;
            }

            public function match(array $request): WriterReply
            {
                $this->sent[] = $request;

                return new WriterReply(['question' => $this->key], 0, 0);
            }
        };
        $this->app->instance(QuestionMatcher::class, $matcher);

        return $matcher;
    }

    private function project(Agency $agency, User $client, User $employee, string $title): int
    {
        return DB::table('work_items')->insertGetId([
            'agency_id' => $agency->id, 'client_id' => $client->id, 'employee_id' => $employee->id, 'title' => $title, 'description' => 'x',
            'estimated_hours' => 20, 'start_date' => '2026-03-02', 'due_date' => '2026-03-30', 'status' => 'in_progress',
            'created_at' => '2026-03-01 09:00:00', 'updated_at' => '2026-03-01 09:00:00',
        ]);
    }

    private function ticket(int $project, Agency $agency, int $number, string $title, string $status, string $due): void
    {
        DB::table('tickets')->insert([
            'agency_id' => $agency->id, 'work_item_id' => $project, 'number' => $number, 'title' => $title, 'description' => 'x', 'estimated_hours' => 2,
            'priority' => 'normal', 'status' => $status, 'position' => $number, 'due_date' => $due, 'created_at' => '2026-03-02 09:00:00', 'updated_at' => '2026-03-02 09:00:00',
        ]);
    }
}
