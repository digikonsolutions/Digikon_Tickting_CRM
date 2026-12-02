<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Services\Assistant\BotProfile;
use App\Services\Assistant\Chat;
use App\Services\Support\SecretScanner;

/**
 * What the model may do in a conversation, always as the signed-in person: look up their own work, read a how-to, and
 * fill in a form for them to check. There is no tool that changes anything. Whatever the model sends is checked here
 * and by the code that runs it.
 */
class ConversationTools
{
    public function __construct(private Chat $chat, private BotProfile $profile, private FormFill $forms, private SecretScanner $secrets) {}

    /** @return list<array{name: string, description: string, inputSchema: array<string, mixed>}> */
    public function definitions(User $user): array
    {
        $questions = $this->chat->choices($user);
        $help = $this->helpTopics($user);
        $forms = array_column($this->profile->actions($user), 'key');
        $text = ['type' => 'string'];
        $number = ['type' => 'number'];

        $tools = [
            [
                'name' => 'look_up',
                'description' => 'Look up this person\'s own work, live. Questions: '.$this->listed($questions).($forms === [] ? '.' : '. For one employee\'s workload, also give their name.'),
                'inputSchema' => ['type' => 'object', 'properties' => ['question' => ['type' => 'string', 'enum' => array_keys($questions)], 'employee' => $text], 'required' => ['question']],
            ],
            [
                'name' => 'find_ticket',
                'description' => 'Look up one ticket by its ID, such as ABC-12.',
                'inputSchema' => ['type' => 'object', 'properties' => ['reference' => $text], 'required' => ['reference']],
            ],
            [
                'name' => 'how_to',
                'description' => 'How this app works. Topics: '.$this->listed($help).'.',
                'inputSchema' => ['type' => 'object', 'properties' => ['topic' => ['type' => 'string', 'enum' => array_keys($help)]], 'required' => ['topic']],
            ],
        ];
        // Our own staff are offered no forms, so the tool is left out rather than offered with nothing to choose.
        if ($forms === []) {
            return $tools;
        }

        return [...$tools,
            [
                'name' => 'fill_form',
                'description' => 'Fill in a form for the person to check and send, as soon as they want something, even with details missing. Choose the form: '
                    .'ticket = a fix, change or addition on work they already have (they name a project or site, or give hours or a priority), also when something there stopped working. Fields: project, title, description, hours (how long the work should take), priority. '
                    .'project = something new to be built. Fields: description, service, details, title, employee, priority. '
                    .'support = they ask for support or help, or something live is down or hurting their business and they name no hours or priority. Fields: support_type, title, description, expected_result, details, broken. '
                    .(in_array('request', $forms, true)
                        ? 'request = about their plan with the team. request_type: employee when they want another person (also give role, hours_per_week, duration_weeks), more_hours when they want more hours on the current plan, renewal, or upgrade. Field: message. Roles: '.$this->listed(config('service_catalog.employee_request.roles', [])).'. '
                        : '')
                    .'Give only what the person said or what clearly follows from it; leave out the rest. '.$this->forms->fieldGuide(),
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'form' => ['type' => 'string', 'enum' => $forms],
                    'project' => $text, 'title' => $text, 'description' => $text, 'hours' => $number, 'priority' => ['type' => 'string', 'enum' => ['low', 'normal', 'high', 'urgent']],
                    'service' => $text, 'employee' => $text,
                    'details' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['field' => $text, 'value' => $text], 'required' => ['field', 'value']]],
                    'support_type' => $text, 'expected_result' => $text, 'broken' => ['type' => 'boolean'],
                    'request_type' => $text, 'role' => $text, 'hours_per_week' => $number, 'duration_weeks' => $number, 'message' => $text,
                ], 'required' => ['form']],
            ],
        ];
    }

    /**
     * Runs one tool call. "result" goes back to the model; "answer" is shown to the person; "form" is a filled form.
     *
     * @param  array<string, mixed>  $input
     * @return array{result: string, answer: array<string, mixed>|null, form: array{key: string, title: string, prefill: array<string, mixed>}|null, failed: bool}
     */
    public function run(User $user, string $name, array $input): array
    {
        $said = fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';

        if ($name === 'look_up' && isset($this->chat->choices($user)[$said('question')])) {
            return $this->shown($this->chat->answer($user, $said('question'), $said('employee')));
        }
        if ($name === 'find_ticket' && preg_match('/^[A-Za-z]{2,10}-\d{1,7}$/', $said('reference')) === 1) {
            return $this->shown($this->chat->reply($user, $said('reference'))['answer']);
        }
        if ($name === 'how_to' && isset($this->helpTopics($user)[$said('topic')])) {
            return $this->shown($this->chat->respond($user, $said('topic'), '')['answer']);
        }
        if ($name === 'fill_form') {
            foreach ($this->profile->actions($user) as $action) {
                if ($action['key'] === $said('form')) {
                    $form = ['key' => $action['key'], 'title' => $action['title'], 'prefill' => $this->forms->values($user, $action['key'], $input)];

                    return ['result' => 'The form is shown to the person to check and send.', 'answer' => null, 'form' => $form, 'failed' => false];
                }
            }
        }

        return ['result' => 'That is not available.', 'answer' => null, 'form' => null, 'failed' => true];
    }

    /** @return array<string, string> key => title */
    private function helpTopics(User $user): array
    {
        return array_filter($this->chat->intents($user), fn (string $key): bool => str_starts_with($key, 'help_'), ARRAY_FILTER_USE_KEY);
    }

    /** @param  array<string, string>  $entries */
    private function listed(array $entries): string
    {
        return implode('; ', array_map(fn (string $key, string $label): string => "{$key} = {$label}", array_keys($entries), $entries));
    }

    /**
     * A looked-up answer: shown to the person as it is, and sent to the model without links, cut to size, and not at all
     * when it holds what looks like a password.
     *
     * @param  array<string, mixed>  $answer
     */
    private function shown(array $answer): array
    {
        $blocks = array_map(function (array $block): array {
            if (isset($block['items'])) {
                $block['items'] = array_map(fn (array $item): array => array_diff_key($item, ['href' => true, 'tone' => true, 'band' => true]), $block['items']);
            }

            return array_diff_key($block, ['type' => true, 'tone' => true, 'empty' => true]);
        }, $answer['blocks']);
        $result = (string) json_encode(['title' => $answer['title'], 'nothing' => $answer['empty_message'], 'details' => $blocks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->secrets->scan($result) !== []) {
            $result = 'Not shared with you: it holds what looks like a password. The person can see it below your reply.';
        }

        return ['result' => mb_substr($result, 0, (int) config('ai.chat.result_chars')), 'answer' => $answer, 'form' => null, 'failed' => false];
    }
}
