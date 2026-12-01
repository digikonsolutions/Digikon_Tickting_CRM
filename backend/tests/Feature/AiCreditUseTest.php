<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ai\ClaudeTicketWriter;
use App\Services\Ai\TicketWriter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * API credit can only be spent from two places: the "Help me fill this ticket" button and the sample command someone
 * runs by hand. These tests fail if anything else ever gets a way to the AI.
 */
class AiCreditUseTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_helper_button_and_the_sample_command_can_reach_the_ai(): void
    {
        $users = collect(File::allFiles(app_path()))->merge(File::allFiles(base_path('routes')))
            ->filter(fn ($file): bool => preg_match('/Services\\\\Ai\\\\|Anthropic\\\\|api\.anthropic\.com/', $file->getContents()) === 1)
            ->map(fn ($file): string => str_replace('\\', '/', substr($file->getRealPath(), strlen(base_path()) + 1)))
            ->reject(fn (string $path): bool => str_starts_with($path, 'app/Services/Ai/'))
            ->sort()->values()->all();

        $this->assertSame([
            'app/Console/Commands/TryTicketDrafts.php',
            'app/Http/Controllers/TicketDraftController.php',
            'app/Models/AiUsage.php', // only names the budget class in its comment
            'app/Providers/AppServiceProvider.php', // only says which writer a setting means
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
        $agency = Agency::create(['name' => 'Northwind']);
        $owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $agency->id]);
        $admin = User::factory()->create(['role' => Role::Admin]);
        Ticket::create([
            'agency_id' => $agency->id, 'created_by' => $owner->id, 'number' => 1, 'ref' => 'DG-1', 'title' => 'Help', 'description' => 'Please.',
            'priority' => 'normal', 'status' => 'waiting_agency', 'waiting_since' => now(), 'type' => 'technical_support', 'kind' => 'support',
        ]);

        $this->actingAs($owner)->getJson('/api/agency/daily-summary')->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($owner)->postJson('/api/agency/ticket-suggestions', ['title' => 'Booking form'])->assertOk();
        $this->actingAs($admin)->postJson('/api/staff/tickets/DG-1/assignee-suggestion')->assertOk();
        $this->artisan('summary:daily')->assertSuccessful();
        $this->artisan('tickets:sla-sweep')->assertSuccessful();

        $this->assertSame(0, AiUsage::query()->count());
    }
}
