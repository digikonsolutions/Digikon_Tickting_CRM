<?php

namespace Tests\Feature;

use App\Services\Assistant\ChatEval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The saved chat test set, rules half: every case that says how the rules route a message is checked, for every role. */
class ChatEvalTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_rules_route_every_saved_message_as_expected(): void
    {
        config(['ai.enabled' => false, 'ai.driver' => 'none']);
        $eval = app(ChatEval::class);
        $people = $eval->people();

        $failures = [];
        $checked = 0;
        foreach ($eval->cases() as $case) {
            if (! isset($case['rules'])) {
                continue;
            }
            $checked++;
            foreach ($eval->rulesProblems($people[$case['role']], $case) as $problem) {
                $failures[] = "{$case['id']} ({$case['role']}: \"{$case['say']}\"): {$problem}";
            }
        }

        $this->assertGreaterThan(30, $checked);
        $this->assertSame([], $failures, "The rules no longer route these saved messages as expected:\n".implode("\n", $failures));
    }

    public function test_every_case_is_well_formed_and_ids_are_unique(): void
    {
        $cases = app(ChatEval::class)->cases();
        $ids = array_column($cases, 'id');

        $this->assertSame(array_unique($ids), $ids, 'Case ids must be unique.');
        foreach ($cases as $case) {
            $this->assertContains($case['role'], ['admin', 'employee', 'owner', 'client'], $case['id']);
            $this->assertNotSame('', trim($case['say']), $case['id']);
            $this->assertTrue(isset($case['rules']) || isset($case['ai']), "{$case['id']} checks nothing.");
            if (isset($case['rules'])) {
                $this->assertContains($case['rules']['kind'], ['question', 'help', 'flow', 'ticket', 'greeting', 'refuse', 'unknown'], $case['id']);
            }
            if (isset($case['ai']['tool'])) {
                $this->assertContains($case['ai']['tool'], ['look_up', 'how_to', 'fill_form'], $case['id']);
            }
        }
        // Each role has saved cases for both halves.
        foreach (['admin', 'employee', 'owner', 'client'] as $role) {
            $own = app(ChatEval::class)->cases($role);
            $this->assertNotEmpty(array_filter($own, fn ($c) => isset($c['rules'])), "{$role} has no rules cases");
            $this->assertNotEmpty(array_filter($own, fn ($c) => isset($c['ai'])), "{$role} has no AI cases");
        }
    }
}
