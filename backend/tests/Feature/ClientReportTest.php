<?php

namespace Tests\Feature;

use App\Models\AgencyBranding;
use App\Models\AiUsage;
use App\Models\ClientReportShare;
use App\Models\Ticket;
use App\Models\WorkItem;
use App\Services\Ai\BriefWriter;
use App\Services\Ai\WriterReply;
use App\Services\Reports\ReportSummaries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** The monthly client report: under the agency's brand, the owner for any client, a client for themselves, shared as a frozen link. */
class ClientReportTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    private int $number = 0;

    private function ticket(WorkItem $project, string $status, string $title, ?string $doneAt = null): Ticket
    {
        $ticket = Ticket::create(['work_item_id' => $project->id, 'title' => $title, 'description' => 'd', 'estimated_hours' => 1, 'position' => 0]);
        $ticket->forceFill(['status' => $status, 'number' => ++$this->number])->save();
        if ($doneAt !== null) {
            DB::table('ticket_events')->insert(['ticket_id' => $ticket->id, 'work_item_id' => $project->id, 'actor_name' => 'Ann', 'type' => 'status_changed', 'visibility' => 'public', 'payload' => json_encode(['from' => 'in_review', 'to' => 'done']), 'created_at' => $doneAt]);
        }

        return $ticket;
    }

    private function setUpAgency(): array
    {
        $agency = $this->makeAgency('Northwind');
        $branding = AgencyBranding::query()->firstOrNew(['agency_id' => $agency->id]);
        $branding->forceFill(['agency_id' => $agency->id, 'display_name' => 'Northwind Studio', 'primary_color' => '#0055AA'])->save();
        $owner = $this->makeOwner($agency);
        $client = $this->makeClient($agency, 'Cara Client');
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $client);
        $project = $this->book($assignment, 'in_progress', [[$this->today, 2]], $this->today->addDays(20), 'Website');
        $month = $this->today->format('Y-m');
        $this->ticket($project, 'done', 'Home page', $this->today->setTime(10, 0)->toDateTimeString());
        $this->ticket($project, 'done', 'Contact form', $this->today->setTime(11, 0)->toDateTimeString());
        $this->ticket($project, 'todo', 'Blog');
        DB::table('time_entries')->insert(['ticket_id' => null, 'work_item_id' => $project->id, 'user_id' => $assignment->employee_id, 'entry_date' => $this->today->toDateString(), 'minutes' => 150, 'created_at' => now(), 'updated_at' => now()]);

        return [$agency, $owner, $client, $month];
    }

    public function test_the_month_is_told_under_the_agencys_brand_without_employee_names(): void
    {
        [, $owner, $client, $month] = $this->setUpAgency();

        $json = $this->actingAs($owner)->getJson("/api/agency/client-reports/{$client->id}?month={$month}")->assertOk()->json();
        $report = $json['report'];

        $this->assertSame(['Northwind Studio', '#0055AA'], [$report['agency']['name'], $report['agency']['color']]);
        $this->assertSame('Cara Client', $report['client']['name']);
        $this->assertSame(2, $report['finished']['total']);
        $this->assertSame(['Contact form', 'Home page'], array_column($report['finished']['items'], 'title'));
        $this->assertSame([['project' => 'Website', 'hours' => 2.5]], $report['hours_by_project']);
        $this->assertSame([2, 3], [$report['next'][0]['tasks_done'], $report['next'][0]['tasks_total']]);
        $this->assertSame('tasks', $report['facts'][0]['key']);
        $this->assertStringNotContainsString('Ann Secret', json_encode($json), 'employee names never reach a client report');
        $this->assertFalse($json['ai']['available']);
        $this->assertSame([], $json['shares']);
    }

    public function test_a_client_sees_only_their_own_month_and_cannot_share_or_summarise(): void
    {
        [$agency, $owner, $client, $month] = $this->setUpAgency();
        $other = $this->makeClient($agency, 'Other Client');

        $this->actingAs($client)->getJson('/api/agency/client-reports')->assertOk()->assertJsonPath('clients', [['id' => $client->id, 'name' => 'Cara Client', 'active' => true]]);
        $this->actingAs($client)->getJson("/api/agency/client-reports/{$client->id}?month={$month}")->assertOk()->assertJsonPath('report.finished.total', 2)->assertJsonPath('shares', []);
        $this->actingAs($other)->getJson("/api/agency/client-reports/{$client->id}?month={$month}")->assertNotFound();
        $this->actingAs($client)->postJson("/api/agency/client-reports/{$client->id}/shares?month={$month}")->assertForbidden();
        // Another agency's owner cannot open this client.
        $stranger = $this->makeOwner($this->makeAgency('Contoso'));
        $this->actingAs($stranger)->getJson("/api/agency/client-reports/{$client->id}?month={$month}")->assertNotFound();
        $this->actingAs($owner)->getJson("/api/agency/client-reports/{$client->id}?month=2019-01")->assertUnprocessable();
    }

    public function test_a_shared_link_is_frozen_counts_views_and_stops_when_revoked(): void
    {
        [, $owner, $client, $month] = $this->setUpAgency();

        $share = $this->actingAs($owner)->postJson("/api/agency/client-reports/{$client->id}/shares?month={$month}")->assertCreated()->json('share');
        $token = basename($share['url']);
        $this->assertSame(48, strlen($token));
        $this->assertNotSame($token, ClientReportShare::query()->value('token_hash'), 'only a hash is used for lookup');

        // Later work does not change what was sent.
        $project = WorkItem::query()->where('title', 'Website')->first();
        $this->ticket($project, 'done', 'Later work', $this->today->setTime(15, 0)->toDateTimeString());

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/client-reports/{$token}")->assertOk()->assertJsonPath('report.finished.total', 2)->assertJsonPath('report.agency.name', 'Northwind Studio');
        $this->assertSame(1, ClientReportShare::query()->value('views'));

        $this->actingAs($owner)->getJson("/api/agency/client-reports/{$client->id}?month={$month}")->assertJsonPath('shares.0.views', 1)->assertJsonPath('shares.0.url', $share['url']);
        $this->actingAs($owner)->postJson("/api/agency/client-reports/shares/{$share['id']}/revoke")->assertOk()->assertJsonPath('share.live', false);
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/client-reports/{$token}")->assertNotFound();
        $this->getJson('/api/public/client-reports/'.str_repeat('a', 48))->assertNotFound();
    }

    public function test_the_ai_writes_to_the_client_with_counts_only_and_once_per_month(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.report.enabled' => true]);
        [, $owner, $client, $month] = $this->setUpAgency();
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

                return new WriterReply(['headline' => 'A productive month on your website.', 'points' => [['fact' => 'tasks', 'text' => 'We completed 2 tasks for you this month.']]]);
            }
        };
        $this->app->instance(BriefWriter::class, $writer);

        $json = $this->actingAs($owner)->postJson("/api/agency/client-reports/{$client->id}/summary?month={$month}")->assertOk()->json();
        $this->assertSame('A productive month on your website.', $json['report']['summary']['headline']);
        $this->assertSame('client_report', $writer->seen['kind']);
        foreach (['Cara', 'Website', 'Home page', 'Northwind', 'Ann'] as $name) {
            $this->assertStringNotContainsString($name, json_encode($writer->seen));
        }

        $this->actingAs($owner)->postJson("/api/agency/client-reports/{$client->id}/summary?month={$month}")->assertOk();
        $this->assertSame(1, $writer->calls);
        // A link shared now carries the summary.
        $token = basename($this->actingAs($owner)->postJson("/api/agency/client-reports/{$client->id}/shares?month={$month}")->json('share.url'));
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/public/client-reports/{$token}")->assertJsonPath('report.summary.headline', 'A productive month on your website.');
        $this->assertSame(1, AiUsage::query()->where('purpose', ReportSummaries::CLIENT_PURPOSE)->count());
    }
}
