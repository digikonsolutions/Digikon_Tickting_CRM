<?php

namespace Tests\Feature;

use App\Models\AgencyContract;
use App\Models\AgencyDailySnapshot;
use App\Models\AiUsage;
use App\Services\Ai\BriefWriter;
use App\Services\Ai\WriterReply;
use App\Services\Brief\AgencyBriefs;
use App\Services\Brief\BriefFacts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** "Today's brief": rules pick the facts, the AI only rewords them, and nothing it invents gets through. */
class AgencyBriefTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    private function ticket(\App\Models\WorkItem $project, string $status, float $hours, string $title): void
    {
        \App\Models\Ticket::create(['work_item_id' => $project->id, 'title' => $title, 'description' => 'd', 'estimated_hours' => $hours, 'position' => 0])
            ->forceFill(['status' => $status])->save();
    }

    private function aiOn(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.brief.enabled' => true]);
    }

    /** An agency with an overdue project, a ticket waiting on the owner, and Ann booked over a day tomorrow. */
    private function busyAgency(): array
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $client = $this->makeClient($agency, 'Cara Client');
        $assignment = $this->hold($this->makeEmployee('Ann'), $agency, $client);
        $late = $this->book($assignment, 'in_progress', [[$this->today, 2]], $this->today->subDays(2), 'Late site');
        $this->ticket($late, 'in_review', 1, 'Check the header');
        $this->book($assignment, 'scheduled', [[$this->today->addDay(), 11]], $this->today->addDays(9), 'Big day');

        return [$agency, $owner];
    }

    public function test_the_rules_write_the_brief_even_with_the_ai_off(): void
    {
        [, $owner] = $this->busyAgency();

        $brief = $this->actingAs($owner)->getJson('/api/agency/brief')->assertOk()->json('brief');

        $keys = array_column($brief['facts'], 'key');
        $this->assertSame('overdue', $keys[0], 'the most urgent fact comes first');
        $this->assertContains('waiting', $keys);
        $this->assertContains('overloaded', $keys);
        $overdue = $brief['facts'][0];
        $this->assertSame(['danger', '1 project is past the due date.', '/agency/projects?health=overdue'], [$overdue['severity'], $overdue['text'], $overdue['link']]);
        $this->assertStringContainsString('Ann is booked 11 h on', collect($brief['facts'])->firstWhere('key', 'overloaded')['text']);
        $this->assertStringStartsWith('1 thing needs you today', $brief['headline']);
        $this->assertFalse($brief['ai']['available']);
        $this->assertNull($brief['ai']['brief']);
        $this->actingAs($owner)->postJson('/api/agency/brief')->assertNotFound();
    }

    public function test_only_the_owner_reads_it(): void
    {
        [$agency] = $this->busyAgency();

        $this->actingAs($this->makeClient($agency, 'Other Client'))->getJson('/api/agency/brief')->assertForbidden();
    }

    public function test_reading_it_keeps_todays_numbers_and_a_week_later_it_compares(): void
    {
        [$agency, $owner] = $this->busyAgency();
        AgencyDailySnapshot::create(['agency_id' => $agency->id, 'day' => $this->today->subDays(7)->toDateString(), 'metrics' => ['tickets_done_total' => 0]]);
        AgencyDailySnapshot::create(['agency_id' => $agency->id, 'day' => $this->today->subDays(14)->toDateString(), 'metrics' => ['tickets_done_total' => 0]]);
        DB::table('tickets')->update(['status' => 'done']);

        $brief = $this->actingAs($owner)->getJson('/api/agency/brief')->json('brief');

        $this->assertSame('1 ticket was finished in the last 7 days (0 the week before).', collect($brief['facts'])->firstWhere('key', 'finished')['text']);
        $today = AgencyDailySnapshot::query()->where('agency_id', $agency->id)->whereDate('day', $this->today->toDateString())->firstOrFail();
        $this->assertSame(1, $today->metrics['tickets_done_total']);
        $this->assertSame(1, $today->metrics['overdue_projects']);
    }

    public function test_the_nightly_command_records_every_active_agency(): void
    {
        $this->makeAgency('One');
        $this->makeAgency('Two');

        $this->artisan('agencies:snapshot')->expectsOutputToContain('Recorded 2 agencies.')->assertSuccessful();
        $this->assertSame(2, AgencyDailySnapshot::count());
    }

    public function test_the_ai_writes_it_once_a_day_and_refresh_is_one_more_use(): void
    {
        $this->aiOn();
        [$agency, $owner] = $this->busyAgency();

        $first = $this->actingAs($owner)->postJson('/api/agency/brief')->assertOk()->json('brief.ai');
        $this->assertTrue($first['available']);
        $this->assertSame('Start with the urgent items below.', $first['brief']['headline']);
        $this->assertSame('overdue', $first['brief']['points'][0]['fact']);
        $this->assertSame('/agency/projects?health=overdue', $first['brief']['points'][0]['link']);
        $this->assertFalse($first['brief']['stale']);

        $this->actingAs($owner)->postJson('/api/agency/brief')->assertOk();
        $this->assertSame(1, AiUsage::query()->where('purpose', AgencyBriefs::PURPOSE)->count(), 'the second read is the saved brief');
        $this->actingAs($owner)->getJson('/api/agency/brief')->assertJsonPath('brief.ai.brief.headline', 'Start with the urgent items below.');

        $this->actingAs($owner)->postJson('/api/agency/brief', ['refresh' => true])->assertOk();
        $this->assertSame(2, AiUsage::query()->where('purpose', AgencyBriefs::PURPOSE)->where('agency_id', $agency->id)->count());
    }

    public function test_no_name_is_sent_and_names_come_back_afterwards(): void
    {
        $this->aiOn();
        [, $owner] = $this->busyAgency();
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
                $over = collect($request['facts'])->firstWhere('key', 'overloaded');
                preg_match('/\[P\d+\]/', $over['text'], $token);

                return new WriterReply(['headline' => 'A busy day.', 'points' => [['fact' => 'overloaded', 'text' => $token[0].' has too much tomorrow: move some of the 11 h.']]]);
            }
        };
        $this->app->instance(BriefWriter::class, $writer);

        $brief = $this->actingAs($owner)->postJson('/api/agency/brief')->json('brief.ai.brief');

        $this->assertStringNotContainsString('Ann', json_encode($writer->seen));
        $this->assertStringContainsString('[P1] is booked 11 h', json_encode($writer->seen));
        $this->assertSame('Ann has too much tomorrow: move some of the 11 h.', $brief['points'][0]['text']);
    }

    public function test_invented_numbers_unknown_facts_and_unknown_people_never_reach_the_owner(): void
    {
        $facts = [
            ['key' => 'overdue', 'severity' => 'danger', 'text' => '2 projects are past the due date.', 'link' => '/x', 'people' => []],
            ['key' => 'hours', 'severity' => 'warning', 'text' => 'At about 4.5 h a day, the included hours run out around Fri 26 Dec, 5 days before the period ends (80% used so far).', 'link' => '/y', 'people' => []],
            ['key' => 'overloaded', 'severity' => 'warning', 'text' => 'Ann is booked 9 h on Tue 23 Dec (a 6 h day).', 'link' => '/z', 'people' => ['Ann']],
        ];
        $briefs = app(AgencyBriefs::class);

        $checked = $briefs->check([
            'headline' => 'You will run out of hours in 3 days.',                                   // 3 is not a given number
            'points' => [
                ['fact' => 'overdue', 'text' => '5 projects are late, chase the client.'],          // invented number
                ['fact' => 'hours', 'text' => 'Hours run out around 26 Dec, 5 days early, at 4.5 h a day. Plan now.'],
                ['fact' => 'overloaded', 'text' => '[P2] is overloaded on 23 Dec.'],               // unknown person
                ['fact' => 'made_up', 'text' => 'Something else.'],                                // unknown fact
                ['fact' => 'overdue', 'text' => 'Twice.'],                                          // repeated fact
            ],
        ], $facts, ['[P1]' => 'Ann']);

        $this->assertNull($checked['headline']);
        $this->assertSame([
            ['fact' => 'overdue', 'text' => '2 projects are past the due date.'],
            ['fact' => 'hours', 'text' => 'Hours run out around 26 Dec, 5 days early, at 4.5 h a day. Plan now.'],
            ['fact' => 'overloaded', 'text' => 'Ann is booked 9 h on Tue 23 Dec (a 6 h day).'],
        ], $checked['points']);
        $this->assertNull($briefs->check(['headline' => 'Hi', 'points' => []], $facts, []), 'nothing usable is not saved');
        $this->assertSame(['1200', '4.5', '26'], AgencyBriefs::numbers('1,200 h at 4.50 per day on [P3] 26'));
    }

    public function test_the_hours_forecast_warns_before_the_period_ends(): void
    {
        $today = CarbonImmutable::parse('2026-12-17');
        $dashboard = ['limits' => ['hours' => ['allowed' => 100, 'used' => 80, 'reached' => false, 'burn_rate_per_day' => 5, 'projected_run_out' => '2026-12-21', 'period_end' => '2026-12-31']], 'employees' => []];

        $facts = BriefFacts::build($dashboard, ['overdue_projects' => 0, 'tickets_waiting_on_you' => 0, 'tickets_done_total' => 0], null, null, $today);

        $this->assertSame('hours', $facts[0]['key']);
        $this->assertSame('danger', $facts[0]['severity']);
        $this->assertSame('At about 5 h a day, the included hours run out around Mon 21 Dec, 10 days before the period ends (80% used so far).', $facts[0]['text']);
    }

    public function test_a_calm_day_says_so(): void
    {
        $facts = BriefFacts::build(['limits' => [], 'employees' => []], ['overdue_projects' => 0, 'tickets_waiting_on_you' => 0, 'tickets_done_total' => 0], null, null, CarbonImmutable::parse('2026-12-17'));

        $this->assertSame('all_clear', $facts[0]['key']);
        $this->assertSame('All on track today.', BriefFacts::headline($facts));
    }

    public function test_a_contract_ending_soon_is_in_the_brief(): void
    {
        [$agency, $owner] = $this->busyAgency();
        AgencyContract::create(['agency_id' => $agency->id, 'status' => 'active', 'start_date' => $this->today->subMonth()->toDateString(), 'end_date' => $this->today->addDays(5)->toDateString(), 'plan_name' => 'Small']);

        $fact = collect($this->actingAs($owner)->getJson('/api/agency/brief')->json('brief.facts'))->firstWhere('key', 'contract');

        $this->assertSame(['danger', 'Your contract ends in 5 days.'], [$fact['severity'], $fact['text']]);
    }
}
