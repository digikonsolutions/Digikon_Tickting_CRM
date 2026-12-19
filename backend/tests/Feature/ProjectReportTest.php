<?php

namespace Tests\Feature;

use App\Models\AiUsage;
use App\Models\Ticket;
use App\Models\WorkItem;
use App\Services\Ai\BriefWriter;
use App\Services\Ai\WriterReply;
use App\Services\Reports\ReportSummaries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** One project's status report: progress, hours, schedule and tickets; printable by owner and clients, shared and summarised by the owner. */
class ProjectReportTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    private function ticket(WorkItem $project, string $status, string $title, float $hours = 2): Ticket
    {
        $ticket = Ticket::create(['work_item_id' => $project->id, 'title' => $title, 'description' => 'd', 'estimated_hours' => $hours, 'position' => 0]);
        $ticket->forceFill(['status' => $status])->save();
        if ($status === 'done') {
            DB::table('ticket_events')->insert(['ticket_id' => $ticket->id, 'work_item_id' => $project->id, 'actor_name' => 'Ann', 'type' => 'status_changed', 'visibility' => 'public', 'payload' => json_encode(['from' => 'in_review', 'to' => 'done']), 'created_at' => now()]);
        }

        return $ticket;
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\User, 2: WorkItem} */
    private function setUpProject(): array
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $client = $this->makeClient($agency, 'Cara Client');
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $client);
        // Booked two days past its due date.
        $project = $this->book($assignment, 'in_progress', [[$this->today, 2], [$this->today->addDays(6), 2]], $this->today->addDays(4), 'Website');
        $this->ticket($project, 'done', 'Home page');
        $this->ticket($project, 'in_progress', 'Contact form', 3);
        $this->ticket($project, 'todo', 'Blog', 5);
        DB::table('time_entries')->insert(['ticket_id' => null, 'work_item_id' => $project->id, 'user_id' => $assignment->employee_id, 'entry_date' => $this->today->toDateString(), 'minutes' => 90, 'created_at' => now(), 'updated_at' => now()]);

        return [$owner, $client, $project];
    }

    public function test_the_report_tells_where_the_project_stands_without_employee_names(): void
    {
        [$owner, $client, $project] = $this->setUpProject();

        $json = $this->actingAs($owner)->getJson("/api/agency/projects/{$project->id}/report")->assertOk()->json();
        $report = $json['report'];

        $this->assertSame(['Website', 'late'], [$report['project']['title'], $report['project']['schedule']]);
        $this->assertEquals(['tasks_done' => 1, 'tasks_total' => 3, 'progress' => 33, 'hours_logged' => 1.5, 'hours_left' => 8.0], array_intersect_key($report['numbers'], array_flip(['tasks_done', 'tasks_total', 'progress', 'hours_logged', 'hours_left'])));
        $this->assertSame(['Home page'], array_column($report['tickets']['done'], 'title'));
        $this->assertSame(['Contact form'], array_column($report['tickets']['in_progress'], 'title'));
        $this->assertSame(['Blog'], array_column($report['tickets']['to_do'], 'title'));
        $this->assertSame('1 of 3 tasks are finished (33%).', $report['facts'][0]['text']);
        $this->assertStringNotContainsString('Ann Secret', json_encode($json));

        // A client of the agency can open and print it, but not share or summarise it.
        $this->actingAs($client)->getJson("/api/agency/projects/{$project->id}/report")->assertOk()->assertJsonPath('shares', [])->assertJsonPath('ai.available', false);
        $this->actingAs($client)->postJson("/api/agency/projects/{$project->id}/report/shares")->assertForbidden();
        // Another agency cannot see it.
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->getJson("/api/agency/projects/{$project->id}/report")->assertNotFound();
    }

    public function test_a_shared_project_report_opens_without_signing_in_and_carries_the_ai_summary(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.report.enabled' => true]);
        [$owner, , $project] = $this->setUpProject();
        $writer = new class implements BriefWriter
        {
            public array $seen = [];

            public function ready(): bool
            {
                return true;
            }

            public function write(array $request): WriterReply
            {
                $this->seen = $request;

                return new WriterReply(['headline' => 'Good progress, with the finish date to confirm.', 'points' => [['fact' => 'progress', 'text' => 'We have finished 1 of 3 tasks.']]]);
            }
        };
        $this->app->instance(BriefWriter::class, $writer);

        $this->actingAs($owner)->postJson("/api/agency/projects/{$project->id}/report/summary")->assertOk()->assertJsonPath('report.summary.headline', 'Good progress, with the finish date to confirm.');
        $this->assertSame('project_report', $writer->seen['kind']);
        foreach (['Website', 'Cara', 'Home page', 'Ann', 'Northwind'] as $name) {
            $this->assertStringNotContainsString($name, json_encode($writer->seen));
        }

        $share = $this->actingAs($owner)->postJson("/api/agency/projects/{$project->id}/report/shares")->assertCreated()->json('share');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/client-reports/'.basename($share['url']))->assertOk()
            ->assertJsonPath('report.kind', 'project')->assertJsonPath('report.project.title', 'Website')
            ->assertJsonPath('report.summary.headline', 'Good progress, with the finish date to confirm.');
        $this->actingAs($owner)->getJson("/api/agency/projects/{$project->id}/report")->assertJsonCount(1, 'shares');
        $this->assertSame(1, AiUsage::query()->where('purpose', ReportSummaries::PROJECT_PURPOSE)->count());
    }
}
