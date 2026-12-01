<?php

namespace App\Services\Ai;

use App\Services\TicketSuggestions;
use Illuminate\Support\Str;

/**
 * Stands in for a real AI while the helper is built and tried: plain rules, no network, no cost, same shape of reply.
 * Its text is only rearranged from what was typed.
 */
class FakeTicketWriter implements TicketWriter
{
    public function __construct(private TicketSuggestions $rules) {}

    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function write(array $request): WriterReply
    {
        $title = trim($request['title']);
        $description = trim($request['description']);
        $all = mb_strtolower($title.' '.$description.' '.($request['service'] ?? ''));
        $type = $this->rules->workTypeFor($all);

        $questions = [];
        if (mb_strlen($description) < 40) {
            $questions[] = 'What should happen, and what happens now?';
        }
        if (! preg_match('~https?://~i', $description)) {
            $questions[] = 'Which page, form or account is this about? Add a link if there is one.';
        }
        $questions[] = 'How will you know it is finished?';
        $hours = $type === null ? null : ($request['usual_hours'][$type['key']] ?? null);

        return new WriterReply([
            'title' => Str::ucfirst(rtrim($title, " .!\t\n")),
            'description' => 'What is needed: '.($description !== '' ? $description : $title)
                ."\n\nFinished when: the request above works and has been checked.",
            'work_type' => $type['key'] ?? null,
            'priority' => $this->rules->priorityFor($all),
            'estimated_hours' => $hours,
            'hours_reason' => $hours === null ? null : 'The usual time for '.$type['label'].' work.',
            'checklist' => $type['checklist'] ?? ['Confirm what is needed', 'Do the work', 'Check the result'],
            'questions' => $questions,
        ]);
    }
}
