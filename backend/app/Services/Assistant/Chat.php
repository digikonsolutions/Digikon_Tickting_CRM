<?php

namespace App\Services\Assistant;

use App\Enums\Role;
use App\Models\User;
use App\Support\Words;

/**
 * Typed messages to the assistant, understood by plain rules (config/chatbot.php and config/assistant_bot.php): no AI,
 * nothing leaves the system, nothing is stored and nothing is changed. A message becomes one of the asker's own preset
 * questions (which AssistantService checks again), a lookup of a ticket they may open, a how-to answer, or an offer to
 * start a flow, which the person then fills in and sends themselves.
 */
class Chat
{
    public const READ_ONLY = 'I cannot change, assign, approve or delete anything. Please use the normal screens for that. I can create these for you.';

    public const GREETING = 'Ask me about today, tickets, projects or your team, type a ticket ID, or tell me what you want to create.';

    public const STARTING = 'Let us do it. Answer a few questions and check everything before it is created.';

    public const UNKNOWN = 'I did not understand that. Pick a question below, or ask in other words.';

    public const WHICH = 'I am not sure which one you mean. Pick one below.';

    public const EMPLOYEE_READ_ONLY = 'I only show your own work. To change a ticket, use the buttons on the ticket itself.';

    public const EMPLOYEE_GREETING = 'Ask me about your day, your tickets, deadlines or hours, or type a ticket ID.';

    private const ROLES = [Role::AgencyOwner, Role::AgencyClient];

    public function __construct(private AssistantService $assistant, private TicketLookup $tickets, private BotProfile $profile) {}

    /** Agency owners and clients, and our own administrators and employees (who ask about the platform or their own work, by rules only). */
    public function offeredTo(User $user): bool
    {
        return $user->role === Role::Admin || $user->role === Role::Employee || $this->agencyUser($user);
    }

    /**
     * Who may reach the AI conversation paths at all: agency owners and clients, and our own administrators and employees.
     * Whether the AI is actually switched on for them is decided by AiAccess.
     */
    public function aiUser(User $user): bool
    {
        return $this->agencyUser($user) || ($user->agency_id === null && in_array($user->role, [Role::Admin, Role::Employee], true));
    }

    /** Agency owners and clients: the people the agency-level AI helpers serve. */
    public function agencyUser(User $user): bool
    {
        return in_array($user->role, self::ROLES, true) && $user->agency_id !== null;
    }

    /**
     * "understood" is false only when the rules found nothing at all or could not choose. "flow" names something to
     * create: started at once when there is no answer beside it, offered as a button when there is.
     *
     * @return array{understood: bool, answer: array<string, mixed>|null, reply: string|null, suggestions: list<array{key: string, label: string}>, flow: array{key: string, title: string, prefill: array<string, string>}|null}
     */
    public function reply(User $user, string $message): array
    {
        $words = $this->words($message);

        $employee = $user->role === Role::Employee;
        if ($words === [] || $this->isGreeting($words)) {
            return $this->result(reply: $employee ? self::EMPLOYEE_GREETING : self::GREETING, suggestions: $this->starters($user));
        }
        if ($this->isChange($words)) {
            return $this->result(reply: $employee ? self::EMPLOYEE_READ_ONLY : self::READ_ONLY, suggestions: $this->starters($user));
        }
        // An agency's own ticket by its ID; our administrators open tickets in the support queue instead.
        if ($user->role !== Role::Admin && preg_match('/\b([A-Za-z]{2,10}-\d{1,7})\b/', $message, $found) === 1) {
            return $this->result(answer: $this->ticket($user, $found[1]));
        }

        $asksHow = in_array('how', $words, true);
        $help = $this->best($words, $this->helpFor($user));
        // "How do I create a ticket?" is a question about it, not an order to start one.
        if ($asksHow && $help !== null) {
            return $this->help($user, $help);
        }
        if (! $asksHow) {
            $flow = $this->best($words, $this->flowsFor($user));
            if ($flow !== null) {
                return $this->result(reply: self::STARTING, flow: $this->flow($flow, $message));
            }
        }

        $choices = $this->choices($user);
        $scores = array_intersect_key($this->scores($words, config('chatbot.rules', [])), $choices);
        $named = $this->employeeNamed($user, $words);

        if ($scores === []) {
            if ($help !== null) {
                return $this->help($user, $help);
            }

            // Only an employee's name: how busy that person is.
            return $named !== null && isset($choices['owner_employee_capacity'])
                ? $this->result(answer: $this->answer($user, 'owner_employee_capacity', $message))
                : $this->result(understood: false, reply: self::UNKNOWN, suggestions: $this->starters($user));
        }

        $best = array_keys($scores, max($scores), true);
        // "today" beside a real topic ("who is busy today") only says when: the topic wins.
        $topics = array_values(array_filter($best, fn (string $key): bool => ! str_ends_with($key, '_today')));
        $best = $topics === [] ? $best : $topics;
        // "How many hours has Ann used" or "what did Ann do today" is about that person's work, not the plan or the day.
        if ($named !== null && isset($choices['owner_employee_capacity']) && array_intersect($best, ['owner_contract', 'owner_today']) !== []) {
            $best = ['owner_employee_capacity'];
        }
        if (count($best) > 1) {
            return $this->result(understood: false, reply: self::WHICH, suggestions: $this->labelled($choices, $best));
        }

        return $this->result(answer: $this->answer($user, $best[0], $message));
    }

    /** Whether the rules answer this exactly, so no AI is needed: a greeting, a ticket ID alone, or a preset question. */
    public function isFree(User $user, string $message): bool
    {
        $words = $this->words($message);
        // A request to change something ("delete the ticket") is refused by the rules, never taken to the model, which
        // could only waste a use and might fill a form for it.
        if ($words === [] || $this->isGreeting($words) || $this->isChange($words) || preg_match('/^\s*[A-Za-z]{2,10}-\d{1,7}\s*[?.]?\s*$/', $message) === 1) {
            return true;
        }

        return collect($this->choices($user))->contains(fn (string $label): bool => $this->words($label) === $words);
    }

    /**
     * The reply for one of intents(), already chosen: a preset question, a how-to answer or a flow.
     *
     * @return array<string, mixed>
     */
    public function respond(User $user, string $key, string $message): array
    {
        if (str_starts_with($key, 'flow_')) {
            return $this->result(reply: self::STARTING, flow: $this->flow(substr($key, 5), $message));
        }
        $help = $this->helpFor($user);

        return isset($help[$key]) ? $this->help($user, $key) : $this->result(answer: $this->answer($user, $key, $message));
    }

    /** One preset question, with the employee filled in when the message names one. @return array<string, mixed> */
    public function answer(User $user, string $key, string $message): array
    {
        $params = [];
        if ($key === 'owner_employee_capacity') {
            $named = $this->employeeNamed($user, $this->words($message));
            if ($named !== null) {
                $params['employee_id'] = $named;
            }
        }

        return $this->assistant->ask($user, $key, $params);
    }

    /** The preset questions this person may ask. @return array<string, string> key => label */
    public function choices(User $user): array
    {
        $questions = array_merge(...array_column($this->assistant->questions($user)['categories'], 'questions'));

        return array_column($questions, 'label', 'key');
    }

    /** Everything a message of this person can mean. @return array<string, string> key => label */
    public function intents(User $user): array
    {
        $intents = $this->choices($user);
        foreach ($this->helpFor($user) as $key => $topic) {
            $intents[$key] = $topic['title'];
        }
        foreach ($this->flowsFor($user) as $key => $flow) {
            $intents["flow_{$key}"] = $flow['title'];
        }

        return $intents;
    }

    /** @return list<array{key: string, label: string}> */
    public function starters(User $user): array
    {
        $choices = $this->choices($user);
        $first = match ($user->role) {
            Role::Admin => ['admin_platform_overview', 'admin_on_call', 'admin_urgent_unanswered', 'admin_sla_risk'],
            Role::AgencyClient => ['client_today', 'client_my_projects', 'client_needs_my_input', 'client_overdue_tickets'],
            Role::Employee => ['employee_today', 'employee_attention', 'employee_deadlines', 'employee_waiting'],
            default => ['owner_today', 'owner_overdue_tickets', 'owner_employee_capacity', 'owner_contract'],
        };

        return $this->labelled($choices, $first);
    }

    /** @return array<string, array<string, mixed>> */
    private function flowsFor(User $user): array
    {
        if ($user->role === Role::Admin) {
            return [];
        }

        return array_filter(config('assistant_bot.flows', []), fn (array $f): bool => in_array($user->role->value, $f['roles'], true));
    }

    /** @return array<string, array<string, mixed>> */
    private function helpFor(User $user): array
    {
        // The how-to answers are written for agencies; employees get the topics written for them ("roles" names them).
        if ($user->role === Role::Admin) {
            return [];
        }
        $employee = $user->role === Role::Employee;

        return array_filter(config('assistant_bot.help', []), fn (array $t): bool => isset($t['roles']) ? in_array($user->role->value, $t['roles'], true) : ! $employee);
    }

    /**
     * @param  array<string, string>  $choices
     * @param  list<string>  $keys
     * @return list<array{key: string, label: string}>
     */
    private function labelled(array $choices, array $keys): array
    {
        return array_values(array_map(
            fn (string $key): array => ['key' => $key, 'label' => $choices[$key]],
            array_filter($keys, fn (string $key): bool => isset($choices[$key]))
        ));
    }

    /**
     * Each entry's best matching rule, counted in words. Entries with no matching rule are left out.
     *
     * @param  list<string>  $words
     * @param  array<string, list<string>>  $ruleSets
     * @return array<string, int>
     */
    private function scores(array $words, array $ruleSets): array
    {
        $scores = [];
        foreach ($ruleSets as $key => $rules) {
            foreach ($rules as $rule) {
                $needed = $this->words($rule);
                if (array_diff($needed, $words) === []) {
                    $scores[$key] = max($scores[$key] ?? 0, count($needed));
                }
            }
        }

        return $scores;
    }

    /**
     * The flow or help topic whose rule fits best; the one listed first wins a tie.
     *
     * @param  list<string>  $words
     * @param  array<string, array<string, mixed>>  $entries  each with "rules"
     */
    private function best(array $words, array $entries): ?string
    {
        $scores = $this->scores($words, array_map(fn (array $e): array => $e['rules'], $entries));

        return $scores === [] ? null : array_keys($scores, max($scores), true)[0];
    }

    /** @return array{key: string, title: string, prefill: array<string, string>} */
    private function flow(string $key, string $message): array
    {
        // "create a ticket for the booking form" already says what it is about.
        $prefill = [];
        if (preg_match('/\b(?:ticket|task|project)\s+(?:for|about|to|:|-)\s*(.{3,})$/iu', trim($message), $found) === 1) {
            $subject = trim($found[1], " \t.!?");
            $prefill['title'] = mb_substr(mb_strtoupper(mb_substr($subject, 0, 1)).mb_substr($subject, 1), 0, 160);
        }

        return ['key' => $key, 'title' => (string) config("assistant_bot.flows.{$key}.title"), 'prefill' => $prefill];
    }

    /** @return array<string, mixed> */
    private function help(User $user, string $key): array
    {
        $topic = $this->helpFor($user)[$key];
        $blocks = [['type' => 'text', 'text' => str_replace('{support_hours}', $this->profile->supportHours(), $topic['text']), 'tone' => 'info']];
        if (isset($topic['link'])) {
            $blocks[] = ['type' => 'list', 'title' => '', 'empty' => null, 'items' => [['title' => $topic['link'][0], 'href' => $topic['link'][1]]]];
        }
        $flow = isset($topic['flow'], $this->flowsFor($user)[$topic['flow']]) ? $this->flow($topic['flow'], '') : null;

        return $this->result(answer: [
            'question_key' => $key, 'title' => $topic['title'], 'generated_at' => now()->toIso8601String(), 'blocks' => $blocks, 'empty_message' => null,
        ], flow: $flow);
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return Words::of($text);
    }

    /** @param  list<string>  $words */
    private function isGreeting(array $words): bool
    {
        $said = implode(' ', $words);

        return collect(config('chatbot.greetings', []))->contains(fn (string $g): bool => implode(' ', $this->words($g)) === $said);
    }

    /** @param  list<string>  $words */
    private function isChange(array $words): bool
    {
        $polite = $this->words(implode(' ', config('chatbot.polite', [])));
        foreach ($words as $word) {
            if (! in_array($word, $polite, true)) {
                return in_array($word, config('assistant_bot.never_does', []), true);
            }
        }

        return false;
    }

    /**
     * The one held employee the message names, by full name or by a first name no one else has.
     *
     * @param  list<string>  $words
     */
    private function employeeNamed(User $user, array $words): ?int
    {
        if ($user->role !== Role::AgencyOwner) {
            return null;
        }
        $said = ' '.implode(' ', $words).' ';
        $people = collect(OwnerAnswers::heldEmployees($user))->map(fn (array $p): array => ['id' => $p['value'], 'name' => $this->words($p['label'])]);

        $full = $people->filter(fn (array $p): bool => $p['name'] !== [] && str_contains($said, ' '.implode(' ', $p['name']).' '));
        if ($full->count() === 1) {
            return $full->first()['id'];
        }
        $first = $people->filter(fn (array $p): bool => mb_strlen($p['name'][0] ?? '') >= 3 && in_array($p['name'][0], $words, true));

        return $first->count() === 1 ? $first->first()['id'] : null;
    }

    /** @return array<string, mixed> */
    private function ticket(User $user, string $reference): array
    {
        $found = $this->tickets->answer($reference, $user, []);

        return [
            'question_key' => 'ticket',
            'title' => $found['title'],
            'generated_at' => now()->toIso8601String(),
            'blocks' => $found['blocks'],
            'empty_message' => $found['empty_message'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $answer
     * @param  list<array{key: string, label: string}>  $suggestions
     * @param  array{key: string, title: string, prefill: array<string, string>}|null  $flow
     * @return array<string, mixed>
     */
    private function result(bool $understood = true, ?array $answer = null, ?string $reply = null, array $suggestions = [], ?array $flow = null): array
    {
        return ['understood' => $understood, 'answer' => $answer, 'reply' => $reply, 'suggestions' => $suggestions, 'flow' => $flow];
    }
}
