<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\OnCallShift;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\OnCall;
use App\Services\Support\SlaSweeper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Tests\Concerns\BuildsTicketFixture;
use Tests\TestCase;

/** Who on our team is told first about a critical ticket, who is told when nobody picks it up, and that agencies never see it. */
class OnCallEscalationTest extends TestCase
{
    use BuildsTicketFixture;
    use RefreshDatabase;

    private User $ann;

    private User $bob;

    private User $cat;

    protected function setUp(): void
    {
        parent::setUp();
        config(['support.employee_dispatch' => true, 'support.timezone' => 'Asia/Karachi']);
        $this->buildFixture();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 03:00', 'UTC'));
        $this->ann = $this->staff('Ann');
        $this->bob = $this->staff('Bob');
        $this->cat = $this->staff('Cat');
    }

    public function test_the_first_on_call_is_told_first_the_others_are_backup_and_nobody_on_shift_means_the_managers(): void
    {
        $this->assertEqualsCanonicalizing([$this->ann->id, $this->bob->id, $this->cat->id], app(OnCall::class)->first()->pluck('id')->intersect([$this->ann->id, $this->bob->id, $this->cat->id])->all());

        $this->shift($this->bob, '-2 hours', '+6 hours');
        $this->shift($this->cat, '-1 hour', '+6 hours');
        $this->shift($this->ann, '+7 hours', '+9 hours');

        $this->assertSame([$this->bob->id, $this->cat->id], app(OnCall::class)->now()->pluck('id')->all());
        $this->assertSame([$this->bob->id], app(OnCall::class)->first()->pluck('id')->all());
        $this->assertSame([$this->cat->id], app(OnCall::class)->backup()->pluck('id')->all());
    }

    public function test_a_critical_ticket_goes_to_the_first_on_call_only_when_there_is_a_rota(): void
    {
        $this->shift($this->bob, '-1 hour', '+6 hours');
        $this->shift($this->cat, '-1 hour', '+6 hours');

        $this->critical();

        $this->assertContains('Critical ticket', $this->titles($this->bob));
        $this->assertNotContains('Critical ticket', $this->titles($this->cat));
        $this->assertNotContains('Critical ticket', $this->titles($this->ann));
        $this->assertSame([], $this->agencyNotices('Critical ticket'));
    }

    public function test_without_a_rota_every_manager_is_told_as_before(): void
    {
        $this->critical();

        foreach ([$this->ann, $this->bob, $this->cat] as $person) {
            $this->assertContains('Critical ticket', $this->titles($person));
        }
    }

    public function test_an_unanswered_critical_ticket_tells_the_backup_then_everyone_once_each(): void
    {
        $this->shift($this->bob, '-1 hour', '+6 hours');
        $this->shift($this->cat, '-1 hour', '+6 hours');
        $ticket = $this->critical();
        $sweeper = app(SlaSweeper::class);

        $this->travel(14)->minutes();
        $this->assertSame(0, $sweeper->sweep()['urgent_unanswered']);
        $this->travel(2)->minutes();
        $this->assertSame(1, $sweeper->sweep()['urgent_unanswered']);
        $this->assertSame(0, $sweeper->sweep()['urgent_unanswered']);
        $this->assertContains('Critical ticket not picked up', $this->titles($this->cat));
        $this->assertNotContains('Critical ticket not picked up', $this->titles($this->bob));

        $this->travel(15)->minutes();
        $this->assertSame(1, $sweeper->sweep()['urgent_unanswered']);
        $this->assertSame(0, $sweeper->sweep()['urgent_unanswered']);
        foreach ([$this->bob, $this->cat, $this->ann] as $person) {
            $this->assertContains('Critical ticket still not picked up', $this->titles($person));
        }
        $this->assertSame(0, $ticket->events()->where('type', 'urgent_unacknowledged')->where('visibility', 'public')->count());
        // The agency never learns of any of it.
        $this->assertSame([], $this->agencyNotices('not picked up'));
    }

    public function test_a_ticket_that_is_taken_or_answered_or_not_critical_is_never_escalated(): void
    {
        $taken = $this->critical();
        $taken->forceFill(['assigned_to_id' => $this->ann->id])->save();
        $answered = $this->critical();
        $this->actingAs($this->ann)->postJson("/api/tickets/{$answered->id}/comments", ['body' => 'We are on it.'])->assertCreated();
        $normal = $this->newTicket(['title' => 'Small thing']);
        $this->assertNotSame('urgent', $normal->priority);

        $this->travel(40)->minutes();

        $this->assertSame(0, app(SlaSweeper::class)->sweep()['urgent_unanswered']);
    }

    public function test_only_administrators_manage_the_rota_and_only_valid_shifts_are_saved(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $shift = ['user_id' => $this->bob->id, 'starts_at' => now()->toIso8601String(), 'ends_at' => now()->addHours(8)->toIso8601String(), 'note' => 'Night'];

        $this->getJson('/api/admin/on-call')->assertUnauthorized();
        foreach ([$this->u['owner'], $this->u['client'], $this->ann] as $other) {
            $this->actingAs($other)->getJson('/api/admin/on-call')->assertForbidden();
            $this->actingAs($other)->postJson('/api/admin/on-call/shifts', $shift)->assertForbidden();
        }

        $created = $this->actingAs($admin)->postJson('/api/admin/on-call/shifts', $shift)->assertCreated()->assertJsonPath('shift.user.name', 'Bob')->json('shift');
        $this->actingAs($admin)->getJson('/api/admin/on-call')->assertOk()->assertJsonPath('now.0.name', 'Bob')->assertJsonCount(1, 'shifts');
        $this->actingAs($admin)->postJson('/api/admin/on-call/shifts', [...$shift, 'ends_at' => now()->subHour()->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->actingAs($admin)->postJson('/api/admin/on-call/shifts', [...$shift, 'ends_at' => now()->addDays(40)->toIso8601String()])->assertUnprocessable();
        $this->actingAs($admin)->postJson('/api/admin/on-call/shifts', [...$shift, 'user_id' => $this->u['client']->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');

        $this->actingAs($admin)->deleteJson("/api/admin/on-call/shifts/{$created['id']}")->assertOk();
        $this->assertSame(0, OnCallShift::query()->count());
    }

    public function test_the_agency_is_told_honestly_where_a_ticket_stands_with_no_time_promised_and_nothing_of_the_rota(): void
    {
        $this->shift($this->bob, '-1 hour', '+6 hours');
        $normal = $this->newTicket();
        $critical = $this->critical();
        $read = fn (Ticket $t) => $this->actingAs($this->u['client'])->getJson("/api/agency/support/tickets/{$t->ref}")->assertOk()->json('ticket.status_note');

        $this->assertSame('Support has your ticket. Nobody has replied yet.', $read($normal));
        $this->assertSame('Support has this and has been alerted because it is critical. Nobody has replied yet.', $read($critical));

        $normal->forceFill(['status' => 'in_progress', 'assigned_to_id' => $this->ann->id])->save();
        $this->assertSame('Ann is working on this. There is no fixed time yet.', $read($normal));
        $normal->forceFill(['status' => 'qa'])->save();
        $this->assertSame('The work is being checked before we tell you it is done.', $read($normal));
        $normal->forceFill(['status' => 'resolved'])->save();
        $this->assertNull($read($normal));

        $body = json_encode($this->actingAs($this->u['client'])->getJson("/api/agency/support/tickets/{$critical->ref}")->json());
        foreach (['on call', 'on-call', 'Bob', 'backup', 'escalat'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $body, $leak);
        }
    }

    private function staff(string $name): User
    {
        return User::factory()->create(['role' => Role::Employee, 'name' => $name, 'staff_capabilities' => ['delivery_manager'], 'is_active' => true]);
    }

    private function shift(User $user, string $from, string $to): void
    {
        OnCallShift::create(['user_id' => $user->id, 'starts_at' => now()->modify($from), 'ends_at' => now()->modify($to)]);
    }

    private function newTicket(array $extra = []): Ticket
    {
        $ref = $this->actingAs($this->u['client'])->postJson('/api/agency/support/tickets', ['type' => 'technical_support', 'title' => 'Forms down', 'description' => 'It is broken.', 'expected_result' => 'Works.', 'details' => ['goal' => 'Leads'], ...$extra])->assertCreated()->json('ticket.ref');

        return Ticket::query()->where('ref', $ref)->firstOrFail();
    }

    private function critical(): Ticket
    {
        return $this->newTicket(['type' => 'critical_incident', 'details' => ['what_down' => 'x', 'since' => 'y', 'revenue_impact' => 'z', 'emergency_phone' => '1']]);
    }

    /** @return list<string> */
    private function titles(User $user): array
    {
        return DatabaseNotification::query()->where('notifiable_id', $user->id)->get()->pluck('data.title')->all();
    }

    /** @return list<string> notices the agency's own people got that mention this text */
    private function agencyNotices(string $text): array
    {
        return DatabaseNotification::query()->whereIn('notifiable_id', [$this->u['client']->id, $this->u['owner']->id])->get()
            ->filter(fn ($n): bool => str_contains(json_encode($n->data), $text))->pluck('data.title')->values()->all();
    }
}
