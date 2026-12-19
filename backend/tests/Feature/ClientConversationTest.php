<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AgencyProfile;
use App\Models\EmployeeAssignment;
use App\Models\MessageCheck;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Conversation\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientConversationTest extends TestCase
{
    use RefreshDatabase;

    public static function messages(): array
    {
        return [
            ['write to me at sara.k@gmail.com', 'blocked'],
            ['ring 0300 1234567 tonight', 'blocked'],
            ['+92-300-1234567', 'blocked'],
            ['(415) 555-2671', 'blocked'],
            ['join https://meet.google.com/abc-defg-hij', 'blocked'],
            ['https://wa.me/923001234567', 'blocked'],
            ['sara at gmail dot com', 'held'],
            ['zero three zero zero one two three four five', 'held'],
            ['find me on insta', 'held'],
            ['what is your number?', 'held'],
            ['Is 2026-12-14 to 2026-12-20 fine for the 1,000,000 views report?', 'clear'],
            ['The banner is 1080 x 1350 and the server is 192.168.100.200', 'clear'],
            ['See https://drive.google.com/file/d/1234567890123456/view', 'clear'],
            ['Can you send the logo by 10:30?', 'clear'],
        ];
    }

    #[DataProvider('messages')]
    public function test_the_guard_sorts_messages(string $text, string $level): void
    {
        $this->assertSame($level, app(ContactGuard::class)->check($text)['level'], $text);
    }

    public function test_contact_details_are_stopped_in_both_directions_and_logged(): void
    {
        [$owner, $employee, , $ticket] = $this->fixture();

        foreach ([$employee, $owner] as $sender) {
            $this->actingAs($sender)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Mail me: a.person@example.com'])
                ->assertStatus(422)->assertJsonValidationErrors('body');
        }
        $this->assertSame(0, TicketComment::query()->count());
        $this->assertSame(2, MessageCheck::query()->where('outcome', 'blocked')->count());

        // Our own notes are not part of the client conversation.
        $this->actingAs($employee)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Their login is a.person@example.com', 'is_internal' => true])->assertCreated();
    }

    public function test_a_doubtful_message_reaches_the_client_only_after_the_manager_approves_it(): void
    {
        Notification::fake();
        [$owner, $employee, $manager, $ticket] = $this->fixture();

        $this->actingAs($employee)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'What is your number?', 'topic' => 'clarify'])
            ->assertStatus(202)->assertJsonPath('held', true);
        $this->actingAs($owner)->getJson("/api/tickets/{$ticket->id}/comments")->assertJsonPath('total', 0);

        $check = MessageCheck::query()->firstOrFail();
        $this->actingAs($employee)->getJson('/api/client-conversations')->assertForbidden();
        $this->actingAs($manager)->getJson('/api/client-conversations')->assertOk()->assertJsonPath('held.0.id', $check->id);
        $this->actingAs($manager)->postJson("/api/client-conversations/{$check->id}/approve")->assertOk();

        $this->actingAs($owner)->getJson("/api/tickets/{$ticket->id}/comments")->assertJsonPath('total', 1)->assertJsonPath('comments.0.topic', 'clarify');
        $this->actingAs($manager)->postJson("/api/client-conversations/{$check->id}/approve")->assertStatus(422);
    }

    public function test_the_account_manager_reads_the_conversation_without_the_internal_notes_and_can_step_in(): void
    {
        [$owner, $employee, $manager, $ticket] = $this->fixture();
        $this->actingAs($employee)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Which colour?'])->assertCreated();
        $this->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Private note', 'is_internal' => true])->assertCreated();

        $this->actingAs($manager)->getJson("/api/tickets/{$ticket->id}/comments")->assertOk()->assertJsonPath('total', 1);
        $this->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'I will follow up'])->assertCreated();
        $this->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'x', 'is_internal' => true])->assertForbidden();

        $other = User::factory()->create(['role' => Role::Employee]);
        $this->actingAs($other)->getJson("/api/tickets/{$ticket->id}/comments")->assertForbidden();
    }

    public function test_the_agency_sees_the_first_name_of_the_employee_only(): void
    {
        [$owner, $employee, , $ticket] = $this->fixture();
        $this->actingAs($employee)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Hello'])->assertCreated();

        $response = $this->actingAs($owner)->getJson("/api/tickets/{$ticket->id}/comments")->assertJsonPath('comments.0.user.name', 'Zainab');
        $this->assertStringNotContainsString('Qureshi', $response->getContent());
    }

    public function test_an_unanswered_question_reminds_the_agency_then_tells_the_manager(): void
    {
        [$owner, $employee, $manager, $ticket] = $this->fixture();
        $this->actingAs($employee)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Which colour?', 'topic' => 'need_information'])->assertCreated();
        DB::table('notifications')->delete();

        $this->travel(25)->hours();
        $this->artisan('conversation:chase')->assertSuccessful();
        $this->artisan('conversation:chase')->assertSuccessful();
        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(0, $manager->notifications()->count());

        $this->travel(24)->hours();
        $this->artisan('conversation:chase')->assertSuccessful();
        $this->assertSame(1, $manager->notifications()->count());
    }

    public function test_an_answered_question_is_left_alone(): void
    {
        [$owner, $employee, , $ticket] = $this->fixture();
        $this->actingAs($employee)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Which colour?', 'topic' => 'need_information'])->assertCreated();
        $this->actingAs($owner)->postJson("/api/tickets/{$ticket->id}/comments", ['body' => 'Blue'])->assertCreated();

        $this->travel(49)->hours();
        $this->artisan('conversation:chase')->assertSuccessful();
        $this->assertSame(0, TicketComment::query()->whereNotNull('reminded_at')->count());
    }

    public function test_agency_forms_refuse_contact_details_on_the_field_that_holds_them(): void
    {
        [$owner, , , $ticket] = $this->fixture();


        $this->actingAs($owner)->patchJson("/api/agency/tickets/{$ticket->id}", ['description' => 'Call me on 0300 1234567'])
            ->assertStatus(422)->assertJsonValidationErrors('description');
        $this->assertSame('Refresh it', $ticket->fresh()->description);
        $this->assertSame(1, MessageCheck::query()->where('source', 'form')->count());
    }

    public function test_access_details_are_shared_by_the_agency_and_read_by_the_people_doing_the_work(): void
    {
        [$owner, $employee, $manager, $ticket] = $this->fixture();
        $url = "/api/tickets/{$ticket->id}/access";

        $this->actingAs($employee)->postJson($url, ['service' => 'Mail me', 'login' => 'me@example.com'])->assertForbidden();
        $this->actingAs($owner)->postJson($url, ['service' => 'Call 0300 1234567', 'login' => 'x'])->assertStatus(422);
        $id = $this->postJson($url, ['service' => 'Website admin', 'login' => 'site@example.com', 'secret' => 'not-a-real-secret'])->assertCreated()->json('entry.id');
        $this->assertNotSame('not-a-real-secret', DB::table('ticket_access_entries')->value('secret'));

        foreach ([$employee, $manager] as $reader) {
            $this->actingAs($reader)->getJson($url)->assertOk()->assertJsonPath('entries.0.secret', 'not-a-real-secret')->assertJsonPath('can_edit', false);
        }
        $this->actingAs(User::factory()->create(['role' => Role::Employee]))->getJson($url)->assertNotFound();
        $this->actingAs($employee)->deleteJson("{$url}/{$id}")->assertForbidden();
        $this->actingAs($owner)->deleteJson("{$url}/{$id}")->assertOk();
    }

    public function test_the_manager_sees_shared_files_and_can_open_them(): void
    {
        Storage::fake(config('attachments.disk', 'local'));
        [$owner, , $manager, $ticket] = $this->fixture();
        $this->actingAs($owner)->post("/api/tickets/{$ticket->id}/attachments", ['files' => [UploadedFile::fake()->createWithContent('notes.txt', 'Brand notes')]], ['Accept' => 'application/json'])->assertCreated();

        $id = $this->actingAs($manager)->getJson('/api/client-conversations')->assertOk()->assertJsonPath('files.0.name', 'notes.txt')->assertJsonPath('files.0.from_agency', true)->json('files.0.id');
        $this->get("/api/attachments/{$id}/download")->assertOk();
    }

    private function fixture(): array
    {
        $agency = Agency::create(['name' => 'Bright Co', 'status' => 'active', 'ticket_prefix' => 'BRI']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id, 'name' => 'Omar Owner']);
        $employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Zainab Qureshi']);
        $manager = User::factory()->create(['role' => Role::Employee, 'name' => 'Hina Manager']);
        AgencyProfile::forceCreate(['agency_id' => $agency->id, 'account_manager_id' => $manager->id]);
        EmployeeAssignment::create(['holder_id' => $owner->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);
        $project = WorkItem::create(['agency_id' => $agency->id, 'client_id' => $owner->id, 'employee_id' => $employee->id, 'title' => 'Site', 'estimated_hours' => 10, 'start_date' => now()->subWeek()->toDateString(), 'due_date' => now()->addWeek()->toDateString(), 'description' => 'A website', 'status' => 'active', 'created_by' => $owner->id]);
        $ticket = Ticket::create(['work_item_id' => $project->id, 'agency_id' => $agency->id, 'created_by' => $owner->id, 'title' => 'Home page', 'description' => 'Refresh it', 'status' => 'in_progress']);

        return [$owner, $employee, $manager, $ticket];
    }
}
