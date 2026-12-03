<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AttendanceRecord;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeFeedback;
use App\Models\LeaveRequest;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Performance\Scorecard;
use App\Services\TicketEventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The scorecard: plain rules over data already kept, each part with its counts, and "not enough data" instead of a guess. */
class PerformanceScorecardTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private WorkItem $project;

    private User $owner;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', config('app.timezone')));
        $agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'is_active' => true]);
        $this->employee = User::factory()->create(['role' => Role::Employee, 'created_at' => '2026-01-01']);
        $assignment = EmployeeAssignment::create(['holder_id' => $this->owner->id, 'agency_id' => $agency->id, 'employee_id' => $this->employee->id, 'status' => 'active', 'active_employee_id' => $this->employee->id, 'started_at' => now()]);
        $this->project = WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $this->owner->id, 'assignment_id' => $assignment->id, 'employee_id' => $this->employee->id,
            'title' => 'Site', 'description' => 'Work.', 'estimated_hours' => 100, 'start_date' => '2026-10-01', 'due_date' => '2027-02-01', 'status' => 'in_progress',
        ]);
    }

    private function part(array $card, string $key): array
    {
        return collect($card['parts'])->firstWhere('key', $key);
    }

    public function test_reliability_and_hours_worked_come_from_attendance_and_leave_is_never_counted_against_anyone(): void
    {
        foreach (range(1, 10) as $day) {
            AttendanceRecord::create(['user_id' => $this->employee->id, 'work_date' => sprintf('2026-11-%02d', $day), 'status' => $day <= 2 ? 'late' : 'present', 'is_late' => $day <= 2, 'worked_minutes' => 360, 'expected_minutes' => 360]);
        }
        AttendanceRecord::create(['user_id' => $this->employee->id, 'work_date' => '2026-11-11', 'status' => 'absent', 'expected_minutes' => 360]);
        // An absence on an approved leave day does not count.
        AttendanceRecord::create(['user_id' => $this->employee->id, 'work_date' => '2026-11-12', 'status' => 'absent', 'expected_minutes' => 360]);
        LeaveRequest::create(['user_id' => $this->employee->id, 'type' => 'annual', 'start_date' => '2026-11-12', 'end_date' => '2026-11-12', 'days' => 1, 'reason' => 'x', 'status' => 'approved']);

        $card = app(Scorecard::class)->compute($this->employee, '2026-11');

        $reliability = $this->part($card, 'reliability');
        $this->assertSame([11, 82], [$reliability['points'], $reliability['score']]); // 10 attended, 2 late, 1 absent: 100 * (10 - 1) / 11
        $this->assertSame('10 days attended, 2 late, 1 absent.', $reliability['detail']);
        $this->assertSame([10, 100], [$this->part($card, 'activity')['points'], $this->part($card, 'activity')['score']]);
    }

    public function test_delivery_counts_tickets_due_in_the_month_finished_by_their_date_and_overdue_ones_but_not_future_ones(): void
    {
        $this->ticket('done', '2026-11-10', '2026-11-09 10:00');
        $this->ticket('done', '2026-11-10', '2026-11-10 17:00');
        $this->ticket('done', '2026-11-10', '2026-11-08 10:00');
        $this->ticket('done', '2026-11-10', '2026-11-12 10:00');
        $this->ticket('todo', '2026-11-15');
        $this->ticket('todo', '2027-03-01');

        $delivery = $this->part(app(Scorecard::class)->compute($this->employee, '2026-11'), 'delivery');

        $this->assertSame([5, 60], [$delivery['points'], $delivery['score']]);
    }

    public function test_quality_estimating_and_agency_ratings(): void
    {
        // Three tickets of 2 h estimate with 2, 3 and 1 h logged; five reviews, four of them approvals.
        $decisions = [[2, ['approved']], [3, ['approved', 'changes_requested', 'approved']], [1, ['approved']]];
        foreach ($decisions as [$hours, $reviews]) {
            $ticket = $this->ticket('done', '2026-11-20', '2026-11-18 10:00', 2);
            DB::table('time_entries')->insert(['ticket_id' => $ticket->id, 'work_item_id' => $this->project->id, 'user_id' => $this->employee->id, 'entry_date' => '2026-11-18', 'minutes' => $hours * 60, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
            $submission = DB::table('ticket_submissions')->insertGetId(['ticket_id' => $ticket->id, 'version' => 1, 'submitted_by' => $this->employee->id, 'summary' => 's', 'created_at' => '2026-11-18 11:00', 'updated_at' => now()]);
            foreach ($reviews as $decision) {
                DB::table('ticket_reviews')->insert(['submission_id' => $submission, 'stage' => 'internal', 'reviewer_id' => $this->owner->id, 'decision' => $decision, 'created_at' => '2026-11-18 12:00', 'updated_at' => now()]);
            }
        }
        foreach ([5, 4] as $stars) {
            EmployeeFeedback::forceCreate(['agency_id' => $this->project->agency_id, 'employee_id' => $this->employee->id, 'assignment_id' => $this->project->assignment_id, 'author_id' => $this->owner->id, 'rating' => $stars, 'would_again' => 'yes', 'editable_until' => now()->addDay(), 'status' => 'published', 'source' => 'agency', 'created_at' => '2026-11-15', 'updated_at' => '2026-11-15']);
        }

        $card = app(Scorecard::class)->compute($this->employee, '2026-11');

        // Estimates of 2 h against 2, 3 and 1 h logged: errors 0, 50% and 50%, so 100 - 33 = 67.
        $this->assertSame([3, 67], [$this->part($card, 'estimating')['points'], $this->part($card, 'estimating')['score']]);
        $this->assertSame([2, 88], [$this->part($card, 'client')['points'], $this->part($card, 'client')['score']]);
        $this->assertSame([5, 80], [$this->part($card, 'quality')['points'], $this->part($card, 'quality')['score']]);
    }

    public function test_with_too_little_data_there_is_no_score_and_a_new_joiner_is_not_scored(): void
    {
        $card = app(Scorecard::class)->compute($this->employee, '2026-11');
        $this->assertNull($card['score']);
        $this->assertSame('none', $card['confidence']);
        $this->assertSame('Not enough data to give a score this month.', $card['note']);
        $this->assertSame(6, count($card['parts']));

        $new = User::factory()->create(['role' => Role::Employee, 'created_at' => '2026-11-25']);
        $joiner = app(Scorecard::class)->compute($new, '2026-11');
        $this->assertNull($joiner['score']);
        $this->assertSame('This person joined recently, so this month is not scored.', $joiner['note']);
    }

    public function test_the_score_is_the_weighted_average_of_the_scored_parts_with_a_confidence_label(): void
    {
        foreach (range(1, 10) as $day) {
            AttendanceRecord::create(['user_id' => $this->employee->id, 'work_date' => sprintf('2026-11-%02d', $day), 'status' => 'present', 'worked_minutes' => 300, 'expected_minutes' => 360]);
        }
        foreach (range(1, 4) as $n) {
            $this->ticket('done', '2026-11-10', '2026-11-09 10:00');
        }
        EmployeeFeedback::forceCreate(['agency_id' => $this->project->agency_id, 'employee_id' => $this->employee->id, 'assignment_id' => $this->project->assignment_id, 'author_id' => $this->owner->id, 'rating' => 3, 'would_again' => 'yes', 'editable_until' => now()->addDay(), 'status' => 'published', 'source' => 'agency', 'created_at' => '2026-11-15', 'updated_at' => '2026-11-15']);

        $card = app(Scorecard::class)->compute($this->employee, '2026-11');

        // Reliability 100 (w 25), activity 83 (w 10), delivery 100 (w 25), client 50 (w 10): (2500 + 830 + 2500 + 500) / 70 = 90.
        $this->assertSame(90, $card['score']);
        $this->assertSame('high', $card['confidence'], '4 scored parts and 25 data points');
        $this->assertSame(10 + 10 + 4 + 1, $card['points']);
        $this->assertNull($this->part($card, 'quality')['score']);
    }

    private function ticket(string $status, string $due, ?string $doneAt = null, float $estimate = 1): Ticket
    {
        $this->number++;
        $ticket = Ticket::create([
            'agency_id' => $this->project->agency_id, 'work_item_id' => $this->project->id, 'created_by' => $this->owner->id, 'number' => $this->number,
            'title' => 'T'.$this->number, 'description' => 'x', 'estimated_hours' => $estimate, 'position' => $this->number, 'status' => $status, 'due_date' => $due,
        ]);
        if ($doneAt !== null) {
            app(TicketEventRecorder::class)->record($ticket, 'status_changed', ['to' => 'done'], null, 'public');
            DB::table('ticket_events')->where('ticket_id', $ticket->id)->where('type', 'status_changed')->update(['created_at' => $doneAt]);
        }

        return $ticket;
    }
}
