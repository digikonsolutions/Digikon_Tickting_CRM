<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\EmployeeAssignment;
use App\Models\SuggestionOutcome;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Keeping score of the ticket form's help: was the first project taken, and how much of a draft survived. */
class SuggestionOutcomeTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private WorkItem $dentist;

    private WorkItem $gym;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00', config('app.timezone')));
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.daily_call_limit' => 50, 'ai.agency_daily_limit' => 50, 'ai.budget_usd' => 6.0]);
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id]);
        $this->dentist = $this->project($this->agency, 'Dentist booking site');
        $this->gym = $this->project($this->agency, 'Gym newsletter');
    }

    public function test_taking_the_first_project_or_another_one_is_counted(): void
    {
        $first = $this->suggest('Dentist booking form')->assertJsonPath('record', ['decided' => 0, 'accepted' => 0]);
        $this->assertSame($this->dentist->id, $first->json('suggestions.0.project.id'));
        // Asking again before making the ticket is still one offer.
        $again = $this->suggest('Dentist booking form');
        $this->assertSame($first->json('suggestion_id'), $again->json('suggestion_id'));
        $this->make($this->dentist, ['suggestion_id' => $again->json('suggestion_id')])->assertCreated();

        $second = $this->suggest('Dentist reminder');
        $this->make($this->gym, ['suggestion_id' => $second->json('suggestion_id')])->assertCreated();

        $this->suggest('Anything')->assertJsonPath('record', ['decided' => 2, 'accepted' => 1]);
        $this->assertSame([true, false], SuggestionOutcome::query()->whereNotNull('ticket_id')->orderBy('id')->get()->pluck('project_accepted')->all());
    }

    public function test_a_draft_kept_as_written_and_one_that_was_changed_are_told_apart(): void
    {
        $kept = $this->draft('Booking calendar is broken');
        $this->make($this->dentist, $this->asDrafted($kept))->assertCreated();
        $edited = $this->draft('Newsletter signup form');
        $this->make($this->gym, [...$this->asDrafted($edited), 'title' => 'My own title', 'estimated_hours' => 5, 'work_order' => ['checklist' => [['text' => 'Only this']]]])->assertCreated();

        $rows = SuggestionOutcome::query()->orderBy('id')->get();

        $this->assertSame([], $rows[0]->draft_changes);
        $this->assertSame(['title', 'hours', 'checklist'], $rows[1]->draft_changes);
        $this->assertNull($rows[0]->project_accepted);
        $this->artisan('suggestions:report')->expectsTable(['Agency', 'First suggestion taken', 'Drafts used unchanged', 'Draft parts changed'], [['Northwind', '-', '1 of 2', 'title 1, hours 1, checklist 1']])->assertSuccessful();
    }

    public function test_a_suggestion_and_a_draft_for_one_ticket_share_one_row(): void
    {
        $draft = $this->draft('Dentist booking form');
        $offer = $this->suggest('Dentist booking form');

        $this->make($this->dentist, [...$this->asDrafted($draft), 'suggestion_id' => $offer->json('suggestion_id')])->assertCreated();

        $row = SuggestionOutcome::query()->sole();
        $this->assertTrue($row->project_accepted);
        $this->assertSame([], $row->draft_changes);
    }

    public function test_ids_that_are_not_ones_own_are_ignored_and_the_ticket_is_still_made(): void
    {
        $offer = $this->suggest('Dentist booking form')->json('suggestion_id');
        $draft = $this->draft('Dentist booking form')->json('draft_id');
        $other = Agency::create(['name' => 'Contoso']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id]);
        $theirProject = $this->project($other, 'Their site', $theirs);

        $this->actingAs($theirs)->postJson("/api/agency/projects/{$theirProject->id}/tickets", ['title' => 'T', 'description' => 'D', 'estimated_hours' => 1, 'suggestion_id' => $offer, 'draft_id' => $draft])->assertCreated();
        $this->make($this->dentist, ['suggestion_id' => 999999, 'draft_id' => 999999])->assertCreated();

        $this->assertSame(0, SuggestionOutcome::query()->whereNotNull('ticket_id')->count());
    }

    public function test_a_ticket_without_help_records_nothing_and_a_database_not_yet_updated_is_not_a_problem(): void
    {
        $this->make($this->dentist)->assertCreated();
        $this->assertSame(0, SuggestionOutcome::query()->count());

        Schema::drop('suggestion_outcomes');
        $this->suggest('Dentist booking form')->assertOk()->assertJsonPath('suggestion_id', null);
        $this->make($this->dentist, ['suggestion_id' => 1])->assertCreated();
    }

    private function suggest(string $title): TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/api/agency/ticket-suggestions', ['title' => $title])->assertOk();
    }

    private function draft(string $title): TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/api/agency/ticket-draft', ['title' => $title])->assertOk();
    }

    /** The ticket form exactly as "Use this draft" fills it. @return array<string, mixed> */
    private function asDrafted(TestResponse $response): array
    {
        $draft = $response->json('draft');

        return [
            'draft_id' => $response->json('draft_id'), 'title' => $draft['title'], 'description' => str_replace("\n", "\r\n", $draft['description']),
            'priority' => $draft['priority'], 'estimated_hours' => $draft['estimated_hours'] ?? 1,
            'work_order' => ['checklist' => array_map(fn (string $text): array => ['text' => $text], $draft['checklist'])],
        ];
    }

    private function make(WorkItem $project, array $extra = []): TestResponse
    {
        return $this->actingAs($this->owner)->postJson("/api/agency/projects/{$project->id}/tickets", ['title' => 'A ticket', 'description' => 'Do it.', 'estimated_hours' => 1, ...$extra]);
    }

    private function project(Agency $agency, string $title, ?User $holder = null): WorkItem
    {
        $holder ??= $this->owner;
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $holder->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);

        return WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $holder->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => $title, 'description' => 'Ongoing work.', 'estimated_hours' => 40, 'start_date' => '2026-11-30', 'due_date' => '2026-12-18',
            'status' => 'scheduled', 'awaiting_schedule' => true,
        ]);
    }
}
