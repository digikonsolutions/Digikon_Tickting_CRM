<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AttendanceHoliday;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Support\StaffCapability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Managers are told about short days and sent the week's figures without anyone checking by hand. */
class ManagerFollowUpTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private User $manager;

    private User $admin;

    private User $sara;

    private WorkItem $project;

    protected function setUp(): void
    {
        parent::setUp();
        // A Wednesday at midday.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:30', config('app.timezone')));
        $this->setUpWeek();

        $this->admin = User::factory()->create(['name' => 'Ada Admin', 'role' => Role::Admin]);
        $this->manager = $this->makeEmployee('Mona Manager', ['staff_capabilities' => [StaffCapability::AGENCY_MANAGER]]);
        $this->sara = $this->makeEmployee('Sara');
        $alpha = $this->makeAgency('Alpha');
        $alpha->profile()->updateOrCreate([], ['account_manager_id' => $this->manager->id]);
        // 3 h booked on Monday of this week and on today.
        $held = $this->hold($this->sara, $alpha, $this->makeOwner($alpha));
        $held->update(['started_at' => $this->monday->subWeek()]);
        $this->project = $this->book($held, 'scheduled', [[$this->monday, 3], [$this->today, 3]]);
    }

    /** @return list<array<string, mixed>> */
    private function notices(User $user): array
    {
        return DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('created_at')->pluck('data')
            ->map(fn (string $data): array => json_decode($data, true))->filter(fn (array $d): bool => ($d['kind'] ?? null) === 'manager')->values()->all();
    }

    private function ticket(int $number, string $due, string $status = 'todo'): Ticket
    {
        return Ticket::create([
            'work_item_id' => $this->project->id, 'agency_id' => $this->project->agency_id, 'created_by' => $this->manager->id, 'number' => $number,
            'title' => "T{$number}", 'description' => 'x', 'estimated_hours' => 1, 'priority' => 'normal', 'status' => $status, 'position' => $number, 'due_date' => $due,
        ]);
    }

    public function test_midday_says_who_still_needs_work_and_says_it_once(): void
    {
        $this->artisan('manager:remind midday')->assertSuccessful();
        $this->artisan('manager:remind midday')->assertSuccessful();

        $notices = $this->notices($this->manager);
        $this->assertCount(1, $notices);
        $this->assertSame('Hours still to fill today', $notices[0]['title']);
        $this->assertStringContainsString('1 of 1 people still need work today: Sara 3 h free.', $notices[0]['body']);
    }

    public function test_the_end_of_the_day_adds_who_logged_nothing(): void
    {
        $this->artisan('manager:remind end')->assertSuccessful();

        $body = $this->notices($this->manager)[0]['body'];
        $this->assertStringContainsString('had a short day', $body);
        $this->assertStringContainsString('No time logged: Sara.', $body);
        $this->assertStringContainsString('0 h worked of 3 h booked.', $body);
    }

    public function test_a_full_day_and_a_holiday_send_nothing(): void
    {
        $this->project->allocations()->whereDate('work_date', $this->today)->update(['hours' => 6]);
        $ticket = $this->ticket(1, $this->today->toDateString());
        DB::table('ticket_allocations')->insert(['ticket_id' => $ticket->id, 'work_date' => $this->today->toDateString(), 'hours' => 6]);
        $this->artisan('manager:remind midday')->assertSuccessful();
        $this->assertSame([], $this->notices($this->manager));

        $this->project->allocations()->whereDate('work_date', $this->today)->delete();
        AttendanceHoliday::create(['date' => $this->today->toDateString(), 'name' => 'Holiday']);
        $this->artisan('manager:remind midday')->assertSuccessful();
        $this->assertSame([], $this->notices($this->manager));
    }

    public function test_days_before_someone_joined_are_not_counted_as_short(): void
    {
        DB::table('employee_assignments')->where('employee_id', $this->sara->id)->update(['started_at' => $this->today->setTime(9, 0)]);
        $this->project->allocations()->whereDate('work_date', $this->monday)->delete();

        $week = $this->actingAs($this->manager)->getJson('/api/manager/week?date=2026-12-02')->assertOk();

        $week->assertJsonPath('people.0.days.0.away', 'not_joined')->assertJsonPath('people.0.days.1.state', 'off');
        $this->assertSame(1, $week->json('figures.short_days.of'));
        $this->assertEquals(6, $week->json('figures.hours.day'));
    }

    public function test_the_week_is_summed_up_for_the_manager_and_the_admin(): void
    {
        $late = $this->ticket(1, $this->monday->toDateString());
        $onTime = $this->ticket(2, $this->monday->addDay()->toDateString(), 'done');
        DB::table('ticket_events')->insert(['ticket_id' => $onTime->id, 'type' => 'status_changed', 'visibility' => 'public', 'payload' => json_encode(['to' => 'done']), 'created_at' => $this->monday->setTime(15, 0)]);
        DB::table('time_entries')->insert(['user_id' => $this->sara->id, 'ticket_id' => $late->id, 'work_item_id' => $this->project->id, 'entry_date' => $this->monday->toDateString(), 'minutes' => 120, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);

        // The next Monday morning.
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:15', config('app.timezone')));
        $this->artisan('manager:remind week')->assertSuccessful();
        $this->artisan('manager:remind week')->assertSuccessful();

        $notices = $this->notices($this->manager);
        $this->assertCount(1, $notices);
        $this->assertSame('/manager?view=week&date=2026-11-30', $notices[0]['url_path']);
        $this->assertSame('6 of 6 working days were short, 2 h worked of 6 h booked, 1 of 2 due tickets on time, 1 overdue now, 0 sent back in review.', $notices[0]['body']);
        $this->assertStringContainsString('Mona Manager: 6 of 6 days short, 1 overdue.', $this->notices($this->admin)[0]['body']);

        $figures = $this->actingAs($this->manager)->getJson('/api/manager/week?date=2026-12-02')->assertOk()->json('figures');
        $this->assertTrue($figures['complete']);
        $this->assertEquals(['count' => 1, 'of' => 2], $figures['on_time']);
        $this->assertEquals([36, 6, 2], [$figures['hours']['day'], $figures['hours']['booked'], $figures['hours']['worked']]);
        $this->assertNull($figures['balance']);
        $this->actingAs($this->admin)->getJson('/api/admin/managers/week?date=2026-12-02')->assertOk()->assertJsonPath('managers.0.figures.on_time.of', 2);
        // A week that has not begun has no figures; only the admin sees managers side by side.
        $this->actingAs($this->manager)->getJson('/api/manager/week?date=2026-12-16')->assertOk()->assertJsonPath('figures', null);
        $this->actingAs($this->manager)->getJson('/api/admin/managers/week')->assertForbidden();
    }
}
