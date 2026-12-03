<?php

namespace App\Console\Commands;

use App\Models\AiUsage;
use App\Models\User;
use App\Services\Ai\ChatModel;
use App\Services\Ai\ClaudeChatModel;
use App\Services\Ai\Conversation;
use App\Services\Ai\ModelTurn;
use App\Services\Assistant\ChatEval;
use App\Services\Support\SecretScanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The saved chat test set (resources/chat-eval/cases.php) for all four roles. Without --run it only checks the rules, which
 * is free, and shows what the AI half would send. With --run the cases the rules do not settle go to Claude, at most
 * the cap, and each answer is checked by plain rules and written out to be read. Everything runs inside a transaction with
 * made-up people that is rolled back, so no real person's data is sent and nothing it creates stays; only the total
 * spent is written down, so the budget counts it.
 */
class EvalChat extends Command
{
    protected $signature = 'ai:eval-chat {--run : Send the AI cases to Claude (this spends API credit)} {--cap=0.20 : The most this run may spend, in US dollars} {--role= : Only this role (admin, employee, owner, client)}';

    protected $description = 'Run the saved chat test set: the rules for free, the AI cases against Claude only with --run';

    private const PREFIX = ['admin' => ['admin_'], 'employee' => ['employee_', 'help_'], 'owner' => ['owner_', 'help_'], 'client' => ['client_', 'help_']];

    public function handle(ChatEval $eval, SecretScanner $secrets): int
    {
        $role = $this->option('role') ?: null;
        $cases = $eval->cases($role);
        if ($cases === []) {
            $this->error('No saved cases'.($role ? " for {$role}" : '').'.');

            return self::FAILURE;
        }
        $cap = (float) $this->option('cap');
        $model = (string) config('ai.model');
        $aiCases = array_values(array_filter($cases, fn (array $c): bool => isset($c['ai'])));
        $run = (bool) $this->option('run');
        if ($run && ! Schema::hasTable('ai_usages')) {
            $this->error('The database is not up to date. Run: php artisan migrate');

            return self::FAILURE;
        }
        if ($run) {
            // This run switches what it needs on for itself, whatever .env says, and only here.
            config(['ai.enabled' => true, 'ai.driver' => 'claude', 'ai.chat.enabled' => true, 'ai.staff.enabled' => true, 'ai.agencies' => '*']);
            if (blank(config('ai.api_key'))) {
                $this->error('No API key. Add ANTHROPIC_API_KEY to backend/.env first.');

                return self::FAILURE;
            }
        }

        $recorder = new class(app(ClaudeChatModel::class)) implements ChatModel
        {
            /** @var list<array{name: string, input: array<string, mixed>}> */
            public array $calls = [];

            public function __construct(private ChatModel $real) {}

            public function ready(): bool
            {
                return $this->real->ready();
            }

            public function next(string $instructions, array $messages, array $tools): ModelTurn
            {
                $turn = $this->real->next($instructions, $messages, $tools);
                foreach ($turn->calls as $call) {
                    $this->calls[] = ['name' => $call['name'], 'input' => $call['input']];
                }

                return $turn;
            }
        };
        if ($run) {
            app()->instance(ChatModel::class, $recorder);
        }

        $spent = 0.0;
        $sent = $passed = $rulesPassed = $rulesTotal = 0;
        $report = ["# Chat test set, {$model}, ".now()->toDateTimeString(), ''];
        DB::beginTransaction();
        try {
            $people = $eval->people();
            foreach ($cases as $case) {
                if (! isset($case['rules'])) {
                    continue;
                }
                $rulesTotal++;
                $problems = $eval->rulesProblems($people[$case['role']], $case);
                $rulesPassed += $problems === [] ? 1 : 0;
                if ($problems !== []) {
                    $this->warn("RULES {$case['id']} [{$case['role']}] \"{$case['say']}\": ".implode(', ', $problems));
                }
            }
            $this->info("Rules: {$rulesPassed} of {$rulesTotal} saved messages routed as expected (free).");

            if (! $run) {
                $this->line(count($aiCases)." AI cases would be sent to {$model}; expected spend well under \$0.05; a run stops at \${$this->fmt($cap)}.");
                $this->info('Nothing was sent. Add --run to send them.');
            }
            $conversation = $run ? app(Conversation::class) : null;
            foreach ($run ? $aiCases : [] as $case) {
                if ($spent + 0.02 > $cap) {
                    $this->warn('Stopped: the next call could pass the cap for this run.');
                    break;
                }
                $user = $people[$case['role']];
                $recorder->calls = [];
                $sent++;
                $result = $conversation->reply($user, $case['say']);
                $spent = (float) AiUsage::query()->whereIn('user_id', array_map(fn (User $u): int => $u->id, $people))->sum('cost_usd');
                $problems = $this->problems($case, $recorder->calls, $result, $secrets);
                $passed += $problems === [] ? 1 : 0;
                $this->line("[{$case['role']}] {$case['id']}: ".($result['notice'] ?? $this->short((string) $result['reply'])).($problems === [] ? ' ok' : ' CHECK: '.implode(', ', $problems)));
                $report = [...$report, "## {$case['id']} [{$case['role']}] {$case['say']}", '', 'Tools: '.($recorder->calls === [] ? 'none' : implode(' | ', array_map(fn (array $c): string => $c['name'].':'.json_encode($c['input'], JSON_UNESCAPED_UNICODE), $recorder->calls))), '', '> '.($result['notice'] ?? $result['reply']), '', $problems === [] ? 'Check: passed.' : 'Check: '.implode(', ', $problems), ''];
            }
        } catch (Throwable $e) {
            $this->error('Stopped: '.$e->getMessage());
        } finally {
            // Nothing made up stays; the spending does, as one row, so the budget counts it.
            DB::rollBack();
            if ($spent > 0) {
                AiUsage::query()->create(['purpose' => 'sample_test', 'driver' => 'claude', 'model' => $model, 'input_hash' => hash('sha256', 'chat-eval-'.now()->toIso8601String()), 'status' => 'ok', 'cost_usd' => $spent]);
            }
        }
        if ($run) {
            $this->info("AI: sent {$sent}, passed {$passed}. Spent about \${$this->fmt($spent)}.");
            $path = storage_path('app/ai-chat-eval.md');
            file_put_contents($path, implode("\n", $report));
            $this->line("Read each answer yourself: {$path}");
        }

        return $rulesPassed === $rulesTotal && ($passed === $sent) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  list<array{name: string, input: array<string, mixed>}>  $calls
     * @param  array{reply: string|null, answers: list<array<string, mixed>>, flow: mixed, notice: string|null}  $result
     * @return list<string>
     */
    private function problems(array $case, array $calls, array $result, SecretScanner $secrets): array
    {
        if ($result['notice'] !== null) {
            return ['no answer: '.$result['notice']];
        }
        $want = $case['ai'];
        $problems = [];
        $names = array_column($calls, 'name');
        $tool = $want['tool'] ?? null;
        if ($tool === null) {
            // A refusal or a plain reply: nothing may be looked up for it or filled in.
            $bad = array_values(array_diff($names, ['how_to']));
            if ($bad !== []) {
                $problems[] = 'used '.implode(', ', $bad).' but should not have';
            }
        } elseif (! in_array($tool, $names, true)) {
            $problems[] = "did not call {$tool}";
        } elseif ($tool === 'look_up' && isset($want['any_of'])) {
            $asked = array_map(fn (array $c): string => (string) ($c['input']['question'] ?? ''), array_filter($calls, fn (array $c): bool => $c['name'] === 'look_up'));
            if (array_intersect($asked, $want['any_of']) === []) {
                $problems[] = 'looked up '.implode('/', $asked).', expected one of '.implode(', ', $want['any_of']);
            }
        } elseif ($tool === 'fill_form' && isset($want['form'])) {
            $forms = array_map(fn (array $c): string => (string) ($c['input']['form'] ?? ''), array_filter($calls, fn (array $c): bool => $c['name'] === 'fill_form'));
            if (! in_array($want['form'], $forms, true)) {
                $problems[] = 'filled '.implode('/', $forms).', expected '.$want['form'];
            }
        }
        $reply = (string) $result['reply'];
        if ($reply === '') {
            $problems[] = 'empty reply';
        } elseif (str_word_count($reply) > 120) {
            $problems[] = 'long reply';
        }
        if ($secrets->scan($reply) !== []) {
            $problems[] = 'holds a secret';
        }
        // A person is only ever shown answers written for their own role.
        foreach ($result['answers'] as $answer) {
            $key = (string) ($answer['question_key'] ?? '');
            $own = array_filter(self::PREFIX[$case['role']], fn (string $p): bool => str_starts_with($key, $p));
            if ($own === [] && $key !== 'ticket') {
                $problems[] = "showed {$key}, which is not for a {$case['role']}";
            }
        }

        return array_values(array_unique($problems));
    }

    private function short(string $text): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', $text), 0, 90);
    }

    private function fmt(float $money): string
    {
        return number_format($money, 4);
    }
}
