<?php

namespace Tests\Feature;

use App\Models\ProjectAction;
use App\Models\Ticket;
use App\Notifications\ProjectsReportNotice;
use App\Notifications\WorkReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** The one thing to do about each project: chosen by rules, applied with one click, never sent twice in a day. */
class ProjectNextActionTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    private function ticket($project, string $status): void
    {
        $ticket = Ticket::create(['work_item_id' => $project->id, 'agency_id' => $project->agency_id, 'title' => 'T', 'description' => 'd', 'estimated_hours' => 1, 'position' => 0]);
        $ticket->forceFill(['status' => $status])->save();
    }

    public function test_each_project_gets_the_one_next_action_that_fits_and_clients_get_none(): void
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $ann = $this->hold($this->makeEmployee('Ann Secret'), $agency, $cara);
        $late = $this->book($ann, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');
        $waiting = $this->book($ann, 'in_progress', [[$this->today->addDay(), 2]], $this->today->addDays(20), 'Waiting site');
        $this->ticket($waiting, 'in_review');
        $this->ticket($waiting, 'waiting_on_client');
        $unbooked = $this->book($ann, 'scheduled', [[$this->today->subDays(3), 2]], $this->today->addDays(3), 'Unbooked site');
        $this->ticket($unbooked, 'todo');
        $this->book($ann, 'in_progress', [[$this->today->addDay(), 2]], $this->today->addDays(20), 'Fine site');
        $done = $this->book($ann, 'completed', [[$this->today->subDays(4), 2]], $this->today->subDays(3), 'Done site');
        $done->forceFill(['completed_at' => now()->subDays(2)])->save();

        $rows = collect($this->actingAs($owner)->getJson('/api/agency/projects?per_page=50')->assertOk()->json('projects'))->keyBy('title');

        $this->assertSame(['ask_update', 'apply', 'Ask Ann for an update'], [$rows['Late site']['next_action']['key'], $rows['Late site']['next_action']['kind'], $rows['Late site']['next_action']['label']]);
        $this->assertSame(['review_tickets', 'link', 'Review 2 tickets'], [$rows['Waiting site']['next_action']['key'], $rows['Waiting site']['next_action']['kind'], $rows['Waiting site']['next_action']['label']]);
        $this->assertSame("/agency/tickets?project={$waiting->id}&waiting=you", $rows['Waiting site']['next_action']['to']);
        $this->assertSame('review_plan', $rows['Unbooked site']['next_action']['key']);
        $this->assertNull($rows['Fine site']['next_action']);
        $this->assertSame(['send_report', "/agency/projects/{$done->id}/report"], [$rows['Done site']['next_action']['key'], $rows['Done site']['next_action']['to']]);

        // Once a report has been shared for the project, nothing is left to do on it.
        DB::table('client_report_shares')->insert(['agency_id' => $agency->id, 'client_id' => $cara->id, 'work_item_id' => $done->id, 'created_by' => $owner->id, 'month' => null,
            'token_hash' => hash('sha256', 'x'), 'token' => 'x', 'payload' => '{}', 'views' => 0, 'expires_at' => now()->addDays(5), 'created_at' => now(), 'updated_at' => now()]);
        $again = collect($this->actingAs($owner)->getJson('/api/agency/projects?per_page=50')->json('projects'))->keyBy('title');
        $this->assertNull($again['Done site']['next_action']);

        $this->actingAs($cara)->getJson('/api/agency/projects?per_page=50')->assertOk();
        $this->assertSame([], array_filter(array_column($this->actingAs($cara)->getJson('/api/agency/projects?per_page=50')->json('projects'), 'next_action')));
    }

    public function test_applying_ask_for_an_update_notifies_the_employee_once_a_day(): void
    {
        Notification::fake();
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $cara);
        $late = $this->book($assignment, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');

        $this->actingAs($owner)->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated()->assertJsonPath('applied', true);
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 1);
        Notification::assertSentTo($assignment->employee, WorkReminder::class, function (WorkReminder $n) use ($assignment): bool {
            $text = json_encode($n->toArray($assignment->employee));

            return str_contains($text, 'Late site') && str_contains($text, '2 days past its due date') && ! str_contains($text, 'Cara');
        });
        $this->assertSame(1, ProjectAction::query()->where('work_item_id', $late->id)->count());

        // A second click the same day sends nothing more; the list shows it as done.
        $this->actingAs($owner)->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertOk()->assertJsonPath('applied', false);
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 1);
        $row = $this->getJson('/api/agency/projects')->json('projects.0');
        $this->assertSame(['ask_update', 'done', 'Asked Ann for an update'], [$row['next_action']['key'], $row['next_action']['kind'], $row['next_action']['label']]);

        // Not for clients, other agencies, other actions, or a project that is no longer open.
        $this->actingAs($cara)->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertForbidden();
        $this->actingAs($owner)->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'delete_everything'])->assertUnprocessable();
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertNotFound();
        $late->forceFill(['status' => 'completed'])->save();
        $this->actingAs($owner)->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertUnprocessable();
    }

    public function test_the_feed_lists_decisions_and_activity_and_an_unread_ask_can_be_undone(): void
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $cara);
        $late = $this->book($assignment, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');
        $waiting = $this->book($assignment, 'in_progress', [[$this->today->addDay(), 2]], $this->today->addDays(20), 'Waiting site');
        $this->ticket($waiting, 'in_review');

        $feed = $this->actingAs($owner)->getJson('/api/agency/projects/actions/feed')->assertOk();
        $this->assertSame(['Waiting site', 'Late site'], array_column($feed->json('decisions'), 'project_title'), 'tickets waiting on the owner come first');
        $this->assertSame([], $feed->json('activity'));

        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();
        $feed = $this->getJson('/api/agency/projects/actions/feed')->assertOk();
        $this->assertSame(['Waiting site'], array_column($feed->json('decisions'), 'project_title'), 'what is already done is no longer a decision');
        $this->assertSame(['Asked Ann for an update', true, false], [$feed->json('activity.0.text'), $feed->json('activity.0.can_undo'), $feed->json('activity.0.undone')]);
        // The owner can read exactly what the employee was sent, and how they were told.
        $this->assertStringContainsString('2 days past its due date', (string) $feed->json('activity.0.note'));
        $this->assertSame(['Ann', ['database']], [$feed->json('activity.0.to_name'), $feed->json('activity.0.channels')]);

        $id = $feed->json('activity.0.id');
        $this->postJson("/api/agency/projects/actions/{$id}/undo")->assertOk();
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $assignment->employee_id)->where('data->dedupe_key', "ask_update:{$id}")->count());
        $this->postJson("/api/agency/projects/actions/{$id}/undo")->assertUnprocessable();
        $this->assertTrue($this->getJson('/api/agency/projects/actions/feed')->json('activity.0.undone'));

        // After an undo the project can be asked again.
        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();
        $second = $this->getJson('/api/agency/projects/actions/feed')->json('activity.0.id');

        // Once the employee has read it, it cannot be unsent.
        DB::table('notifications')->where('data->dedupe_key', "ask_update:{$second}")->update(['read_at' => now()]);
        $this->postJson("/api/agency/projects/actions/{$second}/undo")->assertUnprocessable();

        // Not for clients or other agencies.
        $this->actingAs($cara)->getJson('/api/agency/projects/actions/feed')->assertForbidden();
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->postJson("/api/agency/projects/actions/{$second}/undo")->assertNotFound();
    }

    public function test_the_owner_chooses_auto_ask_or_off_and_the_daily_run_only_acts_on_auto(): void
    {
        Notification::fake();
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $cara);
        $late = $this->book($assignment, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');

        $this->actingAs($owner)->getJson('/api/agency/projects/automation')->assertOk()->assertJsonPath('ask_update', 'ask')->assertJsonPath('ai_notes', false);
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertNothingSent();   // "Ask me" is the default: nothing goes out by itself

        $this->putJson('/api/agency/projects/automation', ['ask_update' => 'sideways'])->assertUnprocessable();
        $this->putJson('/api/agency/projects/automation', ['ask_update' => 'off'])->assertOk()->assertJsonPath('ask_update', 'off');
        $this->assertNull($this->getJson('/api/agency/projects')->json('projects.0.next_action'), 'Off: it is never suggested');
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertNothingSent();

        $this->putJson('/api/agency/projects/automation', ['ask_update' => 'auto'])->assertOk();
        $this->assertSame([], $this->getJson('/api/agency/projects/actions/feed')->json('decisions'), 'Auto: not left for the owner to decide');
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 1);
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 1);   // once a day

        $activity = $this->getJson('/api/agency/projects/actions/feed')->json('activity.0');
        $this->assertSame([true, null, true], [$activity['auto'], $activity['by'], $activity['can_undo']]);
        $this->postJson("/api/agency/projects/actions/{$activity['id']}/undo")->assertOk();

        // Only owners change it, and only for their own agency.
        $this->actingAs($cara)->putJson('/api/agency/projects/automation', ['ask_update' => 'auto'])->assertForbidden();
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->getJson('/api/agency/projects/automation')->assertJsonPath('ask_update', 'ask');
    }

    public function test_ai_words_the_note_only_when_both_switches_are_on_and_falls_back_to_plain_words(): void
    {
        Notification::fake();
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.alert.enabled' => true]);
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $this->makeClient($agency, 'Cara Client'));
        $late = $this->book($assignment, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');
        $body = fn () => json_encode(Notification::sent($assignment->employee, WorkReminder::class)->last()->toArray($assignment->employee)['body']);

        // The installation offers it, the owner has not asked for it: plain words.
        $this->actingAs($owner)->getJson('/api/agency/projects/automation')->assertJsonPath('ai_available', true)->assertJsonPath('ai_notes', false);
        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();
        $this->assertStringContainsString('2 days past its due date', $body());
        $this->assertStringNotContainsString('Quick check-in', $body());

        // Owner switches it on: the AI sentence, still without any client or employee name.
        $this->putJson('/api/agency/projects/automation', ['ai_notes' => true])->assertOk()->assertJsonPath('ai_notes', true);
        ProjectAction::query()->delete();
        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();
        $this->assertStringContainsString('Quick check-in on \"Late site\"', $body());
        $this->assertStringNotContainsString('Cara', $body());
        $this->assertStringNotContainsString('Ann', $body());

        // The installation's switch is off: back to plain words, nothing breaks.
        config(['ai.alert.enabled' => false]);
        ProjectAction::query()->delete();
        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();
        $this->assertStringContainsString('2 days past its due date', $body());
    }

    public function test_the_scheduled_report_goes_to_the_owner_and_only_if_chosen_to_each_client_once_per_period(): void
    {
        Notification::fake();
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $dan = $this->makeClient($agency, 'Dan Client');
        $ann = $this->makeEmployee('Ann Secret');
        $lateSite = $this->book($this->hold($ann, $agency, $cara), 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');
        $this->ticket($lateSite, 'in_progress');
        $review = Ticket::query()->latest('id')->first();
        $review->forceFill(['status' => 'in_review', 'updated_at' => now()->subDays(3)])->saveQuietly();
        $this->ticket($lateSite, 'in_progress');
        Ticket::query()->latest('id')->first()->forceFill(['due_date' => $this->today->subDay()->toDateString()])->save();
        $this->book($this->hold($this->makeEmployee('Bo'), $agency, $cara), 'in_progress', [[$this->today->addDay(), 2]], $this->today->addDays(30), 'Fine site');
        $this->actingAs($owner)->getJson('/api/agency/projects/automation')->assertJsonPath('report_schedule', 'off')->assertJsonPath('report_to_clients', false);

        $monday = $this->today->next('Monday');
        $this->travelTo($monday);
        $this->artisan('projects:report')->assertSuccessful();
        Notification::assertNothingSent();   // off by default

        $this->putJson('/api/agency/projects/automation', ['report_schedule' => 'daily'])->assertUnprocessable();
        $this->putJson('/api/agency/projects/automation', ['report_schedule' => 'weekly'])->assertOk()->assertJsonPath('report_schedule', 'weekly');
        $this->artisan('projects:report')->assertSuccessful();
        Notification::assertSentToTimes($owner, ProjectsReportNotice::class, 1);
        Notification::assertNotSentTo($cara, ProjectsReportNotice::class);
        Notification::assertSentTo($owner, ProjectsReportNotice::class, function (ProjectsReportNotice $n) use ($owner): bool {
            $lines = $n->toArray($owner)['body'].json_encode($n->payload['lines']);

            return str_contains($lines, '2 open projects: 1 on track, 0 at risk, 1 late.') && str_contains($lines, 'Late site (late')
                && str_contains($lines, '2 open tickets: 1 waiting on you (1 for 2 days or more), 1 late, 0 stuck, 0 at risk.');
        });

        // The same Monday again repeats nothing in the app (the dedupe key lives on the stored notice).
        $this->travelTo($monday->addDay());
        $this->artisan('projects:report')->assertSuccessful();   // not a Monday: nothing due
        Notification::assertSentToTimes($owner, ProjectsReportNotice::class, 1);

        // Include clients: Cara hears about her own projects in plain words; Dan has none and hears nothing.
        $this->travelTo($monday->addWeek());
        $this->putJson('/api/agency/projects/automation', ['report_to_clients' => true])->assertOk()->assertJsonPath('report_to_clients', true);
        $this->artisan('projects:report')->assertSuccessful();
        Notification::assertSentToTimes($cara, ProjectsReportNotice::class, 1);
        Notification::assertNotSentTo($dan, ProjectsReportNotice::class);
        Notification::assertSentTo($cara, ProjectsReportNotice::class, function (ProjectsReportNotice $n): bool {
            $text = json_encode($n->payload['lines']);

            return str_contains($text, 'Late site: past the planned date') && str_contains($text, 'Fine site: on schedule') && ! str_contains($text, 'Ann') && ! str_contains($text, 'hours') && ! str_contains($text, 'ticket');
        });

        // Monthly: only on the 1st.
        $this->putJson('/api/agency/projects/automation', ['report_schedule' => 'monthly'])->assertOk();
        $this->travelTo($monday->addWeeks(2)->startOfMonth()->addMonth());
        $this->artisan('projects:report')->assertSuccessful();
        Notification::assertSentToTimes($owner, ProjectsReportNotice::class, 3);

        // Clients cannot change the schedule.
        $this->actingAs($cara)->putJson('/api/agency/projects/automation', ['report_schedule' => 'weekly'])->assertForbidden();
    }

    public function test_the_owner_sees_the_note_first_and_can_send_their_own_words(): void
    {
        Notification::fake();
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.alert.enabled' => true]);
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $this->makeClient($agency, 'Cara Client'));
        $late = $this->book($assignment, 'in_progress', [[$this->today->subDays(5), 2]], $this->today->subDays(2), 'Late site');
        $body = fn () => (string) Notification::sent($assignment->employee, WorkReminder::class)->last()->toArray($assignment->employee)['body'];

        // The suggested note travels with the action, so the owner reads exactly what would be sent.
        $action = $this->actingAs($owner)->getJson('/api/agency/projects')->json('projects.0.next_action');
        $this->assertSame('It is 2 days past its due date. Please add a note on the project, or tell your manager what is needed to finish it.', $action['note']);
        $this->assertSame('Ann', $action['to_name']);

        // The draft is the plain note until the owner chooses AI wording; then it is AI's, still only a draft: nothing is sent.
        $this->postJson("/api/agency/projects/{$late->id}/actions/draft")->assertOk()->assertJsonPath('ai', false)->assertJsonPath('note', $action['note']);
        $this->putJson('/api/agency/projects/automation', ['ai_notes' => true])->assertOk();
        $draft = $this->postJson("/api/agency/projects/{$late->id}/actions/draft")->assertOk()->assertJsonPath('ai', true)->json('note');
        $this->assertStringContainsString('Quick check-in on "Late site"', $draft);
        Notification::assertNothingSent();

        // Their own words are sent exactly as written, even with AI wording on.
        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update', 'note' => '  Hi, can you share where the dashboard stands by 3pm?  '])->assertCreated();
        $this->assertSame('Hi, can you share where the dashboard stands by 3pm?', $body());
        $entry = $this->getJson('/api/agency/projects/actions/feed')->json('activity.0');
        $this->assertSame('Hi, can you share where the dashboard stands by 3pm?', $entry['note']);

        // A note that looks like it holds a secret, or is too long, is refused and nothing is sent.
        ProjectAction::query()->delete();
        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update', 'note' => 'The login is password: Hunter2hunter2'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/agency/projects/{$late->id}/actions", ['action' => 'ask_update', 'note' => str_repeat('a', 401)])->assertUnprocessable();
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 1);

        // Only the owner of that agency can ask for a draft.
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->postJson("/api/agency/projects/{$late->id}/actions/draft")->assertNotFound();
    }
}