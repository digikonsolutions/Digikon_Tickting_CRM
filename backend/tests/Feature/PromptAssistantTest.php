<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AiUsage;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\User;
use App\Services\Ai\ClaudePromptWriter;
use App\Services\Ai\PromptWriter;
use App\Services\Ai\WriterReply;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/** The two prompt assistants: who may use them, what is sent, what is refused, and that they never change anything. */
class PromptAssistantTest extends TestCase
{
    use RefreshDatabase;

    /** What the writer was last given. @var array<string, mixed>|null */
    private ?array $sent = null;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config([
            'ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '', 'ai.staff.enabled' => true, 'ai.bot.enabled' => true,
            'ai.daily_call_limit' => 500, 'ai.budget_usd' => 6.0, 'ai.staff.employee_daily_limit' => 3, 'ai.staff.admin_daily_limit' => 20,
        ]);
    }

    private function person(Role $role, string $name = 'Someone'): User
    {
        return User::factory()->create(['role' => $role, 'name' => $name, 'is_active' => true, 'agency_id' => null]);
    }

    /** A writer that answers with this and remembers what it was given. */
    private function answer(array $reply): void
    {
        $this->app->instance(PromptWriter::class, new class($reply, $this->sent) implements PromptWriter
        {
            public function __construct(private array $reply, private ?array &$sent) {}

            public function ready(): bool
            {
                return true;
            }

            public function write(string $instructions, array $request, array $schema): WriterReply
            {
                $this->sent = $request;

                return new WriterReply($this->reply, 800, 200);
            }
        });
    }

    private function describe(User $user, string $prompt)
    {
        return $this->actingAs($user)->postJson('/api/admin/employee-assistant', ['prompt' => $prompt]);
    }

    private function tell(User $user, TeamSpace $space, string $prompt)
    {
        return $this->actingAs($user)->postJson("/api/team/spaces/{$space->id}/assistant", ['prompt' => $prompt]);
    }

    /** @return array{0: User, 1: User, 2: User, 3: TeamSpace} admin, department lead, member and their department */
    private function department(): array
    {
        $admin = $this->person(Role::Admin, 'Ada Admin');
        $lead = $this->person(Role::Employee, 'Lena Lead');
        $member = $this->person(Role::Employee, 'Mira Member');
        $space = TeamSpace::create(['name' => 'Design', 'created_by_id' => $admin->id]);
        $space->members()->sync([$lead->id => ['is_lead' => true], $member->id => ['is_lead' => false]]);
        $space->lists()->create(['name' => 'This week', 'created_by_id' => $admin->id]);

        return [$admin, $lead, $member, $space];
    }

    private function task(TeamSpace $space, User $by, string $title, array $more = []): TeamTask
    {
        return TeamTask::create(['team_list_id' => $space->lists()->first()->id, 'title' => $title, 'created_by_id' => $by->id] + $more);
    }

    private function step(array $values): array
    {
        return $values + [
            'action' => '', 'task_id' => 0, 'list_id' => 0, 'list_name' => '', 'title' => '', 'description' => '', 'assignee_ids' => [], 'remove_assignee_ids' => [],
            'start_date' => '', 'due_date' => '', 'priority' => '', 'estimate_hours' => 0, 'status' => '', 'blocked_reason' => '', 'text' => '', 'checklist' => [],
        ];
    }

    public function test_the_assistants_are_off_unless_switched_on(): void
    {
        config(['ai.bot.enabled' => false]);
        [$admin, , , $space] = $this->department();

        $this->actingAs($admin)->getJson('/api/admin/employee-assistant')->assertOk()->assertJsonPath('available', false);
        $this->actingAs($admin)->getJson('/api/team/assistant')->assertOk()->assertJsonPath('available', false)->assertJsonPath('spaces', []);
        $this->describe($admin, 'Add Sara Khan')->assertNotFound();
        $this->tell($admin, $space, 'create list Next')->assertNotFound();
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_only_an_administrator_reaches_the_employee_assistant(): void
    {
        foreach ([Role::Employee, Role::AgencyOwner, Role::AgencyClient] as $role) {
            $user = $this->person($role);
            $this->actingAs($user)->getJson('/api/admin/employee-assistant')->assertForbidden();
            $this->describe($user, 'Add Sara Khan')->assertForbidden();
        }
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_a_description_becomes_form_values_and_nobody_is_created(): void
    {
        $admin = $this->person(Role::Admin);
        $people = User::query()->count();

        $this->describe($admin, 'Add Sara Khan sara.khan@demo.test, +92 300 1234567, as a UI designer in design, full time, starting 2026-12-14. Skills: Figma, Webflow')
            ->assertOk()
            ->assertJsonPath('fields.name', 'Sara Khan')->assertJsonPath('fields.email', 'sara.khan@demo.test')
            ->assertJsonPath('fields.phone', '+92 300 1234567')->assertJsonPath('fields.department', 'design')
            ->assertJsonPath('fields.employment_type', 'full_time')->assertJsonPath('fields.join_date', '2026-12-14')
            ->assertJsonPath('fields.skills.1.name', 'Webflow')->assertJsonPath('missing', [])->assertJsonPath('test_mode', true)->assertJsonPath('usage.used', 1);

        $this->assertSame($people, User::query()->count());
        $usage = AiUsage::query()->sole();
        $this->assertSame('bot_employee', $usage->purpose);
        $this->assertNull($usage->reply);
        Notification::assertNothingSent();
    }

    public function test_email_addresses_and_phone_numbers_are_never_sent(): void
    {
        $admin = $this->person(Role::Admin);
        $this->answer(['name' => 'sara khan', 'email' => '[EMAIL_1]', 'personal_email' => '[EMAIL_2]', 'phone' => '[PHONE_1]', 'whatsapp' => '[PHONE_9]', 'skills' => [], 'questions' => []]);

        $this->describe($admin, 'Sara Khan, Sara.Khan@demo.test and sara@home.test, 0300-1234567, joins 2026-12-14 contract until 2027-12-13')
            ->assertOk()
            ->assertJsonPath('fields.name', 'Sara Khan')->assertJsonPath('fields.email', 'sara.khan@demo.test')
            ->assertJsonPath('fields.personal_email', 'sara@home.test')->assertJsonPath('fields.phone', '0300-1234567')
            ->assertJsonMissingPath('fields.whatsapp');

        $this->assertSame('Sara Khan, [EMAIL_1] and [EMAIL_2], [PHONE_1], joins 2026-12-14 contract until 2027-12-13', $this->sent['prompt']);
    }

    public function test_passwords_cnic_bank_and_pay_details_are_refused_before_any_call(): void
    {
        $admin = $this->person(Role::Admin);
        $this->answer([]);
        foreach ([
            'Add Sara Khan, password is Abcd1234!xyz', 'Add Sara, her pwd Abcd1234', 'Add Sara, CNIC 35202-1234567-1', 'Add Sara, 3520212345671',
            'Add Sara, IBAN PK36 SCBL 0000 0011 2345 6702', 'Add Sara, bank account 00112345', 'Add Sara, salary 90000', 'Add Sara for PKR 90,000',
            'Add Sara at 120k per month',
        ] as $prompt) {
            $this->describe($admin, $prompt)->assertUnprocessable()->assertJsonValidationErrors('prompt');
        }
        $this->assertNull($this->sent);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_values_the_form_would_not_accept_are_left_out_and_said(): void
    {
        $admin = $this->person(Role::Admin);
        $this->person(Role::Employee)->forceFill(['email' => 'taken@demo.test'])->save();
        $this->answer(['name' => 'Omar Ali', 'email' => '[EMAIL_1]', 'department' => 'kitchen', 'join_date' => '2026-12-14', 'probation_end_date' => '2026-01-01', 'weekly_capacity_hours' => 500, 'skills' => [], 'questions' => ['Which department?']]);

        $reply = $this->describe($admin, 'Omar Ali taken@demo.test')->assertOk()
            ->assertJsonPath('fields.email', 'taken@demo.test')->assertJsonPath('fields.join_date', '2026-12-14')
            ->assertJsonMissingPath('fields.department')->assertJsonMissingPath('fields.probation_end_date')->assertJsonMissingPath('fields.weekly_capacity_hours')
            ->assertJsonPath('questions.0', 'Which department?');
        $this->assertCount(4, $reply->json('problems'));
    }

    public function test_the_team_assistant_is_for_the_department_lead_and_the_admin_only(): void
    {
        [$admin, $lead, $member, $space] = $this->department();
        $other = TeamSpace::create(['name' => 'Operations', 'created_by_id' => $admin->id]);
        $outsider = $this->person(Role::Employee, 'Otto');

        $this->tell($member, $space, 'create list Next')->assertForbidden();
        $this->tell($outsider, $space, 'create list Next')->assertNotFound();
        $this->tell($lead, $other, 'create list Next')->assertNotFound();
        $this->tell($this->person(Role::AgencyOwner), $space, 'create list Next')->assertNotFound();
        $this->assertSame(0, AiUsage::query()->count());

        $this->actingAs($member)->getJson('/api/team/assistant')->assertOk()->assertJsonPath('available', false);
        $this->actingAs($lead)->getJson('/api/team/assistant')->assertOk()->assertJsonPath('spaces', [['id' => $space->id, 'name' => 'Design']]);
        $this->actingAs($admin)->getJson('/api/team/assistant')->assertOk()->assertJsonCount(TeamSpace::query()->whereNull('archived_at')->count(), 'spaces');
    }

    public function test_the_steps_change_nothing_until_they_are_sent_to_the_ordinary_endpoints(): void
    {
        [, $lead, $member, $space] = $this->department();
        $review = $this->task($space, $lead, 'Home page banner', ['status' => 'in_review']);

        $reply = $this->tell($lead, $space, "create list Launch\ncreate task Write copy in list Launch for Mira due 2026-12-18 high priority 4 h\napprove Home page banner")
            ->assertOk()->assertJsonCount(3, 'steps')->assertJsonPath('skipped', [])
            ->assertJsonPath('steps.1.needs', 's1')->assertJsonPath('steps.1.summary', 'Create the task "Write copy" in Launch')
            ->assertJsonPath('steps.1.details', ['Assign: Mira Member', 'Due: 2026-12-18', 'Priority: High', 'Estimate: 4 h']);

        $this->assertSame(1, $space->lists()->count());
        $this->assertSame(1, TeamTask::query()->count());
        $this->assertSame('in_review', $review->fresh()->status);

        // What the browser does after "Confirm": the same requests the screens make.
        $steps = $reply->json('steps');
        $list = $this->actingAs($lead)->postJson("/api/team/spaces/{$space->id}/lists", ['name' => $steps[0]['calls'][0]['name']])->assertCreated()->json('list.id');
        $this->actingAs($lead)->postJson("/api/team/lists/{$list}/tasks", $steps[1]['calls'][0]['task'])->assertCreated()->assertJsonPath('task.assignees.0.id', $member->id);
        $this->actingAs($lead)->patchJson("/api/team/tasks/{$review->id}", $steps[2]['calls'][0]['changes'])->assertOk();
        $this->assertSame('done', $review->fresh()->status);
    }

    public function test_only_names_titles_and_dates_of_that_department_are_sent(): void
    {
        [$admin, $lead, , $space] = $this->department();
        $mine = $this->task($space, $lead, 'Banner', ['description' => 'private words']);
        $other = TeamSpace::create(['name' => 'Operations', 'created_by_id' => $admin->id]);
        $list = $other->lists()->create(['name' => 'Ops', 'created_by_id' => $admin->id]);
        $foreign = TeamTask::create(['team_list_id' => $list->id, 'title' => 'Payroll run', 'created_by_id' => $admin->id]);
        $this->answer(['steps' => [$this->step(['action' => 'update_task', 'task_id' => $foreign->id, 'priority' => 'urgent'])], 'questions' => []]);

        $this->tell($lead, $space, 'make Payroll run urgent')->assertOk()->assertJsonPath('steps', [])->assertJsonCount(1, 'skipped');

        $sent = json_encode($this->sent);
        $this->assertSame([$mine->id], array_column($this->sent['tasks'], 'id'));
        $this->assertStringNotContainsString('Payroll run"', str_replace($this->sent['prompt'], '', $sent));
        $this->assertStringNotContainsString('private words', $sent);
        $this->assertStringNotContainsString($lead->email, $sent);
    }

    public function test_steps_that_do_not_fit_the_records_are_skipped_with_a_reason(): void
    {
        [, $lead, $member, $space] = $this->department();
        $open = $this->task($space, $lead, 'Banner', ['due_date' => '2026-12-20']);
        $outsider = $this->person(Role::Employee, 'Otto');
        $this->answer(['steps' => [
            $this->step(['action' => 'approve', 'task_id' => $open->id]),
            $this->step(['action' => 'create_task', 'title' => 'New', 'list_id' => 999999, 'assignee_ids' => [$outsider->id]]),
            $this->step(['action' => 'create_list', 'list_name' => 'this week']),
            $this->step(['action' => 'update_task', 'task_id' => $open->id, 'assignee_ids' => [$member->id]]),
            $this->step(['action' => 'update_task', 'task_id' => $open->id, 'assignee_ids' => [$lead->id], 'priority' => 'high']),
            $this->step(['action' => 'delete_task', 'task_id' => $open->id]),
        ], 'questions' => []]);

        $reply = $this->tell($lead, $space, 'do things to Banner')->assertOk()->assertJsonCount(1, 'steps')->assertJsonCount(3, 'skipped');
        // The two changes to one task are one step, with both people.
        $this->assertSame(['assignee_ids' => [$member->id, $lead->id], 'priority' => 'high'], $reply->json('steps.0.calls.0.changes'));
    }

    public function test_sending_back_needs_a_reason_and_comments_before_moving(): void
    {
        [, $lead, , $space] = $this->department();
        $this->task($space, $lead, 'Banner', ['status' => 'in_review']);

        $this->tell($lead, $space, 'send back Banner')->assertOk()->assertJsonPath('steps', [])->assertJsonCount(1, 'skipped');
        $this->tell($lead, $space, 'send back Banner: the logo is blurred')->assertOk()
            ->assertJsonPath('steps.0.calls.0.call', 'comment')->assertJsonPath('steps.0.calls.0.body', 'the logo is blurred')
            ->assertJsonPath('steps.0.calls.1.changes.status', 'in_progress');
    }

    public function test_a_secret_is_refused_and_the_staff_limit_holds(): void
    {
        [, $lead, , $space] = $this->department();

        $this->tell($lead, $space, 'comment on Banner: password is Abcd1234!')->assertUnprocessable()->assertJsonValidationErrors('prompt');
        $this->assertSame(0, AiUsage::query()->count());
        foreach ([1, 2, 3] as $n) {
            $this->tell($lead, $space, "create list Number {$n}")->assertOk()->assertJsonCount(1, 'steps');
        }
        $this->tell($lead, $space, 'create list Number 4')->assertOk()->assertJsonPath('steps', [])
            ->assertJsonPath('message', 'You have used your share of AI help for today. Please do this by hand.')->assertJsonPath('usage.left', 0);
        $this->assertSame(3, AiUsage::query()->count());
    }

    public function test_a_used_up_budget_stops_before_the_call(): void
    {
        config(['ai.driver' => 'claude', 'ai.api_key' => 'test-key-not-real', 'ai.budget_usd' => 0.0]);
        [, $lead, , $space] = $this->department();
        $this->answer(['steps' => [], 'questions' => []]);

        $this->tell($lead, $space, 'create list Next')->assertOk()->assertJsonPath('message', 'The assistant is paused because the AI budget is used up. Please do this by hand.');
        $this->assertNull($this->sent);
    }

    public function test_the_claude_writer_sends_one_request_with_the_fixed_shape(): void
    {
        config(['ai.driver' => 'claude', 'ai.api_key' => 'test-key-not-real', 'ai.model' => 'claude-haiku-5-5']);
        [, $lead, , $space] = $this->department();
        $transport = new class implements ClientInterface
        {
            public array $bodies = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->bodies[] = (string) $request->getBody();

                return new Response(200, ['content-type' => 'application/json'], json_encode([
                    'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
                    'content' => [['type' => 'text', 'text' => json_encode(['steps' => [], 'questions' => ['Which list?']])]],
                    'usage' => ['input_tokens' => 900, 'output_tokens' => 40, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
                ]));
            }
        };
        $this->app->instance(PromptWriter::class, new ClaudePromptWriter($transport));

        $this->tell($lead, $space, 'add a task')->assertOk()->assertJsonPath('questions.0', 'Which list?');

        $this->assertCount(1, $transport->bodies);
        $this->assertStringContainsString('json_schema', $transport->bodies[0]);
        $this->assertStringNotContainsString($lead->email, $transport->bodies[0]);
        $usage = AiUsage::query()->sole();
        $this->assertSame([900, 40, 'ok'], [$usage->input_tokens, $usage->output_tokens, $usage->status]);
    }
}
