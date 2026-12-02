<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The support form says when an open support ticket may already cover the same problem: own view only, plain words. */
class SimilarSupportTicketsTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $carl;

    private User $cara;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agency = Agency::create(['name' => 'Alpha', 'ticket_prefix' => 'ALPH']);
        $make = fn (Role $role) => User::factory()->create(['role' => $role, 'agency_id' => $this->agency->id, 'is_active' => true]);
        [$this->owner, $this->carl, $this->cara] = [$make(Role::AgencyOwner), $make(Role::AgencyClient), $make(Role::AgencyClient)];
    }

    public function test_an_open_support_ticket_saying_the_same_is_shown_with_its_link(): void
    {
        $same = $this->support($this->carl, 'Booking form emails not sending', 'Our booking form stopped sending the confirmation emails.');
        $this->support($this->carl, 'Update the pricing page photos', 'Swap the hero photos on the pricing page.');
        $this->support($this->carl, 'Booking form emails not sending', 'Our booking form stopped sending the confirmation emails.', 'resolved');

        $found = $this->ask($this->owner, 'Booking form is not sending emails', 'The confirmation emails of the booking form stopped.')->assertOk()->json('similar');

        $this->assertCount(1, $found);
        $this->assertSame($same->ref, $found[0]['key']);
        $this->assertSame("/agency/support/{$same->ref}", $found[0]['link']);
    }

    public function test_a_client_sees_only_their_own_and_another_agency_is_never_read(): void
    {
        $this->support($this->cara, 'Booking form emails not sending', 'Our booking form stopped sending the confirmation emails.');
        $other = Agency::create(['name' => 'Beta', 'ticket_prefix' => 'BETA']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);
        Ticket::forceCreate([
            'agency_id' => $other->id, 'created_by' => $theirs->id, 'submitted_by_id' => $theirs->id, 'number' => 1, 'ref' => 'BETA-1', 'title' => 'Booking form emails not sending',
            'description' => 'Our booking form stopped sending the confirmation emails.', 'priority' => 'normal', 'status' => 'new', 'type' => 'technical_support', 'kind' => 'support',
        ]);

        $this->ask($this->carl, 'Booking form emails not sending', 'Our booking form stopped sending the confirmation emails.')->assertJsonPath('similar', []);
        $this->assertCount(1, $this->ask($this->owner, 'Booking form emails not sending', 'Our booking form stopped sending the confirmation emails.')->json('similar'));
        $this->assertCount(1, $this->ask($this->cara, 'Booking form emails not sending', 'Our booking form stopped sending the confirmation emails.')->json('similar'));
        $this->assertStringNotContainsString('BETA-1', $this->ask($this->owner, 'Booking form emails not sending', 'confirmation emails')->getContent());
    }

    public function test_it_is_for_agency_owners_and_clients_and_validates_its_input(): void
    {
        $this->postJson('/api/agency/support/similar', ['title' => 'x'])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->postJson('/api/agency/support/similar', ['title' => 'x'])->assertForbidden();
        $this->actingAs($this->owner)->postJson('/api/agency/support/similar', [])->assertUnprocessable();
        $this->ask($this->owner, 'ok', null)->assertOk()->assertJsonPath('similar', []);
    }

    private function ask(User $user, string $title, ?string $description)
    {
        return $this->actingAs($user)->postJson('/api/agency/support/similar', ['title' => $title] + ($description === null ? [] : ['description' => $description]));
    }

    private function support(User $by, string $title, string $description, string $status = 'new'): Ticket
    {
        $this->number++;

        return Ticket::forceCreate([
            'agency_id' => $this->agency->id, 'created_by' => $by->id, 'submitted_by_id' => $by->id, 'number' => $this->number, 'ref' => 'ALPH-'.(7000 + $this->number),
            'title' => $title, 'description' => $description, 'priority' => 'normal', 'status' => $status, 'type' => 'technical_support', 'kind' => 'support',
        ]);
    }
}
