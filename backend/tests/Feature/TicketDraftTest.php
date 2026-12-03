<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\TicketDrafts;
use App\Services\Ai\TicketWriter;
use App\Services\Ai\WriterReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** "Help me fill this ticket": off by default, limited, checked, and it never creates a ticket. No real AI is called. */
class TicketDraftTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        // The shipped defaults, whatever the developer's own .env has switched on for trying the helper.
        config(['ai.enabled' => false, 'ai.driver' => 'none', 'ai.agencies' => '', 'ai.api_key' => null, 'ai.daily_call_limit' => 50, 'ai.agency_daily_limit' => 50, 'ai.budget_usd' => 6.0]);
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id]);
        // Nothing here may reach the network.
        Http::preventStrayRequests();
    }

    public function test_it_is_off_until_switched_on(): void
    {
        $this->assertFalse(config('ai.enabled'));
        $this->actingAs($this->owner)->getJson('/api/agency/ticket-draft')->assertOk()->assertExactJson(['available' => false, 'email' => false, 'test_mode' => false, 'usage' => null]);
        $this->ask(['title' => 'Booking form'])->assertNotFound();
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_only_the_listed_agencies_get_it(): void
    {
        $this->on(agencies: '999');
        $this->actingAs($this->owner)->getJson('/api/agency/ticket-draft')->assertJsonPath('available', false);
        $this->ask(['title' => 'Booking form'])->assertNotFound();

        config(['ai.agencies' => '999, '.$this->agency->id]);
        $this->actingAs($this->owner)->getJson('/api/agency/ticket-draft')->assertJsonPath('available', true)->assertJsonPath('test_mode', true);

        config(['ai.agencies' => '']);
        $this->actingAs($this->owner)->getJson('/api/agency/ticket-draft')->assertJsonPath('available', false);
    }

    public function test_no_driver_means_no_helper_and_the_test_writer_never_runs_on_a_live_server(): void
    {
        $this->on();
        config(['ai.driver' => 'none']);
        $this->ask(['title' => 'Booking form'])->assertNotFound();

        config(['ai.driver' => 'fake']);
        $this->app['env'] = 'production';
        $this->assertFalse(app(TicketDrafts::class)->available($this->owner));
    }

    public function test_the_test_writer_prepares_a_draft_and_creates_no_ticket(): void
    {
        $this->on();

        $response = $this->ask(['title' => 'booking calendar is broken.', 'description' => 'Nobody can book.']);

        $response->assertOk()
            ->assertJsonPath('test_mode', true)
            ->assertJsonPath('message', null)
            ->assertJsonPath('draft.title', 'Booking calendar is broken')
            ->assertJsonPath('draft.work_type', 'calendar_setup')
            ->assertJsonPath('draft.work_type_label', 'Calendar setup')
            ->assertJsonPath('draft.priority', 'high')
            ->assertJsonPath('draft.estimated_hours', 2)
            ->assertJsonPath('draft.hours_reason', 'The usual time for Calendar setup work.')
            ->assertJsonPath('draft.checklist.0', 'Create the calendar');
        $this->assertStringContainsString('What is needed: Nobody can book.', $response->json('draft.description'));
        $this->assertNotEmpty($response->json('draft.questions'));
        $this->assertSame(0, Ticket::query()->count());
        $row = AiUsage::query()->sole();
        $this->assertSame(['ok', 'fake', $this->agency->id, $this->owner->id, 0.0], [$row->status, $row->driver, $row->agency_id, $row->user_id, $row->cost_usd]);
    }

    public function test_the_same_request_is_answered_from_the_saved_reply_for_the_same_agency_only(): void
    {
        $this->on();
        $this->ask(['title' => 'Booking form'])->assertJsonPath('reused', false);
        $this->ask(['title' => 'Booking form'])->assertJsonPath('reused', true)->assertJsonPath('draft.title', 'Booking form');
        $this->assertSame(1, AiUsage::query()->count());

        $other = Agency::create(['name' => 'Contoso']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id]);
        $this->actingAs($theirs)->postJson('/api/agency/ticket-draft', ['title' => 'Booking form'])->assertJsonPath('reused', false);
        $this->assertSame(2, AiUsage::query()->count());
    }

    public function test_the_daily_limit_stops_new_calls_but_not_saved_replies(): void
    {
        $this->on();
        config(['ai.daily_call_limit' => 2]);
        $this->ask(['title' => 'First'])->assertJsonPath('message', null);
        $this->ask(['title' => 'Second'])->assertJsonPath('message', null);

        $this->ask(['title' => 'Third'])->assertOk()->assertJsonPath('draft', null)->assertJsonPath('message', AiBudget::DAY_FULL);
        $this->ask(['title' => 'First'])->assertJsonPath('draft.title', 'First');
        $this->assertSame(2, AiUsage::query()->count());

        $this->travel(1)->days();
        $this->ask(['title' => 'Third'])->assertJsonPath('draft.title', 'Third');
    }

    public function test_an_agency_sees_its_own_used_and_left_counts_and_asking_costs_nothing(): void
    {
        $this->on();
        config(['ai.driver' => 'paid', 'ai.agency_daily_limit' => 3]);
        $writer = $this->writer(new WriterReply($this->good(), 10, 10));
        $this->actingAs($this->owner)->getJson('/api/agency/ticket-draft')->assertJsonPath('usage', ['limit' => 3, 'used' => 0, 'left' => 3, 'paused' => false]);
        $this->assertSame(0, $writer->calls);

        $this->ask(['title' => 'First'])->assertJsonPath('usage.used', 1)->assertJsonPath('usage.left', 2);
        // The same request again is a saved reply: no call, nothing used.
        $this->ask(['title' => 'First'])->assertJsonPath('reused', true)->assertJsonPath('usage.used', 1);
        $this->assertSame(1, $writer->calls);

        $other = Agency::create(['name' => 'Contoso']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id]);
        $this->actingAs($theirs)->getJson('/api/agency/ticket-draft')->assertJsonPath('usage.used', 0)->assertJsonPath('usage.left', 3);

        $this->ask(['title' => 'Second']);
        $this->ask(['title' => 'Third'])->assertJsonPath('usage.left', 0);
        $this->ask(['title' => 'Fourth'])->assertJsonPath('draft', null)->assertJsonPath('message', AiBudget::DAY_FULL);
        $this->assertSame(3, $writer->calls);

        // One agency reaching its own limit leaves the others theirs.
        $this->actingAs($theirs)->postJson('/api/agency/ticket-draft', ['title' => 'Mine'])->assertJsonPath('message', null);
    }

    public function test_what_is_left_honours_the_limit_for_everyone_and_the_budget_without_showing_money(): void
    {
        $this->on();
        config(['ai.driver' => 'paid', 'ai.daily_call_limit' => 2]);
        $this->writer(new WriterReply($this->good(), 10, 10));
        $this->ask(['title' => 'First']);
        $this->actingAs($this->owner)->getJson('/api/agency/ticket-draft')->assertJsonPath('usage.left', 1);

        config(['ai.budget_usd' => 0.0]);
        $response = $this->actingAs($this->owner)->getJson('/api/agency/ticket-draft')
            ->assertJsonPath('usage.left', 0)->assertJsonPath('usage.paused', true);
        $this->assertStringNotContainsString('usd', $response->getContent());
        $this->assertStringNotContainsString('spent', $response->getContent());
    }

    public function test_real_costs_are_counted_and_the_budget_is_never_passed(): void
    {
        $this->on();
        config(['ai.driver' => 'paid', 'ai.budget_usd' => 0.002]);
        $writer = $this->writer(new WriterReply($this->good(), 5000, 1000));

        $this->ask(['title' => 'First'])->assertJsonPath('message', null);
        // 5,000 tokens in at $0.10 and 1,000 out at $0.50 a million.
        $this->assertEqualsWithDelta(0.001, AiUsage::query()->sole()->cost_usd, 0.0000001);

        $this->ask(['title' => 'Second'])->assertJsonPath('message', null);
        $this->ask(['title' => 'Third'])->assertJsonPath('draft', null)->assertJsonPath('message', AiBudget::SPENT);
        $this->assertSame(2, $writer->calls);
        $this->assertLessThanOrEqual(0.002 + 0.0000001, app(AiBudget::class)->spent());
    }

    public function test_a_reply_that_does_not_fit_a_ticket_is_thrown_away(): void
    {
        $this->on();
        config(['ai.driver' => 'paid']);
        foreach ([['priority' => 'urgent'], ['work_type' => 'delete_everything'], ['title' => str_repeat('x', 161)], ['checklist' => 'none']] as $index => $bad) {
            $this->writer(new WriterReply([...$this->good(), ...$bad], 100, 100));
            $this->ask(['title' => "Case {$index}"])->assertOk()->assertJsonPath('draft', null)->assertJsonPath('message', TicketDrafts::FAILED);
        }
        $this->assertSame(4, AiUsage::query()->where('status', 'failed')->count());
    }

    public function test_extra_parts_of_a_reply_are_dropped(): void
    {
        $this->on();
        config(['ai.driver' => 'paid']);
        $this->writer(new WriterReply([...$this->good(), 'status' => 'done', 'assignee' => 7, 'acceptance' => 'Anything goes'], 100, 100));

        $draft = $this->ask(['title' => 'Extra'])->json('draft');

        $this->assertArrayNotHasKey('status', $draft);
        $this->assertArrayNotHasKey('assignee', $draft);
        $this->assertNull($draft['acceptance']);
    }

    public function test_hours_are_kept_in_quarters_and_an_impossible_estimate_is_dropped_without_losing_the_draft(): void
    {
        $this->on();
        config(['ai.driver' => 'paid']);
        foreach ([[1.3, 1.25], [3, 3.0], [0.25, 0.25], [40, 40.0], [0, null], [-2, null], [200, null], ['5', null], [null, null]] as $index => [$given, $kept]) {
            $this->writer(new WriterReply([...$this->good(), 'estimated_hours' => $given, 'hours_reason' => 'Because.'], 10, 10));

            $draft = $this->ask(['title' => "Hours {$index}"])->assertOk()->json('draft');

            $this->assertSame('Fix booking', $draft['title']);
            $this->assertEquals($kept, $draft['estimated_hours']);
            $this->assertSame($kept === null ? null : 'Because.', $draft['hours_reason']);
        }
    }

    public function test_no_estimate_is_made_up_when_the_kind_of_work_is_unknown(): void
    {
        $this->on();

        $this->ask(['title' => 'Please look at something'])->assertJsonPath('draft.work_type', null)->assertJsonPath('draft.estimated_hours', null);
    }

    public function test_a_failing_writer_leaves_a_polite_message_and_the_cost_estimate_counted(): void
    {
        $this->on();
        config(['ai.driver' => 'paid']);
        $this->writer(null);

        $this->ask(['title' => 'Boom'])->assertOk()->assertJsonPath('draft', null)->assertJsonPath('message', TicketDrafts::FAILED);

        $row = AiUsage::query()->sole();
        $this->assertSame('failed', $row->status);
        $this->assertGreaterThan(0, $row->cost_usd);
    }

    public function test_text_with_a_password_is_never_sent(): void
    {
        $this->on();
        config(['ai.driver' => 'paid']);
        $writer = $this->writer(new WriterReply($this->good()));

        $this->ask(['title' => 'Login', 'description' => 'password: Hunter2222'])->assertUnprocessable()->assertJsonValidationErrors('description');
        // A Claude key pasted on its own, with the dashes its format has (made up here).
        $this->ask(['title' => 'Use this', 'description' => 'sk-ant-'.str_repeat('Ab1-_x', 8).' please'])->assertUnprocessable()->assertJsonValidationErrors('description');

        $this->assertSame(0, $writer->calls);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_the_writer_is_given_only_the_request(): void
    {
        $this->on();
        config(['ai.driver' => 'paid']);
        $writer = $this->writer(new WriterReply($this->good()));

        $this->ask(['title' => 'Booking', 'description' => 'Details', 'service_type' => 'workflow'])->assertOk();

        $this->assertSame(['title', 'description', 'service', 'work_types', 'usual_hours'], array_keys($writer->seen));
        $this->assertSame('Workflow / automation', $writer->seen['service']);
        $this->assertStringNotContainsString($this->owner->email, json_encode($writer->seen));
    }

    public function test_only_active_agency_owners_and_clients_may_use_it(): void
    {
        $this->on();
        $this->getJson('/api/agency/ticket-draft')->assertUnauthorized();
        foreach ([Role::Employee, Role::Admin] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/api/agency/ticket-draft', ['title' => 'x'])->assertForbidden();
        }
        $client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id]);
        $this->actingAs($client)->postJson('/api/agency/ticket-draft', ['title' => 'x'])->assertOk();
        $this->ask([])->assertUnprocessable()->assertJsonValidationErrors('title');

        $this->agency->forceFill(['status' => 'suspended'])->save();
        $this->actingAs($this->owner->fresh())->postJson('/api/agency/ticket-draft', ['title' => 'x'])->assertForbidden();
    }

    private function on(string $agencies = '*'): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => $agencies]);
    }

    private function ask(array $payload): TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/api/agency/ticket-draft', $payload);
    }

    /** @return array<string, mixed> */
    private function good(): array
    {
        return ['title' => 'Fix booking', 'description' => 'Details.', 'work_type' => null, 'priority' => 'normal', 'checklist' => ['Check it'], 'questions' => []];
    }

    /** A stand-in for a paid service: it answers with the given reply, or fails when there is none. */
    private function writer(?WriterReply $reply): object
    {
        $writer = new class($reply) implements TicketWriter
        {
            public int $calls = 0;

            public array $seen = [];

            public function __construct(private ?WriterReply $reply) {}

            public function ready(): bool
            {
                return true;
            }

            public function write(array $request): WriterReply
            {
                $this->calls++;
                $this->seen = $request;

                return $this->reply ?? throw new RuntimeException('The service is down.');
            }
        };
        $this->app->instance(TicketWriter::class, $writer);

        return $writer;
    }
}
