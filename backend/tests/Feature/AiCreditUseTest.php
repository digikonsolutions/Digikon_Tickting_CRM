<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ai\ChatModel;
use App\Services\Ai\ClaudeRequest;
use App\Services\Ai\ClaudeTicketWriter;
use App\Services\Ai\QuestionMatcher;
use App\Services\Ai\TicketWriter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * API credit can only be spent from four places: the "Help me fill this ticket" button, the chat's "Ask Claude" button,
 * the AI conversation (its own switch, off by default) and the sample command someone runs by hand. These tests fail if
 * anything else ever gets a way to the AI.
 */
class AiCreditUseTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_known_places_can_reach_the_ai(): void
    {
        $users = collect(File::allFiles(app_path()))->merge(File::allFiles(base_path('routes')))
            ->filter(fn ($file): bool => preg_match('/Services\\\\Ai\\\\|Anthropic\\\\|api\.anthropic\.com/', $file->getContents()) === 1)
            ->map(fn ($file): string => str_replace('\\', '/', substr($file->getRealPath(), strlen(base_path()) + 1)))
            ->reject(fn (string $path): bool => str_starts_with($path, 'app/Services/Ai/'))
            ->sort()->values()->all();

        $this->assertSame([
            'app/Console/Commands/EvalChat.php', // the saved chat test set: spends credit only with --run, under its own cap
            'app/Console/Commands/TryDeskReplies.php',
            'app/Console/Commands/TryEmailTickets.php',
            'app/Console/Commands/TryTicketDrafts.php',
            'app/Http/Controllers/AdminEmployeeAssistantController.php', // the admin's "describe the new employee" button
            'app/Http/Controllers/AiSettingsController.php', // only asks whether the helpers are on; it spends nothing
            'app/Http/Controllers/ChatAiController.php',
            'app/Http/Controllers/DeskOwnerController.php', // the owner's "Suggest a reply" button
            'app/Http/Controllers/ProjectActionController.php', // the owner's Automation settings: only asks whether AI wording is available
            'app/Http/Controllers/ProjectUpdateController.php', // the owner's "write the update" button
            'app/Http/Controllers/StaffTicketController.php', // the staff copilot buttons
            'app/Http/Controllers/TalkController.php',
            'app/Http/Controllers/Team/TeamAssistantController.php', // the department lead's assistant button
            'app/Http/Controllers/TicketDraftController.php',
            'app/Models/AiUsage.php', // only names the budget class in its comment
            'app/Providers/AppServiceProvider.php', // only says which writer a setting means
            // "Today's brief": written once a day on the owner's first dashboard visit, or on Refresh; behind its own switch.
            'app/Services/Brief/AgencyBriefs.php',
            'app/Services/Performance/Reviews.php', // the admin's "draft a review" button, behind its own switches
            'app/Services/ProjectNextAction.php', // the owner's "Ask for an update" button, only if they chose AI wording; the automatic daily run never uses it
            'app/Services/Reports/ReportSummaries.php', // the owner's "Summarize with AI" button on a report
            'app/Services/TicketNextAction.php', // the owner's "Ask for an update" button on a ticket, only if they chose AI wording; the automatic daily run never uses it
        ], $users);
    }

    public function test_nothing_scheduled_uses_the_ai(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

        $this->assertTrue($commands->contains(fn (string $c): bool => str_contains($c, 'summary:daily')));
        $this->assertFalse($commands->contains(fn (string $c): bool => str_contains($c, 'ai:')));
    }

    public function test_summaries_suggestions_and_reminders_work_with_the_ai_switched_on_and_never_touch_it(): void
    {
        config(['ai.enabled' => true, 'ai.driver' => 'claude', 'ai.agencies' => '*', 'ai.api_key' => 'test-key-not-real']);
        $touched = function (): never {
            throw new RuntimeException('The AI was reached.');
        };
        $this->app->bind(TicketWriter::class, $touched);
        $this->app->bind(ClaudeTicketWriter::class, $touched);
        $this->app->bind(QuestionMatcher::class, $touched);
        $this->app->bind(ChatModel::class, $touched);
        $this->app->bind(ClaudeRequest::class, $touched);
        $agency = Agency::create(['name' => 'Northwind']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id]);
        $admin = User::factory()->create(['role' => Role::Admin]);
        Ticket::create([
            'agency_id' => $agency->id, 'created_by' => $owner->id, 'number' => 1, 'ref' => 'DG-1', 'title' => 'Help', 'description' => 'Please.',
            'priority' => 'normal', 'status' => 'waiting_agency', 'waiting_since' => now(), 'type' => 'technical_support', 'kind' => 'support',
        ]);

        $this->actingAs($owner)->getJson('/api/agency/daily-summary')->assertOk()->assertJsonPath('total', 1);
        // Reading today's brief (its facts and any saved wording) never writes one; the nightly numbers never do either.
        config(['ai.brief.enabled' => true]);
        $this->app->bind(\App\Services\Ai\BriefWriter::class, $touched);
        $this->actingAs($owner)->getJson('/api/agency/brief')->assertOk();
        // Reading a report's insights (comparison, forecasts, facts, any saved summary) never writes a summary.
        config(['ai.report.enabled' => true]);
        $this->actingAs($owner)->getJson('/api/agency/reports/overview/insights')->assertOk();
        $this->artisan('agencies:snapshot')->assertSuccessful();
        $this->actingAs($owner)->postJson('/api/agency/ticket-suggestions', ['title' => 'Booking form'])->assertOk();
        $this->actingAs($admin)->postJson('/api/staff/tickets/DG-1/assignee-suggestion')->assertOk();
        // Typed chat questions, understood or not, and the preset buttons.
        $this->actingAs($owner)->postJson('/api/assistant/chat', ['message' => 'What needs me today?'])->assertOk()->assertJsonPath('understood', true);
        $this->actingAs($owner)->postJson('/api/assistant/chat', ['message' => 'banana weather'])->assertOk()->assertJsonPath('understood', false);
        $this->actingAs($owner)->postJson('/api/assistant/ask', ['question_key' => 'owner_today'])->assertOk();
        $this->artisan('summary:daily')->assertSuccessful();
        $this->artisan('tickets:sla-sweep')->assertSuccessful();

        $this->assertSame(0, AiUsage::query()->count());
    }
}
