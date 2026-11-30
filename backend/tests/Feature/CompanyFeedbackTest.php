<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\CompanyFeedbackNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** Administrators give feedback; the employee sees what is shared; agencies never see it. */
class CompanyFeedbackTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    public function test_company_feedback_is_private_to_the_company_and_shared_only_when_chosen(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $employee = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $other = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $agency = $this->makeAgency('Northwind');
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'is_active' => true]);
        $base = "/api/admin/employees/{$employee->id}/feedback";
        $body = ['rating' => 4, 'ratings' => ['punctuality' => 3, 'teamwork' => 5, 'unknown' => 1], 'went_well' => 'Careful work.', 'goals' => 'Check in on time.', 'private_note' => 'SECRET-NOTE', 'period' => '2026-11', 'shared' => false];

        $this->actingAs($admin)->postJson($base, ['rating' => 4, 'shared' => true])->assertJsonValidationErrors('went_well');
        $id = $this->postJson($base, $body)->assertCreated()->assertJsonPath('feedback.source', 'company')->assertJsonPath('feedback.ratings', ['punctuality' => 3, 'teamwork' => 5])->json('feedback.id');
        Notification::assertNothingSent();
        $this->actingAs($employee)->getJson('/api/my/feedback')->assertJsonCount(0, 'feedback');
        $this->postJson("/api/my/feedback/{$id}/reply", ['body' => 'Hidden.'])->assertNotFound();

        $this->actingAs($admin)->patchJson("/api/admin/company-feedback/{$id}", ['shared' => true] + $body)->assertOk();
        Notification::assertSentTo($employee, CompanyFeedbackNotice::class);
        $this->patchJson("/api/admin/company-feedback/{$id}", $body)->assertStatus(422); // cannot be hidden again
        $mine = $this->actingAs($employee)->getJson('/api/my/feedback')->assertJsonCount(1, 'feedback')->assertJsonPath('feedback.0.goals', 'Check in on time.')->assertJsonPath('summary.would_again_percent', null);
        $this->assertStringNotContainsString('SECRET-NOTE', $mine->getContent());
        $this->assertArrayNotHasKey('author', $mine->json('feedback.0'));
        $this->postJson("/api/my/feedback/{$id}/reply", ['body' => 'Thank you.'])->assertCreated();
        $this->actingAs($other)->getJson('/api/my/feedback')->assertJsonCount(0, 'feedback');

        $this->actingAs($admin)->getJson($base)->assertJsonPath('feedback.0.private_note', 'SECRET-NOTE')->assertJsonPath('feedback.0.reply.body', 'Thank you.');
        $this->actingAs($owner)->getJson('/api/agency/feedback/summary')->assertJsonMissing(['count' => 1]);
        $this->postJson($base, $body)->assertForbidden();
        $this->actingAs($employee)->postJson($base, $body)->assertForbidden();
    }
}
