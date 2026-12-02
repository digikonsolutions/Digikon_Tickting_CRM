<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\DeskMessage;
use App\Models\DeskSetting;
use App\Models\DeskThread;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Notifications\DeskNotice;
use App\Services\AwayDesk\Availability;
use App\Services\AwayDesk\Desk;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The away desk. "Now" is Wednesday 2026-03-04 02:00 UTC: the middle of the night for an owner who works 09:00 to 18:00
 * UTC on weekdays.
 */
class AwayDeskTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private User $otherClient;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-03-04 02:00:00');
        Notification::fake();

        $this->agency = Agency::create(['name' => 'Alpha', 'ticket_prefix' => 'ALPH']);
        $beta = Agency::create(['name' => 'Beta', 'ticket_prefix' => 'BETA']);
        $make = fn (string $name, Role $role, Agency $agency) => User::factory()->create(['name' => $name, 'role' => $role, 'agency_id' => $agency->id]);
        $this->owner = $make('Olive Owner', Role::AgencyOwner, $this->agency);
        $this->client = $make('Carl One', Role::AgencyClient, $this->agency);
        $this->otherClient = $make('Cara Two', Role::AgencyClient, $this->agency);
        $this->stranger = $make('Otto Beta', Role::AgencyOwner, $beta);
        $this->settings();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---- away hours -----------------------------------------------------------------------------------

    public function test_away_follows_working_hours_in_the_owners_timezone(): void
    {
        $availability = app(Availability::class);
        $settings = new DeskSetting(['away_now' => false, 'work_days' => [1, 2, 3, 4, 5], 'work_start' => '09:00', 'work_end' => '18:00', 'timezone' => 'Asia/Karachi']);
        $away = fn (string $utc): bool => $availability->isAway($settings, CarbonImmutable::parse($utc, 'UTC'));

        $this->assertTrue($away('2026-03-04 03:59:00'));   // 08:59 in Karachi
        $this->assertFalse($away('2026-03-04 04:00:00'));  // 09:00
        $this->assertFalse($away('2026-03-04 12:59:00'));  // 17:59
        $this->assertTrue($away('2026-03-04 13:00:00'));   // 18:00
        $this->assertTrue($away('2026-03-07 07:00:00'));   // Saturday
        $settings->away_now = true;
        $this->assertTrue($away('2026-03-04 07:00:00'));
    }

    public function test_overnight_hours_belong_to_the_day_they_start(): void
    {
        $settings = new DeskSetting(['away_now' => false, 'work_days' => [5], 'work_start' => '20:00', 'work_end' => '04:00', 'timezone' => 'UTC']);
        $away = fn (string $utc): bool => app(Availability::class)->isAway($settings, CarbonImmutable::parse($utc, 'UTC'));

        $this->assertFalse($away('2026-03-06 21:00:00')); // Friday evening
        $this->assertFalse($away('2026-03-07 03:00:00')); // early Saturday, still Friday's shift
        $this->assertTrue($away('2026-03-07 21:00:00'));  // Saturday evening
        $this->assertTrue($away('2026-03-06 03:00:00'));  // early Friday: Thursday is not worked
    }

    // ---- who may use it -------------------------------------------------------------------------------

    public function test_only_the_right_roles_reach_each_side(): void
    {
        $this->getJson('/api/agency/desk')->assertUnauthorized();
        $this->getJson('/api/agency/desk/inbox')->assertUnauthorized();
        $this->actingAs($this->owner)->getJson('/api/agency/desk')->assertForbidden();
        $this->actingAs($this->client)->getJson('/api/agency/desk/inbox')->assertForbidden();
        $this->actingAs($this->client)->putJson('/api/agency/desk/settings', [])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->getJson('/api/agency/desk/inbox')->assertForbidden();
        $this->agency->update(['status' => 'suspended']);
        $this->actingAs($this->client->fresh())->postJson('/api/agency/desk/messages', ['message' => 'hi'])->assertForbidden();
    }

    public function test_it_is_off_until_the_owner_switches_it_on(): void
    {
        DeskSetting::query()->delete();

        $this->actingAs($this->client)->getJson('/api/agency/desk')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('away', false);
        $this->actingAs($this->client)->postJson('/api/agency/desk/messages', ['message' => 'hello'])->assertForbidden();
        $this->actingAs($this->owner)->getJson('/api/agency/desk/inbox')->assertJsonPath('settings.enabled', false)->assertJsonPath('settings.saved', false);
        $this->assertSame(0, DeskMessage::query()->count());
    }

    public function test_one_client_and_one_agency_never_see_another(): void
    {
        $this->send('I need a new page for the secret launch');
        $thread = DeskThread::query()->sole();

        $this->actingAs($this->otherClient)->getJson('/api/agency/desk')->assertJsonPath('messages', []);
        $this->actingAs($this->stranger)->getJson('/api/agency/desk/inbox')->assertOk()->assertJsonPath('threads', [])->assertJsonPath('report.messages_24h', 0);
        $this->actingAs($this->stranger)->getJson("/api/agency/desk/threads/{$thread->id}")->assertNotFound();
        $this->actingAs($this->stranger)->postJson("/api/agency/desk/threads/{$thread->id}/reply", ['message' => 'x'])->assertNotFound();
        $this->actingAs($this->stranger)->postJson("/api/agency/desk/threads/{$thread->id}/done")->assertNotFound();
    }

    // ---- what the assistant says ----------------------------------------------------------------------

    public function test_a_question_is_answered_from_the_clients_own_data_without_bothering_the_owner(): void
    {
        $this->project($this->client, 'Carl website');
        $this->project($this->otherClient, 'Cara shop');

        $response = $this->send('What is the status of my projects?')->assertCreated();

        $reply = collect($response->json('messages'))->last();
        $this->assertSame('bot', $reply['from']);
        $this->assertStringContainsString('Carl website', json_encode($reply['answer']));
        $this->assertStringNotContainsString('Cara shop', json_encode($reply['answer']));
        $this->assertFalse(DeskThread::query()->sole()->needs_owner);
        Notification::assertNothingSent();
    }

    public function test_messages_the_owner_must_see_are_taken_with_a_plain_reply(): void
    {
        $expected = [
            'I need a new landing page for May' => ['request', 'not confirmed'],
            'How much will a booking form cost?' => ['money_or_dates', 'cannot decide'],
            'Can you give us a discount' => ['money_or_dates', 'cannot decide'],
            'We are very unhappy with this' => ['complaint', 'sorry to hear'],
            'Please let me talk to someone' => ['person', 'contact you'],
            'banana weather' => ['message', 'saved your message'],
            'create a ticket for the logo' => ['request', 'not confirmed'],
        ];
        foreach ($expected as $message => [$kind, $words]) {
            DeskThread::query()->delete();
            $this->send($message)->assertCreated();
            $reply = DeskMessage::query()->latest('id')->first();
            $this->assertSame($kind, $reply->kind, $message);
            $this->assertStringContainsString($words, $reply->body, $message);
            $this->assertTrue(DeskThread::query()->sole()->needs_owner, $message);
            $this->assertFalse(DeskThread::query()->sole()->urgent, $message);
        }
    }

    public function test_an_urgent_message_alerts_the_owner_in_the_app_and_asks_for_details(): void
    {
        $this->send('Our website is down!')->assertCreated();

        $thread = DeskThread::query()->sole();
        $this->assertTrue($thread->urgent);
        $this->assertStringContainsString('cannot promise a fix time', DeskMessage::query()->latest('id')->value('body'));
        Notification::assertSentTo($this->owner, DeskNotice::class, fn (DeskNotice $n, array $channels): bool => $channels === ['database'] && str_starts_with($n->payload['title'], 'Urgent'));
        Notification::assertNotSentTo($this->stranger, DeskNotice::class);

        // The details asked for are added to it, and do not raise a second alert.
        $this->send('The booking page, since this evening')->assertCreated();
        $this->assertSame('details', DeskMessage::query()->latest('id')->value('kind'));
        $this->send('It is still broken')->assertCreated();
        Notification::assertSentToTimes($this->owner, DeskNotice::class, 1);

        $this->at('2026-03-04 03:30:00');
        $this->send('Urgent, please')->assertCreated();
        Notification::assertSentToTimes($this->owner, DeskNotice::class, 2);
    }

    public function test_email_goes_only_for_urgent_messages_and_only_when_the_owner_asked(): void
    {
        $this->settings(['email_urgent' => true]);
        $this->send('I need a new page');
        $this->send('Our site is hacked');

        Notification::assertSentToTimes($this->owner, DeskNotice::class, 2);
        Notification::assertSentTo($this->owner, DeskNotice::class, fn ($n, array $channels): bool => $channels === ['database', 'mail'] && str_starts_with($n->payload['title'], 'Urgent'));
        Notification::assertSentTo($this->owner, DeskNotice::class, fn ($n, array $channels): bool => $channels === ['database'] && str_starts_with($n->payload['title'], 'New message'));
    }

    public function test_the_alert_says_nothing_of_what_was_written(): void
    {
        $this->send('Urgent: the payroll export for Mr Khan is broken');

        Notification::assertSentTo($this->owner, DeskNotice::class, fn (DeskNotice $n): bool => ! str_contains(json_encode($n->payload), 'Khan'));
    }

    public function test_a_password_is_never_kept(): void
    {
        $this->send('The site is down, password: Hunter2hunter2')->assertCreated();

        $this->assertStringNotContainsString('Hunter2', json_encode(DeskMessage::query()->get()->toArray()));
        $this->assertSame([Desk::NOT_KEPT, Desk::SECRET_REPLY], DeskMessage::query()->orderBy('id')->pluck('body')->all());
        Notification::assertNothingSent();
    }

    public function test_while_the_owner_is_available_the_assistant_stays_silent(): void
    {
        $this->at('2026-03-04 10:00:00');
        $this->send('What is the status of my projects?')->assertJsonPath('away', false);

        $this->assertSame(['client'], DeskMessage::query()->pluck('sender')->all());
        $this->assertTrue(DeskThread::query()->sole()->needs_owner);

        $this->send('Our website is down');
        $this->assertTrue(DeskThread::query()->sole()->urgent);
        $this->assertSame(0, DeskMessage::query()->where('sender', 'bot')->count());
        Notification::assertSentTo($this->owner, DeskNotice::class, fn (DeskNotice $n): bool => str_starts_with($n->payload['title'], 'Urgent'));
    }

    public function test_the_away_switch_wins_over_working_hours(): void
    {
        $this->at('2026-03-04 10:00:00');
        $this->settings(['away_now' => true]);
        $this->send('hello')->assertJsonPath('away', true);

        $this->assertSame(['client', 'bot'], DeskMessage::query()->orderBy('id')->pluck('sender')->all());
        $this->assertFalse(DeskThread::query()->sole()->needs_owner);
    }

    // ---- the owner ------------------------------------------------------------------------------------

    public function test_the_owner_sees_what_waits_urgent_first_with_a_report(): void
    {
        $this->actingAs($this->otherClient)->postJson('/api/agency/desk/messages', ['message' => 'I need a logo'])->assertCreated();
        $this->at('2026-03-04 02:10:00');
        $this->send('What needs me today?');
        $this->send('Our website is down');

        $inbox = $this->actingAs($this->owner)->getJson('/api/agency/desk/inbox')->assertOk();

        $this->assertSame(['Carl One', 'Cara Two'], array_column($inbox->json('threads'), 'client'));
        $this->assertSame(['waiting' => 2, 'urgent' => 1, 'messages_24h' => 3, 'answered_24h' => 1], $inbox->json('report'));
        $this->assertSame('Our website is down', $inbox->json('threads.0.last_text'));
    }

    public function test_the_owners_reply_reaches_the_client_and_quiets_the_assistant(): void
    {
        $this->send('Our website is down');
        $thread = DeskThread::query()->sole();

        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$thread->id}/reply", ['message' => 'Looking now.'])
            ->assertOk()->assertJsonPath('thread.needs_owner', false)->assertJsonPath('thread.urgent', false);

        Notification::assertSentTo($this->client, DeskNotice::class, fn ($n, array $channels): bool => $channels === ['database']);
        $seen = $this->actingAs($this->client)->getJson('/api/agency/desk')->json('messages');
        $this->assertSame(['owner', 'Olive Owner', 'Looking now.'], [end($seen)['from'], end($seen)['name'], end($seen)['text']]);

        $this->send('thank you');
        $this->assertSame('client', DeskMessage::query()->latest('id')->value('sender'));

        // "Done" hands the conversation back.
        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$thread->id}/done")->assertOk()->assertJsonPath('thread.bot_quiet_until', null);
        $this->send('hello');
        $this->assertSame('bot', DeskMessage::query()->latest('id')->value('sender'));
    }

    public function test_the_assistant_returns_after_the_quiet_hours(): void
    {
        $this->send('I need a logo');
        $thread = DeskThread::query()->sole();
        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$thread->id}/reply", ['message' => 'Yes.']);

        $this->at('2026-03-04 20:00:00'); // 18 hours later, after working hours
        $this->send('hello');
        $this->assertSame('bot', DeskMessage::query()->latest('id')->value('sender'));
    }

    public function test_settings_are_saved_for_the_owners_agency_only_and_checked(): void
    {
        $good = ['enabled' => true, 'away_now' => false, 'email_urgent' => true, 'work_days' => [3, 1], 'work_start' => '10:00', 'work_end' => '19:00', 'timezone' => 'Asia/Karachi'];

        $this->actingAs($this->owner)->putJson('/api/agency/desk/settings', $good)->assertOk()->assertJsonPath('settings.work_days', [1, 3]);
        $this->assertSame(1, DeskSetting::query()->count());
        foreach (['work_start' => '25:00', 'timezone' => 'Mars/Base', 'work_days' => [8], 'work_end' => '10:00'] as $field => $bad) {
            $this->actingAs($this->owner)->putJson('/api/agency/desk/settings', array_merge($good, [$field => $bad]))->assertStatus(422);
        }
    }

    public function test_waiting_messages_show_in_the_owners_today_list_only(): void
    {
        $this->send('I need a logo');

        $today = $this->actingAs($this->owner)->getJson('/api/agency/daily-summary')->assertOk();
        $this->assertSame(['desk', 'Carl One'], [$today->json('sections.0.key'), $today->json('sections.0.items.0.title')]);
        $this->assertNotContains('desk', array_column($this->actingAs($this->client)->getJson('/api/agency/daily-summary')->json('sections'), 'key'));
        $this->assertSame([], $this->actingAs($this->stranger)->getJson('/api/agency/daily-summary')->json('sections'));
    }

    public function test_the_desk_changes_no_work_and_never_uses_the_ai(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*']);
        $this->project($this->client, 'Carl website');
        $before = [WorkItem::query()->get()->toArray(), Ticket::query()->get()->toArray()];

        foreach (['I need a new page', 'cancel my project', 'close ALPH-1', 'Our site is down', 'banana'] as $message) {
            $this->send($message)->assertCreated();
        }

        $this->assertSame($before, [WorkItem::query()->get()->toArray(), Ticket::query()->get()->toArray()]);
        $this->assertSame(0, AiUsage::query()->count());
    }

    public function test_old_messages_are_deleted(): void
    {
        $this->send('I need a logo');
        $this->at('2026-06-10 02:00:00');
        $this->actingAs($this->otherClient)->postJson('/api/agency/desk/messages', ['message' => 'hello']);

        $this->artisan('away-desk:prune')->assertSuccessful();

        $this->assertSame([$this->otherClient->id], DeskThread::query()->pluck('client_id')->all());
        $this->assertSame(2, DeskMessage::query()->count());
    }

    // ---- helpers --------------------------------------------------------------------------------------

    private function at(string $utc): void
    {
        Carbon::setTestNow($utc);
        CarbonImmutable::setTestNow($utc);
    }

    /** @param array<string, mixed> $changes */
    private function settings(array $changes = []): void
    {
        DeskSetting::query()->updateOrCreate(['agency_id' => $this->agency->id], $changes + [
            'enabled' => true, 'away_now' => false, 'email_urgent' => false, 'work_days' => [1, 2, 3, 4, 5], 'work_start' => '09:00', 'work_end' => '18:00', 'timezone' => 'UTC',
        ]);
    }

    private function send(string $message)
    {
        return $this->actingAs($this->client)->postJson('/api/agency/desk/messages', ['message' => $message]);
    }

    private function project(User $client, string $title): void
    {
        DB::table('work_items')->insert([
            'agency_id' => $client->agency_id, 'client_id' => $client->id, 'title' => $title, 'description' => 'x', 'estimated_hours' => 5,
            'start_date' => '2026-03-02', 'due_date' => '2026-03-30', 'status' => 'in_progress',
            'employee_id' => User::factory()->create(['role' => Role::Employee])->id, 'created_at' => '2026-03-01 09:00:00', 'updated_at' => '2026-03-01 09:00:00',
        ]);
    }
}
