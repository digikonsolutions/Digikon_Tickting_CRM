<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\BrowserHistoryEvent;
use App\Models\TeamTask;
use App\Models\User;
use App\Models\WorkSnapshot;
use App\Services\MonitoringPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks, Stage C: snapshots and browser activity on a timed task, which only the administrator sees. */
class TeamMonitoringTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $member;

    private User $owner;

    private Agency $agency;

    private TeamTask $task;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        config([
            'attendance.require_check_in_for_work' => false, 'activity.snapshots.enabled' => true, 'activity.snapshots.timezone' => 'UTC', 'activity.snapshots.hours_start' => '00:00',
            'activity.snapshots.hours_end' => '23:59', 'activity.snapshots.days' => [1, 2, 3, 4, 5, 6, 7], 'monitoring.version' => '7.1',
            'monitoring.categories.work_snapshots' => ['label' => 'Work snapshots', 'description' => 'A small picture of the tab in front.'],
        ]);
        $this->at('2026-12-02 09:00:00'); // a Wednesday, in working hours
        $this->admin = User::factory()->create(['name' => 'Admin', 'role' => Role::Admin]);
        $this->lead = $this->makeEmployee('Lena Lead');
        $this->member = $this->makeEmployee('Mo Member');
        $this->agency = Agency::create(['name' => 'Acme']);
        $this->owner = $this->makeOwner($this->agency);
        $this->hold($this->member, $this->agency, $this->owner)->forceFill(['started_at' => '2026-11-01 00:00:00'])->save();
        app(MonitoringPolicy::class)->accept($this->member, null);
        \App\Models\MonitoringConsent::query()->update(['accepted_at' => '2026-11-01 00:00:00']);

        $space = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'QA space', 'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->member->id]]])->json('space.id');
        $list = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$space}/lists", ['name' => 'Website'])->json('list.id');
        $this->task = TeamTask::findOrFail($this->actingAs($this->lead)->postJson("/api/team/lists/{$list}/tasks", ['title' => 'Fix checkout', 'assignee_ids' => [$this->member->id]])->json('task.id'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $moment): void
    {
        CarbonImmutable::setTestNow($moment);
        \Carbon\Carbon::setTestNow($moment);
    }

    private function startTimer(): void
    {
        $this->actingAs($this->member)->postJson("/api/team/tasks/{$this->task->id}/time/start")->assertCreated();
    }

    private function stopTimer(): void
    {
        $this->actingAs($this->member)->postJson('/api/time/stop')->assertOk();
    }

    private function snapshot(): WorkSnapshot
    {
        $bytes = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
        $id = $this->actingAs($this->member)->post('/api/browser-history/snapshots', [
            'image' => UploadedFile::fake()->createWithContent('tab.jpg', $bytes), 'domain' => 'example.test', 'captured_at' => now()->toIso8601String(),
        ], ['Accept' => 'application/json'])->assertCreated()->json('snapshot.id');

        return WorkSnapshot::findOrFail($id);
    }

    /** @param array<string, string> $moments event id => time */
    private function sync(array $moments)
    {
        $events = collect($moments)->map(fn (string $at, string $id): array => ['client_event_id' => $id, 'event_type' => 'navigated', 'tab_session_id' => 't', 'url' => "https://example.test/{$id}", 'occurred_at' => CarbonImmutable::parse($at)->toIso8601String()])->values()->all();

        return $this->actingAs($this->member)->postJson('/api/browser-history/sync', ['events' => $events])->assertOk();
    }

    /** 09:00 to 10:00 on the task, then a picture and a page outside it. */
    private function aMorning(): array
    {
        $this->startTimer();
        $this->at('2026-12-02 09:30:00');
        $during = $this->snapshot();
        $this->at('2026-12-02 10:00:00');
        $this->stopTimer();
        $this->at('2026-12-02 11:00:00');
        $after = $this->snapshot();
        $this->sync(['during' => '2026-12-02 09:30:00', 'after' => '2026-12-02 10:30:00']);

        return [$during, $after];
    }

    public function test_the_extension_records_while_a_task_is_timed(): void
    {
        $status = fn () => $this->actingAs($this->member)->getJson('/api/browser-history/status')->assertOk();
        $this->assertFalse($status()->json('recording'));
        $this->startTimer();
        $status()->assertJsonPath('recording', true)->assertJsonPath('active_work.title', 'Fix checkout')->assertJsonPath('active_work.team_task_id', $this->task->id);
        $this->stopTimer();
        $this->assertFalse($status()->json('recording'));
    }

    public function test_records_are_linked_to_the_task_timed_at_that_moment(): void
    {
        [$during, $after] = $this->aMorning();
        $this->assertSame([$this->task->id, null, null], [$during->team_task_id, $during->ticket_id, $during->work_item_id]);
        $this->assertNull($after->team_task_id);
        // Sent after the timer stopped, still linked; outside any work nothing is kept.
        $this->assertSame(['during' => $this->task->id], BrowserHistoryEvent::query()->pluck('team_task_id', 'client_event_id')->all());
    }

    public function test_the_agency_owner_and_the_team_lead_see_none_of_it(): void
    {
        [$during, $after] = $this->aMorning();
        $range = '?from=2026-12-01&to=2026-12-02';
        $this->assertSame([$after->id], array_column($this->actingAs($this->owner)->getJson("/api/agency/monitoring/snapshots{$range}")->assertOk()->json('snapshots'), 'id'));
        $this->assertSame([], $this->actingAs($this->owner)->getJson("/api/agency/monitoring/browsing{$range}")->assertOk()->json('visits'));
        $this->actingAs($this->owner)->get("/api/agency/monitoring/snapshots/{$during->id}/image")->assertNotFound();

        // Removing the time, even the task, does not hand the records to the agency.
        $this->actingAs($this->admin)->deleteJson('/api/time/'.\App\Models\TimeEntry::query()->value('id'), ['reason' => 'Wrong task'])->assertOk();
        $this->actingAs($this->admin)->deleteJson("/api/team/tasks/{$this->task->id}")->assertSuccessful();
        $this->assertSame($this->task->id, $during->refresh()->team_task_id);
        $this->actingAs($this->owner)->get("/api/agency/monitoring/snapshots/{$during->id}/image")->assertNotFound();

        foreach ([$this->lead, $this->member, $this->owner] as $person) {
            foreach (['summary', 'events', 'snapshots', "snapshots/{$during->id}/image"] as $path) {
                $this->actingAs($person)->getJson("/api/admin/browser-history/{$path}")->assertForbidden();
            }
        }
    }

    public function test_the_admin_opens_them_per_task_and_per_person_and_each_view_is_logged(): void
    {
        [$during] = $this->aMorning();
        $views = fn () => AuditLog::query()->where('action', 'viewed_team_activity')->get();
        foreach (["team_task_id={$this->task->id}", "team_only=1&employee_id={$this->member->id}"] as $query) {
            $this->actingAs($this->admin)->getJson("/api/admin/browser-history/events?{$query}")->assertOk()
                ->assertJsonCount(1, 'events')->assertJsonPath('events.0.team_task.title', 'Fix checkout');
            $this->actingAs($this->admin)->getJson("/api/admin/browser-history/summary?{$query}")->assertOk()->assertJsonPath('totals.visits', 1);
        }
        foreach (["team_task_id={$this->task->id}", "team_only=1&user_id={$this->member->id}"] as $query) {
            $this->actingAs($this->admin)->getJson("/api/admin/browser-history/snapshots?{$query}")->assertOk()
                ->assertJsonCount(1, 'snapshots')->assertJsonPath('snapshots.0.id', $during->id)->assertJsonPath('snapshots.0.team_task.id', $this->task->id);
        }
        // One line for each screen opened, however many requests it took.
        $this->assertSame([TeamTask::class, User::class], $views()->pluck('subject_type')->all());
        $this->at('2026-12-02 12:00:00');
        $this->actingAs($this->admin)->getJson("/api/admin/browser-history/events?team_task_id={$this->task->id}")->assertOk();
        $this->assertCount(3, $views());

        $this->actingAs($this->admin)->get("/api/admin/browser-history/snapshots/{$during->id}/image")->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'viewed_snapshot')->count());
        $this->actingAs($this->admin)->getJson('/api/admin/browser-history/events?team_only=1')->assertUnprocessable();
    }

    public function test_the_notice_says_team_tasks_are_recorded_and_only_for_administrators(): void
    {
        $notice = app(MonitoringPolicy::class)->disclosure();
        $history = collect($notice['categories'])->firstWhere('key', 'browser_history')['description'];
        $this->assertStringContainsString('timer running on an internal team task', $history);
        $this->assertStringContainsString('internal team task', $notice['viewers']);
    }
}
