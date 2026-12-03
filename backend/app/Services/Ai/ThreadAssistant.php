<?php

namespace App\Services\Ai;

/** Summarises a support ticket's conversation, or drafts a reply to it, for one of our own staff to read and use. */
interface ThreadAssistant
{
    public function ready(): bool;

    /**
     * @param  array{mode: string, ticket: array<string, string|null>, messages: list<array{from: string, text: string}>}  $request
     */
    public function assist(array $request): WriterReply;
}
