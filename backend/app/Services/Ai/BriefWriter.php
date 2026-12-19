<?php

namespace App\Services\Ai;

/**
 * Rewords facts decided by plain rules into a headline and a few points: "Today's brief" (kind "brief") and the report
 * summaries (kind "report", with the period). It may only use the facts it is given; Grounding checks the reply.
 */
interface BriefWriter
{
    public function ready(): bool;

    /**
     * @param  array{kind: string, date?: string, period?: string, facts: list<array{key: string, severity: string, text: string}>}  $request
     *                                                                                                                                    People are written as [P1], [P2]… and must stay so.
     */
    public function write(array $request): WriterReply;
}