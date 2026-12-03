<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\TeamTask;
use App\Models\User;
use App\Notifications\DailyReminder;
use App\Services\Team\TeamRepeats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Team tasks, Stage E: recurring tasks, the daily due and overdue summary, and the export. */
class TeamPlanningTest extends TestCase
{
    use BuildsAgencyFixtures, RefreshDatabase;

    private User $admin;

    private User $lead;

    private User $member;

    private int $spaceId;

    private int $listId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['support.timezone' => 'Asia/Karachi', 'support.hours.days' => [1, 2, 3, 4, 5]]);
        // Monday.
        $this->travelTo('2027-03-01 08:00:00');
        $this->admin = User::factory()->create(['name' => 'Ada Admin', 'role' => Role::Admin]);
        $this->lead = $this->makeEmployee('Lena Lead');
        $this->member = $this->makeEmployee('Mo');
        $this->spaceId = $this->actingAs($this->admin)->postJson('/api/team/spaces', [
            'name' => 'QA space',
            'members' => [['user_id' => $this->lead->id, 'is_lead' => true], ['user_id' => $this->member->id]],
        ])->json('space.id');
        $this->listId = $this->actingAs($this->lead)->postJson("/api/team/spaces/{$this->spaceId}/lists", ['name' => 'Website'])->json('list.id');
    }

    private function task(array $data = []): TeamTask
    {
        $id = $this->actingAs($this->lead)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Weekly report', ...$data])->assertCreated()->json('task.id');

        return TeamTask::findOrFail($id);
    }

    private function change(User $who, TeamTask $task, array $data)
    {
        return $this->actingAs($who)->patchJson("/api/team/tasks/{$task->id}", $data);
    }

    public function test_only_a_lead_or_admin_sets_a_repeat_and_it_needs_a_due_date(): void
    {
        $task = $this->task(['assignee_ids' => [$this->member->id]]);
        $this->change($this->lead, $task, ['repeat_every' => 'weekly'])->assertStatus(422)->assertJsonValidationErrors('due_date');
        $this->change($this->member, $task, ['repeat_every' => 'weekly', 'due_date' => '2027-03-05'])->assertForbidden();
        $this->change($this->lead, $task, ['repeat_every' => 'hourly'])->assertStatus(422);
        $this->change($this->lead, $task, ['repeat_every' => 'weekly', 'due_date' => '2027-03-05'])->assertOk()
            ->assertJsonPath('task.repeat_every', 'weekly')->assertJsonPath('task.permissions.set_repeat', true);
        // The member still edits the rest, and a due date cannot be taken from a repeating task.
        $this->change($this->member, $task, ['status' => 'in_progress'])->assertOk()->assertJsonPath('task.permissions.set_repeat', false);
        $this->change($this->lead, $task, ['due_date' => null])->assertStatus(422);

        $sub = $this->task(['title' => 'Step', 'parent_id' => $task->id]);
        $this->change($this->lead, $sub, ['repeat_every' => 'weekly', 'due_date' => '2027-03-05'])->assertStatus(422);
        $this->actingAs($this->member)->postJson("/api/team/lists/{$this->listId}/tasks", ['title' => 'Mine', 'repeat_every' => 'daily', 'due_date' => '2027-03-05'])->assertForbidden();
    }

    public function test_finishing_a_repeating_task_makes_the_next_one_once(): void
    {
        $task = $this->task(['assignee_ids' => [$this->member->id], 'start_date' => '2027-03-03', 'due_date' => '2027-03-05', 'repeat_every' => 'weekly', 'tags' => ['Report'], 'estimate_hours' => 2]);
        $this->actingAs($this->lead)->postJson("/api/team/tasks/{$task->id}/checklist", ['title' => 'Collect numbers'])->assertCreated();
        $this->actingAs($this->lead)->patchJson('/api/team/checklist/'.$task->checklist()->first()->id, ['done' => true])->assertOk();
        $this->task(['title' => 'Send it', 'parent_id' => $task->id, 'due_date' => '2027-03-04', 'status' => 'in_progress']);

        $this->change($this->member, $task, ['status' => 'done'])->assertOk()->assertJsonPath('task.repeat_every', null)->assertJsonPath('task.history.0.action', 'next_made');

        $next = TeamTask::query()->whereNull('parent_id')->where('id', '!=', $task->id)->sole();
        $this->assertSame(['todo', 'weekly', '2027-03-10', '2027-03-12'], [$next->status, $next->repeat_every, $next->start_date->toDateString(), $next->due_date->toDateString()]);
        $this->assertSame([$this->member->id], $next->assignees->pluck('id')->all());
        $this->assertSame(['Report'], $next->tags->pluck('name')->all());
        $this->assertFalse($next->checklist->first()->is_done);
        $sub = $next->subtasks->sole();
        $this->assertSame(['Send it', 'todo', '2027-03-11'], [$sub->title, $sub->status, $sub->due_date->toDateString()]);

        // Reopening and finishing the old one again makes nothing more.
        $this->change($this->lead, $task, ['status' => 'todo'])->assertOk();
        $this->change($this->lead, $task, ['status' => 'done'])->assertOk();
        $this->assertSame(2, TeamTask::query()->whereNull('parent_id')->count());
    }

    public function test_the_morning_run_makes_the_next_one_after_the_due_date_and_skips_missed_dates(): void
    {
        $task = $this->task(['assignee_ids' => [$this->member->id], 'due_date' => '2027-03-01', 'repeat_every' => 'weekly']);
        $this->artisan('team:run-repeats')->expectsOutput('Made: 0')->assertSuccessful();

        // Nothing ran for three weeks, and the member has left the space meanwhile.
        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->spaceId}", ['members' => [['user_id' => $this->lead->id, 'is_lead' => true]]])->assertOk();
        $this->travelTo('2027-03-23 08:00:00');
        $this->artisan('team:run-repeats')->expectsOutput('Made: 1')->assertSuccessful();
        $this->artisan('team:run-repeats')->expectsOutput('Made: 0')->assertSuccessful();

        $next = TeamTask::query()->where('id', '!=', $task->id)->sole();
        $this->assertSame('2027-03-29', $next->due_date->toDateString());
        $this->assertCount(0, $next->assignees);
        $this->assertNull($task->fresh()->repeat_every);
    }

    public function test_an_archived_space_makes_nothing_until_it_is_restored(): void
    {
        $this->task(['due_date' => '2027-03-01', 'repeat_every' => 'weekly']);
        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->spaceId}", ['archived' => true])->assertOk();
        $this->travelTo('2027-03-03 08:00:00');
        $this->artisan('team:run-repeats')->expectsOutput('Made: 0');
        $this->actingAs($this->admin)->patchJson("/api/team/spaces/{$this->spaceId}", ['archived' => false])->assertOk();
        $this->artisan('team:run-repeats')->expectsOutput('Made: 1');
    }

    public function test_next_dates(): void
    {
        $repeats = app(TeamRepeats::class);
        $next = fn (string $due, string $every, ?int $day = null, string $today = '2027-01-01'): string => $repeats->nextDue(CarbonImmutable::parse($due), $every, $day, CarbonImmutable::parse($today))->toDateString();

        // Friday to Monday: only working days.
        $this->assertSame('2027-03-08', $next('2027-03-05', 'daily'));
        $this->assertSame('2027-03-19', $next('2027-03-05', 'two_weeks'));
        // The end of a short month does not become the new day for good.
        $this->assertSame('2027-02-28', $next('2027-01-31', 'monthly', 31));
        $this->assertSame('2027-03-31', $next('2027-02-28', 'monthly', 31));
        $this->assertSame('2027-06-30', $next('2027-02-28', 'monthly', 31, '2027-06-02'));
    }

    public function test_the_morning_summary_tells_assignees_and_leads_once(): void
    {
        Notification::fake();
        $this->task(['title' => 'Late one', 'assignee_ids' => [$this->member->id], 'due_date' => '2027-02-26']);
        $this->task(['title' => 'Today one', 'assignee_ids' => [$this->member->id], 'due_date' => '2027-03-01']);
        $this->task(['title' => 'Nobody yet', 'due_date' => '2027-03-01']);
        $this->task(['title' => 'Finished', 'assignee_ids' => [$this->member->id], 'due_date' => '2027-02-26', 'status' => 'done']);
        $this->task(['title' => 'Later', 'assignee_ids' => [$this->member->id], 'due_date' => '2027-03-04']);
        $outsider = $this->makeEmployee('Out');
        Notification::fake();

        $this->artisan('team:daily-summary --dry-run')->expectsOutput('Would send: 2');
        Notification::assertNothingSent();
        $this->artisan('team:daily-summary')->expectsOutput('Sent: 2');

        $body = function (User $who): string {
            $text = '';
            Notification::assertSentTo($who, DailyReminder::class, function (DailyReminder $notice) use ($who, &$text): bool {
                $text = $notice->toArray($who)['body'];

                return true;
            });

            return $text;
        };
        $this->assertSame('Your tasks: 1 due today, 1 overdue. "Late one", "Today one".', $body($this->member));
        $this->assertSame('In the teams you lead: 2 due today, 1 overdue (1 with nobody assigned). "Late one", "Today one", "Nobody yet".', $body($this->lead));
        Notification::assertNotSentTo([$outsider, $this->admin], DailyReminder::class);
    }

    public function test_when_nobody_leads_a_space_the_admin_hears_about_its_late_tasks(): void
    {
        $space = $this->actingAs($this->admin)->postJson('/api/team/spaces', ['name' => 'No lead', 'members' => [['user_id' => $this->member->id]]])->assertCreated()->json('space.id');
        $list = $this->actingAs($this->admin)->postJson("/api/team/spaces/{$space}/lists", ['name' => 'Loose ends'])->assertCreated()->json('list.id');
        $this->actingAs($this->admin)->postJson("/api/team/lists/{$list}/tasks", ['title' => 'Orphan', 'due_date' => '2027-02-26'])->assertCreated();
        Notification::fake();

        $this->artisan('team:daily-summary')->expectsOutput('Sent: 1');

        $text = '';
        Notification::assertSentTo($this->admin, DailyReminder::class, function (DailyReminder $notice) use (&$text): bool {
            $text = $notice->toArray($this->admin)['body'];

            return true;
        });
        $this->assertSame('In the teams you lead: 1 overdue (1 with nobody assigned). "Orphan".', $text);
        Notification::assertNotSentTo([$this->lead, $this->member], DailyReminder::class);
    }

    public function test_a_deactivated_lead_counts_as_no_lead_so_the_admin_hears(): void
    {
        $this->task(['title' => 'Late one', 'due_date' => '2027-02-26']);
        $this->lead->forceFill(['is_active' => false])->save();
        Notification::fake();

        $this->artisan('team:daily-summary')->expectsOutput('Sent: 1');

        Notification::assertSentTo($this->admin, DailyReminder::class);
        Notification::assertNotSentTo($this->lead, DailyReminder::class);
    }

    public function test_the_summary_is_not_repeated_on_a_second_run(): void
    {
        $this->task(['assignee_ids' => [$this->member->id], 'due_date' => '2027-03-01']);
        $this->artisan('team:daily-summary')->expectsOutput('Sent: 2');
        $this->artisan('team:daily-summary')->expectsOutput('Sent: 0');
        $this->assertSame(1, $this->member->notifications()->where('data->dedupe_key', 'team-due:2027-03-01')->count());
    }

    public function test_the_lead_and_admin_export_tasks_and_nobody_else(): void
    {
        $task = $this->task(['title' => '=HYPERLINK("x")', 'assignee_ids' => [$this->member->id], 'due_date' => '2027-02-26', 'repeat_every' => 'monthly']);
        $this->task(['title' => 'Step', 'parent_id' => $task->id]);
        $url = "/api/team/spaces/{$this->spaceId}/export";

        $this->actingAs($this->member)->get($url)->assertForbidden();
        $this->actingAs($this->makeEmployee('Out'))->get($url)->assertNotFound();
        $this->actingAs($this->admin)->get($url)->assertOk();
        $csv = $this->actingAs($this->lead)->get($url)->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString(',Website,Step,"\'=HYPERLINK', $csv);
        $this->assertStringContainsString('2027-02-26,yes,"Every month"', $csv);
        $this->assertCount(3, array_filter(explode("\n", $csv)));
        $this->actingAs($this->member)->getJson("/api/team/spaces/{$this->spaceId}")->assertJsonPath('space.permissions.export', false);
    }
}
