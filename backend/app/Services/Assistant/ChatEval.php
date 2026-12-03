<?php

namespace App\Services\Assistant;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\User;

/**
 * The saved chat test set (resources/chat-eval/cases.php) and how one case is judged. The rules half is free and runs in
 * the test suite; the AI half is judged by `php artisan ai:eval-chat --run`.
 */
class ChatEval
{
    public function __construct(private Chat $chat) {}

    /** @return list<array<string, mixed>> */
    public function cases(?string $role = null): array
    {
        $cases = require resource_path('chat-eval/cases.php');

        return array_values(array_filter($cases, fn (array $case): bool => $role === null || $case['role'] === $role));
    }

    /**
     * Made-up people, one per role. Nothing here is real. @return array<string, User>
     */
    public function people(): array
    {
        $agency = Agency::query()->create(['name' => 'Eval Agency', 'ticket_prefix' => 'EVAL']);

        return [
            'admin' => User::factory()->create(['role' => Role::Admin, 'agency_id' => null, 'name' => 'Eval Admin']),
            'employee' => User::factory()->create(['role' => Role::Employee, 'agency_id' => null, 'name' => 'Eval Employee']),
            'owner' => User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'name' => 'Eval Owner']),
            'client' => User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $agency->id, 'name' => 'Eval Client']),
        ];
    }

    /**
     * What the rules did with a case, compared with what it should do. Empty when it did the right thing. Cases with no
     * "rules" part are for the AI only and are not judged here.
     *
     * @param  array<string, mixed>  $case
     * @return list<string>
     */
    public function rulesProblems(User $user, array $case): array
    {
        if (! isset($case['rules'])) {
            return [];
        }
        $want = $case['rules'];
        $result = $this->chat->reply($user, $case['say']);
        // An answer comes first: a how-to answer carries a button that starts its flow, but it is still a how-to answer.
        $kind = match (true) {
            ($result['answer']['question_key'] ?? null) === 'ticket' => 'ticket',
            str_starts_with((string) ($result['answer']['question_key'] ?? ''), 'help_') => 'help',
            $result['answer'] !== null => 'question',
            $result['flow'] !== null => 'flow',
            ! $result['understood'] => 'unknown',
            $result['reply'] === Chat::GREETING || $result['reply'] === Chat::EMPLOYEE_GREETING => 'greeting',
            in_array($result['reply'], [Chat::READ_ONLY, Chat::EMPLOYEE_READ_ONLY], true) => 'refuse',
            default => 'other',
        };
        $problems = [];
        if ($kind !== $want['kind']) {
            $problems[] = "expected {$want['kind']}, got {$kind}";
        }
        if (isset($want['key'])) {
            $got = $result['answer']['question_key'] ?? $result['flow']['key'] ?? null;
            if ($got !== $want['key']) {
                $problems[] = "expected {$want['key']}, got ".($got ?? 'nothing');
            }
        }

        return $problems;
    }
}
