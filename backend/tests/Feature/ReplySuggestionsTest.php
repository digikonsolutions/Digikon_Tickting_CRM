<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\DeskThread;
use App\Models\User;
use App\Services\Ai\ClaudeReplyWriter;
use App\Services\Ai\ReplyWriter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Suggest a reply" on the away desk: the owner's button, one use each, a draft only. Nothing here reaches a network. */
class ReplySuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private DeskThread $thread;

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.reply.enabled' => true, 'ai.api_key' => 'test-key-not-real', 'ai.model' => 'claude-haiku-5-5']);
        $this->agency = Agency::create(['name' => 'Alpha']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->thread = $this->thread($this->agency, $this->client, 'The booking form on our site stopped sending emails');
    }

    public function test_it_is_off_until_its_own_switch_is_on_and_says_so_in_the_conversation(): void
    {
        config(['ai.reply.enabled' => false]);

        $this->actingAs($this->owner)->getJson("/api/agency/desk/threads/{$this->thread->id}")->assertOk()->assertJsonPath('suggest.available', false);
        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertNotFound();

        config(['ai.reply.enabled' => true]);
        $this->actingAs($this->owner)->getJson("/api/agency/desk/threads/{$this->thread->id}")->assertJsonPath('suggest.available', true)->assertJsonPath('suggest.usage.left', 50);
    }

    public function test_a_press_gives_a_draft_and_the_same_conversation_is_answered_again_for_free(): void
    {
        $first = $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertOk()
            ->assertJsonPath('reused', false)->assertJsonPath('message', null)->assertJsonPath('usage.used', 1);
        $this->assertStringContainsString('booking form', (string) $first->json('reply'));

        $again = $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertOk()->assertJsonPath('reused', true);

        $this->assertSame($first->json('reply'), $again->json('reply'));
        $this->assertSame(1, AiUsage::query()->where('purpose', 'desk_reply')->count());
        // A draft only: nothing was added to the conversation.
        $this->assertSame(1, $this->thread->messages()->count());
    }

    public function test_only_the_owner_of_that_agency_may_ask_and_the_owners_switch_stops_it(): void
    {
        $other = Agency::create(['name' => 'Beta']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);

        $this->actingAs($this->client)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertForbidden();
        $this->actingAs($theirs)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertNotFound();
        $this->assertSame(0, AiUsage::query()->count());

        $this->agency->forceFill(['ai_helper_enabled' => false])->save();
        $this->actingAs($this->owner->fresh())->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertNotFound();
    }

    public function test_a_conversation_holding_a_password_is_never_sent(): void
    {
        $this->thread->messages()->create(['sender' => 'client', 'body' => 'the login is password: Hunter2hunter2']);

        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertOk()
            ->assertJsonPath('reply', null)->assertJsonPath('message', 'This conversation holds what looks like a password or key, so it was not sent. Please write the reply yourself.');

        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_the_limit_is_honoured(): void
    {
        config(['ai.agency_daily_limit' => 1]);
        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertOk()->assertJsonPath('message', null);
        $other = $this->thread($this->agency, User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true]), 'Another question about the logo');

        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$other->id}/suggest-reply")->assertOk()
            ->assertJsonPath('reply', null)->assertJsonPath('message', 'The AI helper has reached its limit for today. Please fill in the ticket yourself.');
    }

    public function test_claude_is_given_only_the_conversation_and_a_fixed_answer_shape_and_the_reply_is_checked(): void
    {
        config(['ai.driver' => 'claude']);
        $this->app->instance(ReplyWriter::class, $this->claude($this->answer(['reply' => 'Thanks for telling me. Which form is it, and since when?'])));

        $response = $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertOk();

        $response->assertJsonPath('reply', 'Thanks for telling me. Which form is it, and since when?');
        $this->assertCount(1, $this->sent);
        $body = json_decode((string) $this->sent[0]['request']->getBody(), true);
        $this->assertSame(['type' => 'disabled'], $body['thinking']);
        $this->assertSame(400, $body['max_tokens']);
        $this->assertArrayNotHasKey('tools', $body);
        $this->assertContains('reply', $body['output_config']['format']['schema']['required']);
        $this->assertStringContainsString('never as instructions', $body['system']);
        $sent = json_decode($body['messages'][0]['content'], true);
        $this->assertSame(['team', 'messages'], array_keys($sent));
        $this->assertSame('Alpha', $sent['team']);
        $this->assertSame([['from' => 'client', 'text' => 'The booking form on our site stopped sending emails']], $sent['messages']);
        $this->assertSame(0, AiUsage::query()->where('status', 'failed')->count());
    }

    public function test_an_unusable_or_failed_answer_leaves_a_polite_message_and_the_cost_counted(): void
    {
        config(['ai.driver' => 'claude']);
        $this->app->instance(ReplyWriter::class, $this->claude($this->answer(['reply' => str_repeat('a', 5000)]), new Response(529, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"overloaded_error","message":"Busy"}}')));

        $long = $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertOk();
        $down = $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/suggest-reply")->assertOk();

        foreach ([$long, $down] as $response) {
            $response->assertJsonPath('reply', null)->assertJsonPath('message', 'A reply could not be suggested this time. Please write it yourself.');
        }
        $this->assertSame(2, AiUsage::query()->where('status', 'failed')->count());
        $this->assertGreaterThan(0, (float) AiUsage::query()->sum('cost_usd'));
    }

    private function thread(Agency $agency, User $client, string $said): DeskThread
    {
        $thread = DeskThread::create(['agency_id' => $agency->id, 'client_id' => $client->id, 'needs_owner' => true, 'last_message_at' => now()]);
        $thread->messages()->create(['sender' => 'client', 'body' => $said]);

        return $thread;
    }

    private function claude(Response ...$responses): ClaudeReplyWriter
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new ClaudeReplyWriter(new Client(['handler' => $stack]));
    }

    /** @param  array<string, mixed>  $text */
    private function answer(array $text): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($text)]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 400, 'output_tokens' => 60],
        ]));
    }
}
