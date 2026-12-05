<?php

namespace App\Services\Ai;

use Psr\Http\Client\ClientInterface;

/** The prompt assistants with Claude (see ClaudeRequest): one request, one answer, checked by the caller. */
class ClaudePromptWriter implements PromptWriter
{
    private ClaudeRequest $claude;

    /** @param  ClientInterface|null  $transport  how requests travel; tests pass their own so that nothing is sent */
    public function __construct(?ClientInterface $transport = null)
    {
        $this->claude = new ClaudeRequest($transport);
    }

    public function ready(): bool
    {
        return $this->claude->ready();
    }

    public function write(string $instructions, array $request, array $schema): WriterReply
    {
        return $this->claude->send($instructions, $request, $schema, (int) config('ai.bot.max_output_tokens'));
    }
}
