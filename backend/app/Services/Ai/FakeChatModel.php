<?php

namespace App\Services\Ai;

/**
 * Stands in for a real AI while the conversation is built and tried: plain rules, no network, no cost. "new/create ...
 * project or ticket" fills that form from the words; anything else looks up today's summary.
 */
class FakeChatModel implements ChatModel
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function next(string $instructions, array $messages, array $tools): ModelTurn
    {
        $last = end($messages);
        if (is_array($last['content'])) {
            return new ModelTurn('Test mode: here is what I found.');
        }
        $said = (string) $last['content'];
        $names = array_column($tools, 'name');
        $open = preg_match('/Form open: (\w+)/', $said, $found) === 1 ? $found[1] : null;
        $words = trim((string) preg_replace('/^\[Form open:.*?\]\s*/s', '', $said));
        $form = preg_match('/\b(new|create|need|want)\b/i', $words) === 1 && preg_match('/\b(project|ticket)\b/i', $words, $kind) === 1 ? strtolower($kind[1]) : $open;

        if ($form !== null && in_array('fill_form', $names, true)) {
            $title = mb_substr(ucfirst(implode(' ', array_slice(preg_split('/\s+/', $words) ?: [], 0, 7))), 0, 160);

            return $this->call('fill_form', ['form' => $form, 'title' => $title, 'description' => $words, 'priority' => 'normal'], 'Test mode: I filled in what I could.');
        }
        $question = match (true) {
            str_contains($instructions, 'an employee of the company') => 'employee_today',
            str_contains($instructions, 'an administrator of the company') => 'admin_platform_overview',
            str_contains($instructions, 'agency client') => 'client_today',
            default => 'owner_today',
        };

        return $this->call('look_up', ['question' => $question]);
    }

    /** @param  array<string, mixed>  $input */
    private function call(string $name, array $input, string $text = ''): ModelTurn
    {
        $call = ['id' => 'toolu_test', 'name' => $name, 'input' => $input];

        return new ModelTurn($text, [$call], [['type' => 'tool_use'] + $call]);
    }
}
