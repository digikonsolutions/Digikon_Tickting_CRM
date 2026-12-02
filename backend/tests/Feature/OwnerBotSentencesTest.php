<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\User;
use App\Services\Assistant\Chat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the rules understand, for an agency owner, with no AI: a saved set of sentences and what each must become. A
 * sentence that stops working, or starts meaning something else, fails here. Sentences the rules cannot place are listed
 * too, so a change that suddenly "understands" them is noticed (they go to the AI conversation, or to a pick list).
 */
class OwnerBotSentencesTest extends TestCase
{
    use RefreshDatabase;

    private const CHANGE = 'refused: I cannot change anything';

    private const UNKNOWN = 'not understood: pick list';

    /** @return array<string, array{0: string, 1: string}> */
    public static function sentences(): array
    {
        $set = [
            // Preset questions
            'what needs me today' => 'owner_today', 'give me a summary' => 'owner_today',
            'which projects are late' => 'owner_overdue_projects', 'show me blocked tickets' => 'owner_blocked_tickets',
            'which tickets wait for client' => 'owner_waiting_on_client', 'how are we doing' => 'owner_agency_overview',
            'status of my projects' => 'owner_agency_overview', 'how many tickets are done' => 'owner_agency_overview',
            'which client has the most work' => 'owner_client_workload', 'any messages from clients' => 'owner_client_messages',
            'are we on track' => 'owner_at_risk', 'will we miss the deadline' => 'owner_at_risk',
            'how many hours left this month' => 'owner_contract', 'when does my plan end' => 'owner_contract',
            // About one employee
            'who is free this week' => 'owner_employee_capacity', 'how busy is Ann' => 'owner_employee_capacity',
            'is Ann free on Friday' => 'owner_employee_capacity', 'hours used by Ann' => 'owner_employee_capacity',
            'what did Ann do today' => 'owner_employee_capacity', 'who is working on my project' => 'owner_employee_capacity',
            // Starting something: the person checks it and presses the button
            'create a ticket for the booking form' => 'flow:ticket', 'can you make a ticket to fix the logo' => 'flow:ticket',
            'I want a new project for a gym site' => 'flow:project', 'my website is down' => 'flow:support',
            'something is broken on our site' => 'flow:support', 'I want to talk to support' => 'flow:support',
            'ask for more hours' => 'flow:request', 'I need another developer' => 'flow:request', 'upgrade my plan' => 'flow:request',
            // How-to and lookups
            'how do I create a ticket' => 'help_ticket', 'how do I reset my password' => 'help_password', 'raise the priority of ticket DG-3' => 'ticket',
            // Changes the assistant never makes
            'delete the ticket for the header' => self::CHANGE, 'assign Ann to the website' => self::CHANGE,
            'cancel the project' => self::CHANGE, 'remove an employee' => self::CHANGE, 'please can you delete my last ticket' => self::CHANGE,
            // Not for the rules
            'what is the weather' => self::UNKNOWN, 'remind me tomorrow' => self::UNKNOWN,
        ];

        $cases = [];
        foreach ($set as $sentence => $expected) {
            $cases[$sentence] = [$sentence, $expected];
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sentences')]
    public function test_each_sentence_becomes_what_it_should(string $sentence, string $expected): void
    {
        $agency = Agency::create(['name' => 'Northwind']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'is_active' => true]);
        $client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $agency->id, 'is_active' => true]);
        $ann = User::factory()->create(['role' => Role::Employee, 'name' => 'Ann Able']);
        EmployeeAssignment::create(['holder_id' => $client->id, 'agency_id' => $agency->id, 'employee_id' => $ann->id, 'status' => 'active', 'active_employee_id' => $ann->id, 'started_at' => now()]);

        $result = app(Chat::class)->reply($owner, $sentence);

        $this->assertSame($expected, $this->kind($result), "“{$sentence}”");
    }

    /** @param  array<string, mixed>  $r */
    private function kind(array $r): string
    {
        return match (true) {
            $r['answer'] !== null => (string) $r['answer']['question_key'],
            $r['flow'] !== null => 'flow:'.$r['flow']['key'],
            $r['reply'] === Chat::READ_ONLY => self::CHANGE,
            ! $r['understood'] => self::UNKNOWN,
            default => 'reply',
        };
    }
}
