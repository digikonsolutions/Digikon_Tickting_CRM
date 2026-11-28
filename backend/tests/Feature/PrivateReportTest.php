<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PrivateReport;
use App\Models\User;
use App\Notifications\PrivateReportNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsAgencyFixtures;
use Tests\TestCase;

/** A private report is between the employee who wrote it and the one administrator it was sent to. */
class PrivateReportTest extends TestCase
{
    use BuildsAgencyFixtures;
    use RefreshDatabase;

    private User $employee;

    private User $chosen;

    private User $otherAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Eli Employee', 'is_active' => true]);
        $this->chosen = User::factory()->create(['role' => Role::Admin, 'name' => 'Ada Admin', 'is_active' => true]);
        $this->otherAdmin = User::factory()->create(['role' => Role::Admin, 'name' => 'Omar Admin', 'is_active' => true]);
    }

    private function send(array $overrides = []): int
    {
        return $this->actingAs($this->employee)->postJson('/api/my/private-reports', [
            'recipient_id' => $this->chosen->id, 'category' => 'client', 'subject' => 'SECRET-SUBJECT', 'body' => 'SECRET-BODY about a client.', ...$overrides,
        ])->assertCreated()->json('report.id');
    }

    public function test_only_the_writer_and_the_chosen_admin_can_reach_a_report(): void
    {
        $id = $this->send();
        $agency = $this->makeAgency('Northwind');
        $colleague = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);

        $this->actingAs($this->chosen)->getJson('/api/admin/private-reports')->assertOk()->assertJsonPath('reports.0.from.name', 'Eli Employee');
        $this->getJson("/api/admin/private-reports/{$id}")->assertOk()->assertJsonPath('report.messages.0.body', 'SECRET-BODY about a client.');
        $this->assertSame(1, DB::table('private_report_views')->count());

        // Another administrator does not even learn that it exists.
        $this->actingAs($this->otherAdmin)->getJson('/api/admin/private-reports')->assertOk()->assertJsonCount(0, 'reports');
        $this->getJson("/api/admin/private-reports/{$id}")->assertNotFound();
        $this->postJson("/api/admin/private-reports/{$id}/messages", ['body' => 'Hello'])->assertNotFound();
        $this->patchJson("/api/admin/private-reports/{$id}", ['status' => 'closed'])->assertNotFound();

        $this->actingAs($colleague)->getJson("/api/my/private-reports/{$id}")->assertNotFound();
        $this->postJson("/api/my/private-reports/{$id}/messages", ['body' => 'Hello'])->assertNotFound();
        $this->getJson('/api/my/private-reports')->assertOk()->assertJsonCount(0, 'reports');
        $this->getJson("/api/admin/private-reports/{$id}")->assertForbidden();

        foreach ([$this->makeOwner($agency), $this->makeClient($agency)] as $outsider) {
            $this->actingAs($outsider);
            foreach (['/api/my/private-reports', "/api/my/private-reports/{$id}", '/api/my/private-reports/options', '/api/admin/private-reports', "/api/admin/private-reports/{$id}"] as $url) {
                $this->getJson($url)->assertForbidden();
            }
            $this->postJson('/api/my/private-reports', [])->assertForbidden();
        }
        auth()->forgetGuards();
        $this->getJson("/api/my/private-reports/{$id}")->assertUnauthorized();
    }

    public function test_the_text_is_stored_encrypted_and_no_message_carries_it(): void
    {
        Notification::fake();
        $id = $this->send();
        $this->actingAs($this->chosen)->postJson("/api/admin/private-reports/{$id}/messages", ['body' => 'SECRET-REPLY'])->assertCreated()->assertJsonPath('report.status', 'reviewing');

        $stored = json_encode([DB::table('private_reports')->get(), DB::table('private_report_messages')->get()]);
        foreach (['SECRET-SUBJECT', 'SECRET-BODY', 'SECRET-REPLY'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        foreach ([$this->chosen, $this->employee] as $user) {
            Notification::assertSentTo($user, PrivateReportNotice::class, function (PrivateReportNotice $notice) use ($user): bool {
                $this->assertDoesNotMatchRegularExpression('/SECRET|Eli Employee/', json_encode($notice->toArray($user)));

                return true;
            });
        }
        Notification::assertNotSentTo($this->otherAdmin, PrivateReportNotice::class);
        $this->assertSame(0, DB::table('employee_activity_logs')->count());
    }

    public function test_a_hidden_name_stays_hidden_and_the_conversation_still_works(): void
    {
        $id = $this->send(['hide_name' => true]);

        $seen = $this->actingAs($this->chosen)->getJson("/api/admin/private-reports/{$id}")->assertOk()->assertJsonPath('report.from', null)->content();
        $this->assertStringNotContainsString('Eli Employee', $seen);
        $this->patchJson("/api/admin/private-reports/{$id}", ['status' => 'needs_info'])->assertOk();

        $this->actingAs($this->employee)->postJson("/api/my/private-reports/{$id}/messages", ['body' => 'More detail.'])->assertCreated()->assertJsonPath('report.status', 'reviewing');
        $this->actingAs($this->chosen)->getJson("/api/admin/private-reports/{$id}")->assertJsonPath('report.from', null)->assertJsonCount(2, 'report.messages');
    }

    public function test_it_can_only_be_sent_to_an_active_administrator(): void
    {
        $this->actingAs($this->employee)->getJson('/api/my/private-reports/options')->assertOk()->assertJsonCount(2, 'recipients');
        $colleague = User::factory()->create(['role' => Role::Employee, 'is_active' => true]);
        $this->otherAdmin->forceFill(['is_active' => false])->save();

        foreach ([$colleague->id, $this->otherAdmin->id, 999999] as $bad) {
            $this->postJson('/api/my/private-reports', ['recipient_id' => $bad, 'category' => 'other', 'subject' => 'Subject', 'body' => 'Long enough text.'])
                ->assertUnprocessable()->assertJsonValidationErrors('recipient_id');
        }
        $this->assertSame(0, PrivateReport::query()->count());
    }
}
