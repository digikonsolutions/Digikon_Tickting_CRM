<?php

namespace Tests\Feature;

use App\Models\ProjectAction;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Notifications\WorkReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** The one thing to do about each ticket: chosen by rules, applied with one click, never sent twice in a day. */
class TicketNextActionTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWeek();
    }

    private function ticket($project, string $title, string $status = 'in_progress', ?int $dueInDays = null): Ticket
    {
        $ticket = Ticket::create(['work_item_id' => $project->id, 'agency_id' => $project->agency_id, 'title' => $title, 'description' => 'd', 'estimated_hours' => 1, 'position' => 0]);
        $ticket->forceFill(['status' => $status, 'due_date' => $dueInDays === null ? null : $this->today->addDays($dueInDays)->toDateString()])->save();

        return $ticket->fresh();
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\User, 2: \App\Models\WorkItem, 3: \App\Models\Assignment} */
    private function world(): array
    {
        $agency = $this->makeAgency('Northwind');
        $owner = $this->makeOwner($agency);
        $cara = $this->makeClient($agency, 'Cara Client');
        $assignment = $this->hold($this->makeEmployee('Ann Secret'), $agency, $cara);
        $project = $this->book($assignment, 'in_progress', [[$this->today->addDays(3), 2]], $this->today->addDays(30), 'Site');

        return [$owner, $cara, $project, $assignment];
    }

    public function test_each_ticket_gets_the_one_next_action_that_fits_and_clients_get_none(): void
    {
        [$owner, $cara, $project] = $this->world();
        $late = $this->ticket($project, 'Late one', 'in_progress', -3);
        $stuck = $this->ticket($project, 'Stuck one');
        Ticket::query()->whereKey($stuck->id)->update(['updated_at' => now()->subDays(9)]);
        $waiting = $this->ticket($project, 'Waiting one', 'in_review');
        $soon = $this->ticket($project, 'Soon one', 'todo', 1);
        $hours = $this->ticket($project, 'Hours one');
        TimeEntry::create(['ticket_id' => $hours->id, 'work_item_id' => $project->id, 'user_id' => $project->employee_id, 'entry_date' => $this->today->toDateString(), 'minutes' => 55, 'source' => 'manual']);
        $this->ticket($project, 'Fine one', 'todo', 10);
        $this->ticket($project, 'Done one', 'done');

        $rows = collect($this->actingAs($owner)->getJson('/api/agency/tickets?per_page=50')->assertOk()->json('tickets'))->keyBy('title');
        $next = fn (string $title): array => [$rows[$title]['next_action']['key'] ?? null, $rows[$title]['next_action']['kind'] ?? null, $rows[$title]['next_action']['label'] ?? null];
        $this->assertSame(['ask_ticket_update', 'apply', 'Ask Ann for an update'], $next('Late one'));
        $this->assertStringContainsString(($late->key ?: "ticket #{$late->id}")." is 3 days past its due date", $rows['Late one']['next_action']['note']);
        $this->assertStringContainsString(($stuck->key ?: "ticket #{$stuck->id}")." has had no update for 9 days", $rows['Stuck one']['next_action']['note']);
        $this->assertSame(['review_ticket', 'link', 'Review it'], $next('Waiting one'));
        $this->assertSame("/tickets/{$waiting->key}", $rows['Waiting one']['next_action']['to']);
        $this->assertSame(['open_ticket', 'link', 'Check it has started'], $next('Soon one'));
        $this->assertSame(['review_hours', 'link', 'Review the hours'], $next('Hours one'));
        $this->assertSame([null, null, null], $next('Fine one'));
        $this->assertSame([null, null, null], $next('Done one'));
        $this->assertNotNull($soon);

        // Clients are shown no actions.
        $row = $this->actingAs($cara)->getJson('/api/agency/tickets')->assertOk()->json('tickets.0');
        $this->assertNull($row['next_action']);
    }

    public function test_asking_for_an_update_sends_the_note_as_read_once_a_day_and_can_be_undone(): void
    {
        Notification::fake();
        [$owner, $cara, $project, $assignment] = $this->world();
        $late = $this->ticket($project, 'Late one', 'in_progress', -3);

        $this->actingAs($owner)->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update', 'note' => '  Hi, where does this stand by 3pm?  '])
            ->assertCreated()->assertJsonPath('applied', true)->assertJsonPath('note', 'Hi, where does this stand by 3pm?');
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 1);
        Notification::assertSentTo($assignment->employee, WorkReminder::class, function (WorkReminder $n) use ($assignment, $late): bool {
            $text = json_encode($n->toArray($assignment->employee));

            return str_contains($text, 'Hi, where does this stand by 3pm?') && str_contains($text, $late->key ?: "ticket #{$late->id}") && ! str_contains($text, 'Cara');
        });

        // The same day: nothing more is sent, and the list says it is done.
        $this->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update'])->assertOk()->assertJsonPath('applied', false);
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 1);
        $row = $this->getJson('/api/agency/tickets')->json('tickets.0');
        $this->assertSame(['ask_ticket_update', 'done', 'Asked Ann for an update'], [$row['next_action']['key'], $row['next_action']['kind'], $row['next_action']['label']]);

        // Another ticket, or the project itself, is not blocked by it.
        $other = $this->ticket($project, 'Other late', 'in_progress', -1);
        $this->postJson("/api/agency/tickets/{$other->id}/actions", ['action' => 'ask_update'])->assertCreated();

        // The activity feed shows it with the ticket key, and the owner can take it back while it is unread.
        $feed = $this->getJson('/api/agency/projects/actions/feed')->assertOk();
        $this->assertSame('Asked Ann for an update on '.($other->key ?: "ticket #{$other->id}"), $feed->json('activity.0.text'));
        $id = ProjectAction::query()->where('payload->ticket_id', $late->id)->value('id');
        $this->postJson("/api/agency/projects/actions/{$id}/undo")->assertOk();
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $assignment->employee_id)->where('data->dedupe_key', "ask_update:{$id}")->count());
        $this->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();

        // Not for clients, other agencies, other actions, secrets, or a ticket that is closed.
        $this->actingAs($cara)->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update'])->assertForbidden();
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update'])->assertNotFound();
        $fresh = $this->ticket($project, 'Fresh late', 'in_progress', -2);
        $this->actingAs($owner)->postJson("/api/agency/tickets/{$fresh->id}/actions", ['action' => 'delete_everything'])->assertUnprocessable();
        $this->postJson("/api/agency/tickets/{$fresh->id}/actions", ['action' => 'ask_update', 'note' => 'The login is password: Hunter2hunter2'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/agency/tickets/{$fresh->id}/actions", ['action' => 'ask_update', 'note' => str_repeat('a', 401)])->assertUnprocessable();
        $fresh->forceFill(['status' => 'done'])->save();
        $this->postJson("/api/agency/tickets/{$fresh->id}/actions", ['action' => 'ask_update'])->assertUnprocessable();
    }

    public function test_the_tickets_off_setting_turns_the_ask_into_a_link(): void
    {
        [$owner, , $project] = $this->world();
        $this->ticket($project, 'Late one', 'in_progress', -3);
        $this->actingAs($owner)->putJson('/api/agency/projects/automation', ['ticket_ask' => 'off'])->assertOk();

        $row = $this->getJson('/api/agency/tickets')->json('tickets.0');
        $this->assertSame(['open_ticket', 'link'], [$row['next_action']['key'], $row['next_action']['kind']]);
    }

    public function test_the_ticket_feed_lists_what_needs_a_decision_and_shares_the_activity_with_projects(): void
    {
        Notification::fake();
        [$owner, $cara, $project] = $this->world();
        $waiting = $this->ticket($project, 'Waiting one', 'in_review');
        $late = $this->ticket($project, 'Late one', 'in_progress', -3);
        $this->ticket($project, 'Fine one', 'todo', 10);
        $this->ticket($project, 'Done one', 'done');

        $feed = $this->actingAs($owner)->getJson('/api/agency/projects/actions/feed?scope=tickets')->assertOk();
        $this->assertSame(['Waiting one', 'Late one'], array_column($feed->json('decisions'), 'ticket_title'), 'what waits on the owner comes first');
        $this->assertSame([$waiting->id, 'Site', 'review_ticket'], [$feed->json('decisions.0.ticket_id'), $feed->json('decisions.0.project_title'), $feed->json('decisions.0.next_action.key')]);

        // The project feed is unchanged: it lists projects, not tickets.
        $this->assertArrayNotHasKey('ticket_id', $this->getJson('/api/agency/projects/actions/feed')->json('decisions.0') ?? []);

        // Once asked, a ticket is no longer a decision, and the activity shows on both feeds.
        $this->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();
        $feed = $this->getJson('/api/agency/projects/actions/feed?scope=tickets')->assertOk();
        $this->assertSame(['Waiting one'], array_column($feed->json('decisions'), 'ticket_title'));
        $this->assertStringStartsWith('Asked Ann for an update on ', $feed->json('activity.0.text'));
        $this->assertStringStartsWith('Asked Ann for an update on ', $this->getJson('/api/agency/projects/actions/feed')->json('activity.0.text'));

        $this->getJson('/api/agency/projects/actions/feed?scope=nonsense')->assertUnprocessable();
        $this->actingAs($cara)->getJson('/api/agency/projects/actions/feed?scope=tickets')->assertForbidden();
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->getJson('/api/agency/projects/actions/feed?scope=tickets')->assertJsonPath('decisions', []);
    }

    public function test_the_owner_chooses_auto_ask_or_off_for_tickets_apart_from_projects_and_the_daily_run_is_careful(): void
    {
        Notification::fake();
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.alert.enabled' => true]);
        [$owner, $cara, $project, $assignment] = $this->world();
        $late = $this->ticket($project, 'Late one', 'in_progress', -3);
        $stuck = $this->ticket($project, 'Stuck one');
        Ticket::query()->whereKey($stuck->id)->update(['updated_at' => now()->subDays(9)]);
        $this->ticket($project, 'Waiting one', 'in_review', -4);   // late, but the owner's court: never automatic
        foreach (['A', 'B', 'C'] as $name) {
            $this->ticket($project, "Extra {$name}", 'in_progress', -1);
        }

        $this->actingAs($owner)->getJson('/api/agency/projects/automation')->assertOk()->assertJsonPath('ticket_ask', 'ask')->assertJsonPath('ticket_ai_notes', false)->assertJsonPath('ask_update', 'ask');
        $this->putJson('/api/agency/projects/automation', ['ticket_ask' => 'sideways'])->assertUnprocessable();
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertNothingSent();   // "Ask me" is the default

        // Projects' own setting does not switch tickets on.
        $this->putJson('/api/agency/projects/automation', ['ask_update' => 'auto', 'ticket_ai_notes' => true])->assertOk();
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertNothingSent();

        // Tickets on Auto, with AI wording switched on: the run sends plain notes only, at most 3 to one person, never on waiting tickets.
        $this->putJson('/api/agency/projects/automation', ['ticket_ask' => 'auto'])->assertOk()->assertJsonPath('ticket_ask', 'auto');
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 3);
        $bodies = Notification::sent($assignment->employee, WorkReminder::class)->map(fn ($n) => json_encode($n->toArray($assignment->employee)['body']));
        $this->assertTrue($bodies->every(fn ($b) => ! str_contains($b, 'Quick check-in')), 'the automatic run never uses AI wording');
        $this->assertSame(3, ProjectAction::query()->where('type', 'ask_ticket_update')->where('payload->auto', true)->where('payload->ai', false)->count());
        $this->assertSame(0, ProjectAction::query()->where('payload->ticket_key', 'like', '%Waiting%')->count());

        // Once a day: the next run picks up the other two, never the same three again.
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 5);
        $this->artisan('projects:automate')->assertSuccessful();
        Notification::assertSentToTimes($assignment->employee, WorkReminder::class, 5);
        $this->assertSame(5, ProjectAction::query()->where('type', 'ask_ticket_update')->count());   // the five late or stuck ones, not the waiting one

        // Each lands in the activity feed as an automatic note that can be taken back.
        $activity = $this->getJson('/api/agency/projects/actions/feed?scope=tickets')->json('activity.0');
        $this->assertSame([true, null, true], [$activity['auto'], $activity['by'], $activity['can_undo']]);

        // Only owners change it.
        $this->actingAs($cara)->putJson('/api/agency/projects/automation', ['ticket_ask' => 'auto'])->assertForbidden();
        $this->assertNotNull($late);
    }

    public function test_ai_words_a_ticket_note_only_on_the_owners_button_and_only_if_both_switches_are_on(): void
    {
        Notification::fake();
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.alert.enabled' => true]);
        [$owner, , $project, $assignment] = $this->world();
        $late = $this->ticket($project, 'Late one', 'in_progress', -3);
        $body = fn () => json_encode(Notification::sent($assignment->employee, WorkReminder::class)->last()->toArray($assignment->employee)['body']);

        // The owner has not asked for AI: the draft is the plain note.
        $this->actingAs($owner)->postJson("/api/agency/tickets/{$late->id}/actions/draft")->assertOk()->assertJsonPath('ai', false)->assertJsonPath('note', fn ($n) => str_contains($n, '3 days past its due date'));

        // Switched on: the draft is AI's, with only the ticket title and how far behind it is.
        $this->putJson('/api/agency/projects/automation', ['ticket_ai_notes' => true])->assertOk();
        $draft = $this->postJson("/api/agency/tickets/{$late->id}/actions/draft")->assertOk()->assertJsonPath('ai', true)->json('note');
        $this->assertStringContainsString('Quick check-in on "Late one"', $draft);
        $this->assertStringNotContainsString('Cara', $draft);
        $this->assertStringNotContainsString('Ann', $draft);

        // Sending without writing a note asks AI for the wording; what the owner wrote is sent as written.
        $this->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update'])->assertCreated();
        $this->assertStringContainsString('Quick check-in', $body());
        $this->assertTrue((bool) ProjectAction::query()->where('payload->ticket_id', $late->id)->first()->payload['ai']);
        ProjectAction::query()->delete();
        $this->postJson("/api/agency/tickets/{$late->id}/actions", ['action' => 'ask_update', 'note' => 'My own words'])->assertCreated();
        $this->assertStringContainsString('My own words', $body());

        // The installation's switch is off: plain words, nothing breaks.
        config(['ai.alert.enabled' => false]);
        $this->postJson("/api/agency/tickets/{$late->id}/actions/draft")->assertOk()->assertJsonPath('ai', false);

        // Not for other agencies, and not for a closed ticket.
        $this->actingAs($this->makeOwner($this->makeAgency('Contoso')))->postJson("/api/agency/tickets/{$late->id}/actions/draft")->assertNotFound();
        $late->forceFill(['status' => 'done'])->save();
        $this->actingAs($owner)->postJson("/api/agency/tickets/{$late->id}/actions/draft")->assertUnprocessable();
    }
}