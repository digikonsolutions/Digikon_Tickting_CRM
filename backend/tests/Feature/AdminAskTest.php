<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\OnCallShift;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The admin's typed Ask: rules only, the whole platform, read only, and nothing of the agency how-tos or the AI. */
class AdminAskTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $this->agency = Agency::create(['name' => 'Northwind', 'ticket_prefix' => 'NW']);
    }

    public function test_typed_questions_become_the_right_admin_answers(): void
    {
        $expected = [
            'who is on call' => 'admin_on_call',
            'which critical tickets has nobody picked up' => 'admin_urgent_unanswered',
            'anything close to sla breach' => 'admin_sla_risk',
            'which tickets have no owner' => 'admin_unassigned_tickets',
            'which agencies need attention' => 'admin_agencies_attention',
            'how is the platform doing' => 'admin_platform_overview',
            'which projects are overdue' => 'admin_overdue_projects',
            'who is over capacity' => 'admin_over_capacity',
        ];
        foreach ($expected as $said => $key) {
            $this->actingAs($this->admin)->postJson('/api/assistant/chat', ['message' => $said])->assertOk()->assertJsonPath('answer.question_key', $key);
        }
    }

    public function test_it_offers_no_agency_guides_or_how_tos_and_refuses_changes(): void
    {
        $chat = fn (string $m) => $this->actingAs($this->admin)->postJson('/api/assistant/chat', ['message' => $m])->assertOk();

        $chat('create a ticket for the booking form')->assertJsonPath('flow', null)->assertJsonPath('answer', null);
        $chat('how do I reset my password')->assertJsonPath('answer', null);
        $chat('delete the ticket NW-1')->assertJsonPath('reply', 'I cannot change, assign, approve or delete anything. Please use the normal screens for that. I can create these for you.');
        $this->actingAs($this->admin)->getJson('/api/assistant/questions')->assertOk()->assertJsonPath('chat', true)->assertJsonPath('bot.actions', []);
    }

    public function test_the_on_call_answer_names_the_first_and_the_backup_or_says_nobody_is_on_shift(): void
    {
        $empty = $this->actingAs($this->admin)->postJson('/api/assistant/chat', ['message' => 'who is on call'])->assertOk()->json('answer');
        $this->assertStringContainsString('Nobody is on shift', json_encode($empty));

        $bob = User::factory()->create(['role' => Role::Employee, 'name' => 'Bob', 'staff_capabilities' => ['delivery_manager'], 'is_active' => true]);
        $cat = User::factory()->create(['role' => Role::Employee, 'name' => 'Cat', 'staff_capabilities' => ['delivery_manager'], 'is_active' => true]);
        OnCallShift::create(['user_id' => $bob->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5)]);
        OnCallShift::create(['user_id' => $cat->id, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(5)]);

        $items = $this->actingAs($this->admin)->postJson('/api/assistant/chat', ['message' => 'who is on call'])->assertOk()->json('answer.blocks.0.items');

        $this->assertSame([['Bob', 'First'], ['Cat', 'Backup']], array_map(fn (array $i): array => [$i['title'], $i['meta']], $items));
    }

    public function test_the_support_lists_show_only_what_matches_and_link_to_the_queue(): void
    {
        $this->ticket('NW-7001', 'Site down', 'urgent', 'new', null);
        $this->ticket('NW-7002', 'Small change', 'normal', 'new', null);
        $this->ticket('NW-7003', 'Taken one', 'urgent', 'in_progress', $this->admin->id);

        $critical = $this->actingAs($this->admin)->postJson('/api/assistant/chat', ['message' => 'which critical tickets has nobody picked up'])->assertOk()->json('answer.blocks.0.items');
        $this->assertSame(['NW-7001 · Site down'], array_column($critical, 'title'));
        $this->assertSame('/staff/tickets/NW-7001', $critical[0]['href']);

        $owners = $this->actingAs($this->admin)->postJson('/api/assistant/chat', ['message' => 'which tickets have no owner'])->assertOk()->json('answer.blocks.0.items');
        $this->assertEqualsCanonicalizing(['NW-7001 · Site down', 'NW-7002 · Small change'], array_column($owners, 'title'));
    }

    public function test_the_month_end_checklist_counts_last_months_open_items(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $employee = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        DB::table('attendance_corrections')->insert(['user_id' => $employee->id, 'work_date' => '2026-11-10', 'kind' => 'missed_in', 'reason' => 'Forgot to check in', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('attendance_corrections')->insert(['user_id' => $employee->id, 'work_date' => '2026-10-10', 'kind' => 'missed_in', 'reason' => 'Forgot to check in', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('leave_requests')->insert(['user_id' => $employee->id, 'type' => 'annual', 'start_date' => '2026-11-20', 'end_date' => '2026-11-21', 'days' => 2, 'reason' => 'x', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        $titles = fn () => array_column($this->actingAs($this->admin)->postJson('/api/assistant/chat', ['message' => 'what is left to do at month end'])->assertOk()->assertJsonPath('answer.question_key', 'admin_month_end')->json('answer.blocks.0.items'), 'title');

        $this->assertSame(['Attendance corrections waiting: 1', 'Leave requests waiting: 1', 'The month is not closed yet', 'Salary invoices: close the month first'], $titles());

        DB::table('attendance_month_closes')->insert(['month' => '2026-11', 'closed_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('Salary invoices issued: 0 of 1 employees', $titles()[3]);
        $this->assertSame('The month is closed', $titles()[2]);
    }

    public function test_agency_owners_and_clients_cannot_ask_the_admin_questions(): void
    {
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);

        $this->actingAs($owner)->postJson('/api/assistant/ask', ['question_key' => 'admin_on_call'])->assertNotFound();
        $reply = $this->actingAs($owner)->postJson('/api/assistant/chat', ['message' => 'who is on call'])->assertOk()->json();
        $this->assertNull($reply['answer']);
    }

    private function ticket(string $ref, string $title, string $priority, string $status, ?int $assignee): Ticket
    {
        return Ticket::forceCreate([
            'agency_id' => $this->agency->id, 'created_by' => $this->admin->id, 'submitted_by_id' => $this->admin->id, 'number' => (int) substr($ref, 3), 'ref' => $ref, 'title' => $title,
            'description' => 'x', 'priority' => $priority, 'status' => $status, 'type' => 'technical_support', 'kind' => 'support', 'assigned_to_id' => $assignee,
        ]);
    }
}
