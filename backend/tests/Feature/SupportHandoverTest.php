<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\DeskThread;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Ask support about this": a client's conversation becomes the owner's own support ticket, checked first, no AI. */
class SupportHandoverTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private DeskThread $thread;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agency = Agency::create(['name' => 'Alpha', 'ticket_prefix' => 'ALPH']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true, 'name' => 'Carl One']);
        $this->thread = DeskThread::create(['agency_id' => $this->agency->id, 'client_id' => $this->client->id, 'needs_owner' => true, 'urgent' => true, 'last_message_at' => now()]);
        $this->thread->messages()->create(['sender' => 'client', 'body' => 'Our booking form stopped sending emails']);
        $this->thread->messages()->create(['sender' => 'bot', 'kind' => 'urgent', 'body' => 'Sorry about that. I marked this as urgent.']);
        $this->thread->messages()->create(['sender' => 'client', 'body' => 'the login is password: Hunter2hunter2']);
    }

    public function test_the_draft_carries_the_conversation_without_secrets_and_creates_nothing(): void
    {
        $draft = $this->actingAs($this->owner)->getJson("/api/agency/desk/threads/{$this->thread->id}/support-draft")->assertOk()->json();

        $this->assertStringStartsWith('A client asked:', $draft['title']);
        $this->assertStringContainsString('- Our booking form stopped sending emails', $draft['description']);
        $this->assertStringContainsString('The assistant already replied:', $draft['description']);
        $this->assertStringNotContainsString('Hunter2', json_encode($draft));
        $this->assertStringNotContainsString('Carl One', json_encode($draft));
        $this->assertTrue($draft['urgent']);
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_sending_it_makes_the_owners_own_ticket_links_it_and_tells_the_client_where_it_stands(): void
    {
        $response = $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/ask-support", [
            'title' => 'Booking emails stopped', 'description' => 'A client says the booking form sends no emails.', 'expected_result' => 'A clear answer for the client.', 'urgent' => true,
        ])->assertCreated();

        $ticket = Ticket::query()->where('type', 'technical_support')->sole();
        $this->assertSame($this->agency->id, $ticket->agency_id);
        $this->assertSame($this->owner->id, $ticket->created_by);
        $this->assertSame('high', $ticket->priority);
        $response->assertJsonPath('ticket.ref', $ticket->ref)->assertJsonPath('thread.handover', 'support')->assertJsonPath('thread.support.ref', $ticket->ref);
        $this->assertSame($ticket->id, $this->thread->fresh()->support_ticket_id);
        // The client is told honestly, in the agency's words, with no mention of who answers.
        $this->actingAs($this->client)->getJson('/api/agency/desk')->assertOk();
        $note = $this->thread->messages()->where('kind', 'escalated')->sole();
        $this->assertSame('Your agency has asked for help with this. There is no answer yet. I will tell you here when there is.', $note->body);
        $this->assertStringNotContainsStringIgnoringCase('admin', $note->body);
    }

    public function test_it_cannot_be_sent_twice_until_support_has_answered_and_the_state_follows_the_ticket(): void
    {
        $payload = ['title' => 'Booking emails stopped', 'description' => 'No emails.', 'expected_result' => 'An answer.'];
        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/ask-support", $payload)->assertCreated();

        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/ask-support", $payload)->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->actingAs($this->owner)->getJson("/api/agency/desk/threads/{$this->thread->id}")->assertJsonPath('thread.handover', 'support');

        Ticket::query()->update(['status' => 'resolved']);
        $this->actingAs($this->owner)->getJson("/api/agency/desk/threads/{$this->thread->id}")->assertJsonPath('thread.handover', 'answered');
        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/ask-support", $payload)->assertCreated();
    }

    public function test_the_state_is_owner_or_bot_before_any_support_ticket(): void
    {
        $this->actingAs($this->owner)->getJson("/api/agency/desk/threads/{$this->thread->id}")->assertJsonPath('thread.handover', 'owner')->assertJsonPath('thread.support', null);
        $this->thread->forceFill(['needs_owner' => false])->save();
        $this->actingAs($this->owner)->getJson('/api/agency/desk/inbox')->assertJsonPath('threads.0.handover', 'bot');
    }

    public function test_only_the_owner_of_that_agency_may_use_it(): void
    {
        $other = Agency::create(['name' => 'Beta']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);
        $payload = ['title' => 'x', 'description' => 'y', 'expected_result' => 'z'];

        $this->actingAs($this->client)->getJson("/api/agency/desk/threads/{$this->thread->id}/support-draft")->assertForbidden();
        $this->actingAs($this->client)->postJson("/api/agency/desk/threads/{$this->thread->id}/ask-support", $payload)->assertForbidden();
        $this->actingAs($theirs)->getJson("/api/agency/desk/threads/{$this->thread->id}/support-draft")->assertNotFound();
        $this->actingAs($theirs)->postJson("/api/agency/desk/threads/{$this->thread->id}/ask-support", $payload)->assertNotFound();
        $this->actingAs($this->owner)->postJson("/api/agency/desk/threads/{$this->thread->id}/ask-support", ['title' => 'x'])->assertUnprocessable();
        $this->assertSame(0, Ticket::query()->count());
    }
}
