<?php

namespace App\Services\Ai;

use Illuminate\Support\Str;

/**
 * Stands in for a real AI while the prompt assistants are built and tried: plain rules, no network, no cost. It only
 * understands a few fixed wordings, for example "Add Sara Khan [email] in design, full time" or, one per line,
 * "create list X", "create task X for NAME due 2026-12-10", "assign X to NAME", "approve X", "send back X: reason".
 */
class FakePromptWriter implements PromptWriter
{
    public function ready(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function write(string $instructions, array $request, array $schema): WriterReply
    {
        return new WriterReply($request['task'] === 'employee' ? $this->employee((string) $request['prompt']) : $this->team($request));
    }

    /** @return array<string, mixed> */
    private function employee(string $prompt): array
    {
        preg_match('/\b(?i:add|hire|create|new employee|named|called)\s+(?:(?i:an?|new|employee|named|called)\s+)*(\p{Lu}[\p{L}\'\-]*(?:\s+\p{Lu}[\p{L}\'\-]*){0,3})/u', $prompt, $name);
        preg_match('/\b(design|web|ghl|ads|software|qa)\b/i', $prompt, $department);
        preg_match('/\b(full[ \-]time|part[ \-]time|contract)\b/i', $prompt, $type);
        preg_match('/\b(?:start(?:s|ing)?|join(?:s|ing)?)\s+(?:on\s+)?(\d{4}-\d{2}-\d{2})/i', $prompt, $join);
        preg_match('/\bskills?\s*:?\s+([^.;\n\[]+)/i', $prompt, $skills);
        preg_match('/\b(\d{1,2})\s*(?:h|hours?)\s*(?:a|per|\/)\s*week/i', $prompt, $weekly);
        preg_match('/\bas an?\s+([^,.;\n\[]+?)(?=\s+(?:in|from|starting|joining)\b|[,.;\n]|$)/i', $prompt, $headline);
        preg_match('/\b(?:from|city)\s+(\p{Lu}\p{L}+)/u', $prompt, $city);
        preg_match_all('/\[EMAIL_\d+\]/', $prompt, $emails);
        preg_match_all('/\[PHONE_\d+\]/', $prompt, $phones);

        return [
            'name' => $name[1] ?? '', 'email' => $emails[0][0] ?? '', 'personal_email' => $emails[0][1] ?? '',
            'phone' => $phones[0][0] ?? '', 'whatsapp' => '', 'city' => $city[1] ?? '', 'headline' => isset($headline[1]) ? Str::ucfirst(trim($headline[1])) : '',
            'department' => isset($department[1]) ? strtolower($department[1]) : '',
            'employment_type' => isset($type[1]) ? str_replace([' ', '-'], '_', strtolower($type[1])) : '',
            'employment_status' => '', 'availability' => '',
            'join_date' => $join[1] ?? '', 'probation_end_date' => '', 'contract_end_date' => '',
            'weekly_capacity_hours' => (int) ($weekly[1] ?? 0),
            'skills' => array_values(array_map(fn (string $skill): array => ['name' => trim($skill), 'level' => 'intermediate'],
                array_filter(preg_split('/,|\band\b/i', $skills[1] ?? '') ?: [], fn (string $s): bool => trim($s) !== ''))),
            'questions' => [],
        ];
    }

    /** @param  array<string, mixed>  $request @return array<string, mixed> */
    private function team(array $request): array
    {
        $steps = [];
        $questions = [];
        foreach (preg_split('/\n|;|\bthen\b/i', (string) $request['prompt']) ?: [] as $line) {
            $line = trim($line, " \t\r.,");
            if ($line === '') {
                continue;
            }
            $step = $this->step($line, $request);
            if ($step === null) {
                $questions[] = 'Test mode did not understand: '.mb_substr($line, 0, 80);
            } else {
                $steps[] = $step;
            }
        }

        return ['steps' => $steps, 'questions' => $questions];
    }

    /** @param  array<string, mixed>  $request @return array<string, mixed>|null */
    private function step(string $line, array $request): ?array
    {
        $blank = [
            'action' => '', 'task_id' => 0, 'list_id' => 0, 'list_name' => '', 'title' => '', 'description' => '', 'assignee_ids' => [], 'remove_assignee_ids' => [],
            'start_date' => '', 'due_date' => '', 'priority' => '', 'estimate_hours' => 0, 'status' => '', 'blocked_reason' => '', 'text' => '', 'checklist' => [],
        ];
        if (preg_match('/^(?:create|add|new)\s+(?:a\s+)?list\s+(.+)$/i', $line, $found)) {
            return ['action' => 'create_list', 'list_name' => trim($found[1], ' "\'')] + $blank;
        }
        $people = [];
        foreach ($request['members'] as $member) {
            $first = explode(' ', $member['name'])[0];
            if (preg_match('/\b(?:for|to|assign)\s+'.preg_quote($first, '/').'\b/iu', $line)) {
                $people[] = $member['id'];
            }
        }
        preg_match('/\bdue\s+(\d{4}-\d{2}-\d{2})/i', $line, $due);
        preg_match('/\b(low|normal|high|urgent)\b(?:\s+priority)?/i', $line, $priority);
        preg_match('/\b(\d+(?:\.\d+)?)\s*(?:h|hours?)\b/i', $line, $hours);
        $details = ['assignee_ids' => $people, 'due_date' => $due[1] ?? '', 'priority' => strtolower($priority[1] ?? ''), 'estimate_hours' => (float) ($hours[1] ?? 0)];

        if (preg_match('/^(?:create|add|new)\s+(?:a\s+)?task\s+(.+?)(?=\s+(?:for|due|in list|priority|low|normal|high|urgent)\b|\s+\d+(?:\.\d+)?\s*h|,|$)/i', $line, $found)) {
            preg_match('/\bin list\s+(.+?)(?=\s+(?:for|due)\b|,|$)/i', $line, $listName);

            return ['action' => 'create_task', 'title' => Str::ucfirst(trim($found[1], ' "\'')), 'list_name' => trim($listName[1] ?? '')] + $details + $blank;
        }
        // The task named in the line: the longest title it contains.
        $task = collect($request['tasks'])->filter(fn (array $t): bool => mb_stripos($line, $t['title']) !== false)->sortByDesc(fn (array $t): int => mb_strlen($t['title']))->first();
        if ($task === null) {
            return null;
        }
        $on = ['task_id' => $task['id']];
        if (preg_match('/^approve\b/i', $line)) {
            return ['action' => 'approve'] + $on + $blank;
        }
        $after = trim((string) preg_replace('/^[^:]*:/', '', $line));
        if (preg_match('/^send\s+back\b/i', $line)) {
            return ['action' => 'send_back', 'text' => str_contains($line, ':') ? $after : ''] + $on + $blank;
        }
        if (preg_match('/^comment\b/i', $line)) {
            return ['action' => 'comment', 'text' => $after] + $on + $blank;
        }
        if (preg_match('/^checklist\b/i', $line)) {
            return ['action' => 'add_checklist', 'checklist' => array_values(array_filter(array_map('trim', explode(',', $after))))] + $on + $blank;
        }
        $status = '';
        if (preg_match('/\b(to do|in progress|in review|blocked|done)\b/i', $line, $word)) {
            $status = ['to do' => 'todo', 'in progress' => 'in_progress', 'in review' => 'in_review', 'blocked' => 'blocked', 'done' => 'done'][strtolower($word[1])];
        }
        if ($status === '' && $people === [] && ($due[1] ?? '') === '' && ($priority[1] ?? '') === '' && ! isset($hours[1])) {
            return null;
        }

        return ['action' => 'update_task', 'status' => $status, 'blocked_reason' => $status === 'blocked' && str_contains($line, ':') ? $after : ''] + $details + $on + $blank;
    }
}
