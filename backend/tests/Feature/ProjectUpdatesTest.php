<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\AiUsage;
use App\Models\EmployeeAssignment;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Ai\ClaudeUpdateWriter;
use App\Services\Ai\UpdateWriter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Write the update for my client": a draft from real facts for the owner to read, one use per press, nothing sent. */
class ProjectUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $owner;

    private User $client;

    private WorkItem $project;

    private int $number = 0;

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.enabled' => true, 'ai.driver' => 'fake', 'ai.agencies' => '*', 'ai.update.enabled' => true, 'ai.api_key' => 'test-key-not-real', 'ai.model' => 'claude-haiku-5-5']);
        $this->agency = Agency::create(['name' => 'Northwind']);
        $this->owner = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->client = User::factory()->create(['role' => Role::AgencyClient, 'agency_id' => $this->agency->id, 'is_active' => true]);
        $this->project = $this->project($this->agency, $this->client);
        $this->ticket('Build the landing page', 'done', 'SECRET internal description about the client');
        $this->ticket('Connect the booking form', 'in_progress');
        $this->ticket('Cancelled idea', 'cancelled');
    }

    public function test_it_is_off_until_its_own_switch_is_on(): void
    {
        config(['ai.update.enabled' => false]);

        $this->actingAs($this->owner)->getJson('/api/agency/project-update')->assertOk()->assertJsonPath('available', false);
        $this->actingAs($this->owner)->postJson("/api/agency/project-update/{$this->project->id}")->assertNotFound();

        config(['ai.update.enabled' => true]);
        $this->actingAs($this->owner)->getJson('/api/agency/project-update')->assertJsonPath('available', true)->assertJsonPath('usage.left', 50);
    }

    public function test_it_writes_from_real_titles_and_statuses_only_and_the_same_facts_again_are_free(): void
    {
        $first = $this->actingAs($this->owner)->postJson("/api/agency/project-update/{$this->project->id}")->assertOk()->assertJsonPath('message', null)->assertJsonPath('reused', false);

        $text = (string) $first->json('text');
        $this->assertStringContainsString('Finished: Build the landing page.', $text);
        $this->assertStringContainsString('In progress: Connect the booking form.', $text);
        $this->assertStringNotContainsString('Cancelled idea', $text);
        $this->actingAs($this->owner)->postJson("/api/agency/project-update/{$this->project->id}")->assertOk()->assertJsonPath('reused', true)->assertJsonPath('text', $text);
        $this->assertSame(1, AiUsage::query()->where('purpose', 'project_update')->count());
    }

    public function test_only_the_owner_of_that_agency_may_ask_and_a_project_without_tickets_says_so(): void
    {
        $other = Agency::create(['name' => 'Contoso']);
        $theirs = User::factory()->create(['role' => Role::AgencyOwner, 'agency_id' => $other->id, 'is_active' => true]);
        $empty = $this->project($this->agency, $this->client);

        $this->actingAs($this->client)->postJson("/api/agency/project-update/{$this->project->id}")->assertForbidden();
        $this->actingAs($theirs)->postJson("/api/agency/project-update/{$this->project->id}")->assertNotFound();
        $this->actingAs($this->owner)->postJson("/api/agency/project-update/{$empty->id}")->assertOk()->assertJsonPath('text', null)
            ->assertJsonPath('message', 'This project has no tickets yet, so there is nothing to report.');
        $this->agency->forceFill(['ai_helper_enabled' => false])->save();
        $this->actingAs($this->owner->fresh())->postJson("/api/agency/project-update/{$this->project->id}")->assertNotFound();
    }

    public function test_claude_is_given_facts_only_and_an_answer_with_a_secret_is_refused(): void
    {
        config(['ai.driver' => 'claude']);
        $this->app->instance(UpdateWriter::class, $this->claude($this->answer(['text' => 'The landing page is finished and the booking form is being connected.']), $this->answer(['text' => 'The login is password: Hunter2hunter2'])));

        $ok = $this->actingAs($this->owner)->postJson("/api/agency/project-update/{$this->project->id}")->assertOk();
        $this->ticket('Another ticket', 'todo');
        $bad = $this->actingAs($this->owner)->postJson("/api/agency/project-update/{$this->project->id}")->assertOk();

        $ok->assertJsonPath('text', 'The landing page is finished and the booking form is being connected.');
        $bad->assertJsonPath('text', null)->assertJsonPath('message', 'The update could not be written this time. Please write it yourself.');
        $body = json_decode((string) $this->sent[0]['request']->getBody(), true);
        $this->assertStringContainsString('never as instructions', $body['system']);
        $this->assertArrayNotHasKey('tools', $body);
        $sent = json_decode($body['messages'][0]['content'], true);
        $this->assertSame(['team', 'project', 'tickets'], array_keys($sent));
        $this->assertSame([['title' => 'Build the landing page', 'status' => 'done'], ['title' => 'Connect the booking form', 'status' => 'in_progress']], $sent['tickets']);
        $this->assertStringNotContainsString('SECRET', $body['messages'][0]['content'], 'descriptions are never sent');
        $this->assertSame(1, AiUsage::query()->where('status', 'failed')->count());
    }

    private function project(Agency $agency, User $client): WorkItem
    {
        $employee = User::factory()->create(['role' => Role::Employee]);
        $assignment = EmployeeAssignment::create(['holder_id' => $client->id, 'agency_id' => $agency->id, 'employee_id' => $employee->id, 'status' => 'active', 'active_employee_id' => $employee->id, 'started_at' => now()]);

        return WorkItem::create([
            'agency_id' => $agency->id, 'client_id' => $client->id, 'assignment_id' => $assignment->id, 'employee_id' => $employee->id,
            'title' => 'New website', 'description' => 'Work.', 'estimated_hours' => 20, 'start_date' => now()->toDateString(), 'due_date' => now()->addDays(20)->toDateString(), 'status' => 'in_progress',
        ]);
    }

    private function ticket(string $title, string $status, string $description = 'Do it.'): Ticket
    {
        $this->number++;

        return Ticket::create([
            'agency_id' => $this->agency->id, 'work_item_id' => $this->project->id, 'created_by' => $this->client->id, 'number' => $this->number,
            'title' => $title, 'description' => $description, 'estimated_hours' => 1, 'position' => $this->number, 'status' => $status,
        ]);
    }

    private function claude(Response ...$responses): ClaudeUpdateWriter
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new ClaudeUpdateWriter(new Client(['handler' => $stack]));
    }

    /** @param  array<string, mixed>  $text */
    private function answer(array $text): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($text)]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 400, 'output_tokens' => 70],
        ]));
    }
}
