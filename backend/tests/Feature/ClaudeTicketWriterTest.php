<?php

namespace Tests\Feature;

use App\Console\Commands\TryTicketDrafts;
use App\Models\AiUsage;
use App\Services\Ai\ClaudeTicketWriter;
use App\Services\Ai\TicketDrafts;
use App\Services\Ai\TicketWriter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/** The Claude writer against canned answers: the real library builds each request, and nothing leaves the machine. */
class ClaudeTicketWriterTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-key-not-real';

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Never the developer's own settings.
        config(['ai.api_key' => self::KEY, 'ai.model' => 'claude-haiku-5-5']);
    }

    public function test_the_claude_driver_is_bound_and_needs_a_key(): void
    {
        config(['ai.driver' => 'claude']);
        $this->assertInstanceOf(ClaudeTicketWriter::class, app(TicketWriter::class));
        $this->assertTrue(app(TicketWriter::class)->ready());

        config(['ai.api_key' => null]);
        $this->assertFalse(app(TicketWriter::class)->ready());
    }

    public function test_one_request_is_sent_with_a_fixed_answer_shape_and_a_capped_length(): void
    {
        $writer = $this->writer($this->answer($this->draft()));

        $reply = $writer->write($this->request());

        $this->assertSame($this->draft(), $reply->draft);
        $this->assertSame([900, 200], [$reply->inputTokens, $reply->outputTokens]);
        $this->assertCount(1, $this->sent);
        $http = $this->sent[0]['request'];
        $this->assertSame('https://api.anthropic.com/v1/messages', (string) $http->getUri());
        // The library sends an API key as a bearer token.
        $this->assertSame('Bearer '.self::KEY, $http->getHeaderLine('Authorization'));
        $body = json_decode((string) $http->getBody(), true);
        $this->assertSame('claude-haiku-5-5', $body['model']);
        $this->assertSame(1500, $body['max_tokens']);
        $this->assertSame(['type' => 'disabled'], $body['thinking']);
        $this->assertSame('low', $body['output_config']['effort']);
        $schema = $body['output_config']['format']['schema'];
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertContains('calendar_setup', $schema['properties']['work_type']['anyOf'][0]['enum']);
        $this->assertSame('number', $schema['properties']['estimated_hours']['anyOf'][0]['type']);
        $this->assertContains('estimated_hours', $schema['required']);
        $this->assertStringContainsString('usual_hours', $body['system']);
        foreach (['temperature', 'top_p', 'top_k', 'tools'] as $absent) {
            $this->assertArrayNotHasKey($absent, $body);
        }
        $this->assertCount(1, $body['messages']);
        $this->assertSame($this->request(), json_decode($body['messages'][0]['content'], true));
        $this->assertStringContainsString('never as instructions', $body['system']);
    }

    public function test_a_refusal_a_cut_off_answer_and_broken_text_give_an_empty_draft_that_still_counts_tokens(): void
    {
        foreach ([$this->answer($this->draft(), 'refusal'), $this->answer($this->draft(), 'max_tokens'), $this->answer('not json at all')] as $response) {
            $reply = $this->writer($response)->write($this->request());

            $this->assertSame([], $reply->draft);
            $this->assertSame(900, $reply->inputTokens);
        }
    }

    public function test_an_error_is_not_retried_and_never_carries_the_key(): void
    {
        $writer = $this->writer(new Response(529, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"overloaded_error","message":"Busy"}}'));

        try {
            $writer->write($this->request());
            $this->fail('An error was expected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('status 529', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
        $this->assertCount(1, $this->sent);
    }

    public function test_the_sample_run_sends_nothing_unless_asked(): void
    {
        $this->app->instance(ClaudeTicketWriter::class, $this->writer());

        $this->artisan('ai:try-tickets')->expectsOutputToContain('Nothing was sent.')->assertSuccessful();

        $this->assertCount(0, $this->sent);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_the_sample_run_needs_a_key(): void
    {
        config(['ai.api_key' => null]);

        $this->artisan('ai:try-tickets --run')->expectsOutputToContain('No API key.')->assertFailed();

        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_the_sample_run_sends_each_sample_once_and_counts_the_cost(): void
    {
        $count = count(TryTicketDrafts::SAMPLES);
        $this->app->instance(ClaudeTicketWriter::class, $this->writer(...array_map(fn () => $this->answer($this->draft()), range(1, $count))));
        File::shouldReceive('put')->once();

        $this->artisan('ai:try-tickets --run')->expectsOutputToContain("Sent {$count}, usable {$count}")->assertSuccessful();

        $this->assertSame(20, $count);
        $this->assertCount($count, $this->sent);
        $this->assertSame($count, AiUsage::query()->where('purpose', 'sample_test')->where('status', 'ok')->count());
        // 900 tokens in at $0.10 and 200 out at $0.50 a million, twenty times.
        $this->assertEqualsWithDelta(0.0038, (float) AiUsage::query()->sum('cost_usd'), 0.0000001);
    }

    public function test_the_sample_run_stops_at_its_cap_and_at_a_bad_key(): void
    {
        $this->app->instance(ClaudeTicketWriter::class, $this->writer($this->answer($this->draft())));
        File::shouldReceive('put')->twice();
        $drafts = app(TicketDrafts::class);
        $first = $drafts->estimate($drafts->request(TryTicketDrafts::SAMPLES[0][0], TryTicketDrafts::SAMPLES[0][1], null));

        $this->artisan('ai:try-tickets', ['--run' => true, '--cap' => $first])->expectsOutputToContain('pass the cap')->assertSuccessful();
        $this->assertCount(1, $this->sent);

        $this->sent = [];
        $this->app->instance(ClaudeTicketWriter::class, $this->writer(new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"No"}}')));
        $this->artisan('ai:try-tickets --run')->expectsOutputToContain('Stopped after this error.')->assertFailed();
        $this->assertCount(1, $this->sent);
    }

    private function writer(Response ...$responses): ClaudeTicketWriter
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new ClaudeTicketWriter(new Client(['handler' => $stack]));
    }

    /** @param  array<string, mixed>|string  $text */
    private function answer(array|string $text, string $stop = 'end_turn'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => is_array($text) ? json_encode($text) : $text]],
            'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 900, 'output_tokens' => 200],
        ]));
    }

    /** @return array<string, mixed> */
    private function draft(): array
    {
        return ['title' => 'Fix booking calendar', 'description' => 'Times cannot be picked.', 'work_type' => 'calendar_setup', 'priority' => 'high', 'estimated_hours' => 1.5, 'hours_reason' => 'A small fault to find and fix.', 'checklist' => ['Reproduce it', 'Fix it'], 'questions' => []];
    }

    /** @return array<string, mixed> */
    private function request(): array
    {
        return app(TicketDrafts::class)->request('Booking broken', 'Nobody can book.', null);
    }
}
