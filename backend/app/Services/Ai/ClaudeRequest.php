<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use GuzzleHttp\Client as Guzzle;
use Psr\Http\Client\ClientInterface;
use RuntimeException;

/**
 * The one way a request travels to Claude: one request, no automatic retry, a fixed answer shape and a capped length.
 */
class ClaudeRequest
{
    private const URL = 'https://api.anthropic.com';

    /** @param  ClientInterface|null  $transport  how requests travel; tests pass their own so that nothing is sent */
    public function __construct(private ?ClientInterface $transport = null) {}

    public function ready(): bool
    {
        return filled(config('ai.api_key'));
    }

    /**
     * @param  array<string, mixed>  $request  sent as JSON, and nothing else with it
     * @param  array<string, mixed>  $schema  the shape of the answer
     */
    public function send(string $instructions, array $request, array $schema, int $maxTokens): WriterReply
    {
        $message = $this->create([
            'maxTokens' => $maxTokens,
            'system' => $instructions,
            'messages' => [['role' => 'user', 'content' => json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]],
            'thinking' => ['type' => 'disabled'],
            'outputConfig' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        ]);
        [$inputTokens, $outputTokens] = $this->tokens($message);

        // A refusal or a cut-off answer is an empty answer: it is paid for, so the tokens are still reported.
        $answer = [];
        if ($message->stopReason === 'end_turn') {
            foreach ($message->content as $block) {
                if ($block->type === 'text') {
                    $decoded = json_decode($block->text, true);
                    $answer = is_array($decoded) ? $decoded : [];
                    break;
                }
            }
        }

        return new WriterReply($answer, $inputTokens, $outputTokens);
    }

    /**
     * One turn of a conversation with tools.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     */
    public function converse(string $instructions, array $messages, array $tools, int $maxTokens): ModelTurn
    {
        $message = $this->create([
            'maxTokens' => $maxTokens,
            'system' => $instructions,
            'messages' => $messages,
            'tools' => $tools,
            'thinking' => ['type' => 'disabled'],
            'outputConfig' => ['effort' => 'low'],
        ]);
        [$inputTokens, $outputTokens] = $this->tokens($message);

        $text = '';
        $calls = [];
        // A refused or cut-off turn asks for nothing: what it did say is not trusted to be complete.
        if (in_array($message->stopReason, ['end_turn', 'tool_use'], true)) {
            foreach ($message->content as $block) {
                if ($block->type === 'text') {
                    $text .= $block->text;
                } elseif ($block->type === 'tool_use') {
                    $calls[] = ['id' => $block->id, 'name' => $block->name, 'input' => (array) $block->input];
                }
            }
        }

        return new ModelTurn(trim($text), $calls, $message->content, $inputTokens, $outputTokens);
    }

    /** @param  array<string, mixed>  $arguments  of messages->create, without the model */
    private function create(array $arguments): object
    {
        if (! $this->ready()) {
            throw new RuntimeException('No Claude API key is set.');
        }
        $client = new Client(
            apiKey: (string) config('ai.api_key'),
            baseUrl: self::URL,
            requestOptions: ['transporter' => $this->transport ?? new Guzzle(['timeout' => (float) config('ai.timeout_seconds')]), 'maxRetries' => 0],
            openTelemetry: false,
        );

        try {
            return $client->messages->create(...['model' => (string) config('ai.model')] + $arguments);
        } catch (APIException $e) {
            // The library's exception carries the request, key included: only its kind and status go any further.
            throw new RuntimeException('Claude request failed: '.class_basename($e).($e->status !== null ? " (status {$e->status})" : ''));
        }
    }

    /** @return array{0: int, 1: int} input (cached parts included) and output tokens */
    private function tokens(object $message): array
    {
        $usage = $message->usage;

        return [(int) $usage->inputTokens + (int) $usage->cacheCreationInputTokens + (int) $usage->cacheReadInputTokens, (int) $usage->outputTokens];
    }
}
