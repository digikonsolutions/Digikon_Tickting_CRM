<?php

namespace Tests\Feature;

use App\Models\AiUsage;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\WorkItem;
use App\Services\Ai\BriefWriter;
use App\Services\Ai\WriterReply;
use App\Services\Reports\ReportSummaries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Reports that explain themselves: numbers against the period before, forecasts, facts, and an AI summary on a button. */
class ReportInsightsTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    private function ticket(WorkItem $project, string $status, float $hours, string $title = 'Ticket'): Ticket
    {
        $ticket = Ticket::create(['work_item_id' => $project->id, 'title' => $title, 'description' => 'd', 'estimated_hours' => $hours, 'position' => 0]);
        $ticket->forceFill(['status' => $status])->save();

        return $ticket;
    }

    private function finished(Ticket $ticket, string $when): void
    {
        DB::table('ticket_events')->insert(['ticket_id' => $ticket->id, 'work_item_id' => $ticket->work_item_id, 'actor_name' => 'Ann', 'type' => 'status_changed', 'visibility' => 'public', 'payload' => json_encode(['from' => 'in_review', 'to' => 'done']), 'created_at' => $when]);
    }

    /** @return array{0: \App\Models\Agency, 1: \App\Models\User, 2: \App\Models\EmployeeAssignment} */
    private function agency(): array
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $client = $this->makeClient($agency, 'Cara Client');

        return [$agency, $owner, $this->hold($this->makeEmployee('Ann'), $agency, $client)];
    }

    private function range(int $days = 7): string
    {
        return 'from='.$this->today->subDays($days - 1)->toDateString().'&to='.$this->today->toDateString();
    }

    public function test_every_number_is_set_against_the_same_length_period_before(): void
    {
        [, $owner, $assignment] = $this->agency();
        $project = $this->book($assignment, 'in_progress', [[$this->today, 3]], $this->today->addDays(10), 'Site');
        // Three tickets finished this week, one the week before; one created this week.
        foreach (['-1 day', '-2 days', '-3 days'] as $ago) {
            $this->finished($this->ticket($project, 'done', 1), $this->today->modify($ago)->setTime(10, 0)->toDateTimeString());
        }
        $old = $this->ticket($project, 'done', 1);
        $old->forceFill(['created_at' => $this->today->subDays(10)])->save();
        Ticket::query()->where('id', '<>', $old->id)->update(['created_at' => $this->today->subDays(10)]);
        $this->finished($old, $this->today->subDays(9)->setTime(10, 0)->toDateTimeString());
        $this->ticket($project, 'todo', 2);

        $insights = $this->actingAs($owner)->getJson('/api/agency/reports/tickets/insights?'.$this->range())->assertOk()->json('insights');

        $this->assertSame(['from' => $this->today->subDays(13)->toDateString(), 'to' => $this->today->subDays(7)->toDateString()], $insights['previous_range']);
        $done = collect($insights['comparison'])->firstWhere('key', 'tickets_done');
        $this->assertSame([3, 1, 200], [$done['current'], $done['previous'], $done['change_percent']]);
        $fact = collect($insights['facts'])->firstWhere('key', 'tickets_done');
        $this->assertSame(['good', 'Tickets finished: 3, up from 1 in the previous 7 days.'], [$fact['severity'], $fact['text']]);
        $this->assertSame('2 more tickets were finished than created, so the open list shrank.', collect($insights['facts'])->firstWhere('key', 'backlog')['text']);
        $this->assertSame(['tickets_done', 'tickets_created', 'backlog'], array_values(array_intersect(['tickets_done', 'tickets_created', 'backlog'], array_column($insights['facts'], 'key'))));
        $this->assertFalse($insights['ai']['available']);
    }

    public function test_projects_likely_to_finish_late_and_unbooked_work_are_forecast(): void
    {
        [, $owner, $assignment] = $this->agency();
        // Booked two days past its due date.
        $late = $this->book($assignment, 'scheduled', [[$this->today->addDays(4), 4]], $this->today->addDays(2), 'Late one');
        $this->ticket($late, 'todo', 4);
        // On time, but 5 h of its ticket work is not booked on any day.
        $short = $this->book($assignment, 'scheduled', [[$this->today->addDay(), 1]], $this->today->addDays(9), 'Short one');
        $this->ticket($short, 'todo', 6);
        // Fine.
        $fine = $this->book($assignment, 'scheduled', [[$this->today->addDay(), 2]], $this->today->addDays(9), 'Fine one');
        $this->ticket($fine, 'todo', 2);

        $insights = $this->actingAs($owner)->getJson('/api/agency/reports/projects/insights?'.$this->range())->assertOk()->json('insights');

        $rows = collect($insights['forecasts']['projects'])->keyBy('title');
        $this->assertSame(['late', 2], [$rows['Late one']['verdict'], $rows['Late one']['days_late']]);
        $this->assertSame(['unscheduled', 5.0], [$rows['Short one']['verdict'], (float) $rows['Short one']['hours_unscheduled']]);
        $this->assertArrayNotHasKey('Fine one', $rows->all());
        $facts = collect($insights['facts'])->keyBy('key');
        $this->assertSame('1 open project looks likely to finish late.', $facts['late_projects']['text']);
        $this->assertSame('5 h of ticket work on 1 project is not booked on any day yet.', $facts['unscheduled']['text']);
        $this->assertSame('late_projects', $insights['facts'][0]['key'], 'the most serious fact leads');
    }

    public function test_next_weeks_free_time_is_per_person(): void
    {
        [, $owner, $assignment] = $this->agency();
        $nextMonday = $this->today->startOfWeek()->addWeek();
        $this->book($assignment, 'scheduled', [[$nextMonday, 6], [$nextMonday->addDay(), 6]], $nextMonday->addDays(5), 'Next week');

        $week = $this->actingAs($owner)->getJson('/api/agency/reports/employees/insights?'.$this->range())->assertOk()->json('insights.forecasts.next_week');

        $this->assertSame($nextMonday->toDateString(), $week['from']);
        $this->assertSame([36.0, 12.0, 24.0], [(float) $week['people'][0]['capacity'], (float) $week['people'][0]['booked'], (float) $week['people'][0]['free']]);
    }

    public function test_a_client_sees_only_their_own_projects_and_no_ai(): void
    {
        [$agency, $owner, $assignment] = $this->agency();
        $other = $this->makeClient($agency, 'Other Client');
        $late = $this->book($assignment, 'scheduled', [[$this->today->addDays(4), 4]], $this->today->addDays(2), 'Not yours');
        $this->ticket($late, 'todo', 4);

        $insights = $this->actingAs($other)->getJson('/api/agency/reports/projects/insights?'.$this->range())->assertOk()->json('insights');

        $this->assertSame([], $insights['forecasts']['projects']);
        $this->assertNull($insights['forecasts']['hours']);
        $this->actingAs($other)->postJson('/api/agency/reports/projects/insights/summary?'.$this->range())->assertForbidden();
    }

    public function test_the_ai_summary_is_one_press_reused_for_the_same_numbers_and_checked(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.report.enabled' => true]);
        [, $owner, $assignment] = $this->agency();
        $late = $this->book($assignment, 'scheduled', [[$this->today->addDays(4), 4]], $this->today->addDays(2), 'Late one');
        $this->ticket($late, 'todo', 4);
        $writer = new class implements BriefWriter
        {
            public int $calls = 0;

            public array $seen = [];

            public function ready(): bool
            {
                return true;
            }

            public function write(array $request): WriterReply
            {
                $this->calls++;
                $this->seen = $request;

                return new WriterReply(['headline' => 'One project is at risk.', 'points' => [
                    ['fact' => 'late_projects', 'text' => '1 project will slip by 9 days.'],           // 9 is invented
                    ['fact' => 'free_next_week', 'text' => '[P1] is free next week.'],
                ]]);
            }
        };
        $this->app->instance(BriefWriter::class, $writer);

        $this->actingAs($owner)->getJson('/api/agency/reports/projects/insights?'.$this->range())->assertJsonPath('insights.ai.available', true)->assertJsonPath('insights.ai.summary', null);
        $summary = $this->actingAs($owner)->postJson('/api/agency/reports/projects/insights/summary?'.$this->range())->assertOk()->json('insights.ai.summary');

        $this->assertSame('One project is at risk.', $summary['headline']);
        $this->assertSame('1 open project looks likely to finish late.', $summary['points'][0]['text'], 'the invented number falls back to the fact');
        $this->assertSame('report', $writer->seen['kind']);
        $this->assertSame('projects', $writer->seen['report']);
        $this->assertStringNotContainsString('Late one', json_encode($writer->seen), 'project titles are not sent');

        $this->actingAs($owner)->postJson('/api/agency/reports/projects/insights/summary?'.$this->range())->assertOk();
        $this->actingAs($owner)->getJson('/api/agency/reports/projects/insights?'.$this->range())->assertJsonPath('insights.ai.summary.headline', 'One project is at risk.');
        $this->assertSame(1, $writer->calls);
        $this->assertSame(1, AiUsage::query()->where('purpose', ReportSummaries::PURPOSE)->count());
    }
}
