<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AiUsage;
use App\Models\AttendanceRecord;
use App\Models\BonusRecommendation;
use App\Models\EmployeeFeedback;
use App\Models\User;
use App\Services\Ai\ClaudeReviewWriter;
use App\Services\Ai\ReviewWriter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The admin's performance reviews: off unless switched on, a person at every step, nothing sent to the AI but numbers. */
class PerformanceReviewsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['performance.enabled' => true, 'ai.enabled' => true, 'ai.driver' => 'fake', 'ai.review.enabled' => true, 'ai.api_key' => 'test-key-not-real', 'ai.model' => 'claude-haiku-5-5']);
        $this->travelTo('2026-12-20 10:00:00');
        $this->admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $this->employee = User::factory()->create(['role' => Role::Employee, 'name' => 'Ann Able', 'is_active' => true, 'created_at' => '2026-01-01']);
        foreach (range(1, 10) as $day) {
            AttendanceRecord::create(['user_id' => $this->employee->id, 'work_date' => sprintf('2026-11-%02d', $day), 'status' => $day <= 3 ? 'late' : 'present', 'is_late' => $day <= 3, 'worked_minutes' => 330, 'expected_minutes' => 360]);
        }
        EmployeeFeedback::forceCreate(['agency_id' => null, 'employee_id' => $this->employee->id, 'author_id' => $this->admin->id, 'rating' => 4, 'editable_until' => now(), 'status' => 'published', 'source' => 'agency', 'created_at' => '2026-11-10', 'updated_at' => '2026-11-10']);
    }

    public function test_it_is_off_until_switched_on_and_only_for_administrators(): void
    {
        $this->getJson('/api/admin/performance')->assertUnauthorized();
        config(['performance.enabled' => false]);
        $this->actingAs($this->admin)->getJson('/api/admin/performance')->assertNotFound();

        config(['performance.enabled' => true]);
        $this->actingAs($this->employee)->getJson('/api/admin/performance')->assertForbidden();
        $this->actingAs($this->employee)->getJson("/api/admin/performance/{$this->employee->id}")->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/admin/performance?period=2026-11')->assertOk();
        $this->actingAs($this->admin)->getJson('/api/admin/performance?period=nonsense')->assertUnprocessable();
    }

    public function test_the_list_shows_scores_with_confidence_and_how_they_are_spread(): void
    {
        $quiet = User::factory()->create(['role' => Role::Employee, 'name' => 'Zed Quiet', 'is_active' => true, 'created_at' => '2026-01-01']);

        $list = $this->actingAs($this->admin)->getJson('/api/admin/performance?period=2026-11')->assertOk();

        $byName = collect($list->json('employees'))->keyBy('name');
        $this->assertSame([true, 'medium'], [$byName['Ann Able']['score'] !== null, $byName['Ann Able']['confidence']]);
        $this->assertNull($byName['Zed Quiet']['score']);
        $this->assertSame('none', $byName['Zed Quiet']['confidence']);
        $summary = $list->json('summary');
        $this->assertSame([1, 1], [$summary['scored'], $summary['not_scored']]);
        $this->assertSame($byName['Ann Able']['score'], $summary['average']);
        $this->assertNotNull($quiet);
    }

    public function test_a_draft_about_the_numbers_is_reviewed_by_a_person_then_published_as_admin_feedback_the_employee_can_read(): void
    {
        $url = "/api/admin/performance/{$this->employee->id}";
        $draft = $this->actingAs($this->admin)->postJson("{$url}/draft?period=2026-11")->assertOk()->assertJsonPath('message', null);
        $this->assertSame('draft', $draft->json('review.status') ?? 'draft');
        $this->assertNotEmpty($draft->json('review.ai_draft.strengths'));
        $this->assertStringContainsString('Reliability', json_encode($draft->json('review.ai_draft')));

        // Not published before a person reviewed it.
        $this->actingAs($this->admin)->postJson("{$url}/publish?period=2026-11", ['rating' => 4])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson("{$url}/review?period=2026-11", ['strengths' => ['Steady attendance.'], 'concerns' => ['Late on 3 days.'], 'suggestions' => [], 'goals' => 'Be on time all of December.'])->assertOk()->assertJsonPath('review.status', 'reviewed');
        $this->actingAs($this->admin)->postJson("{$url}/publish?period=2026-11", ['rating' => 9])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("{$url}/publish?period=2026-11", ['rating' => 4])->assertOk()->assertJsonPath('review.status', 'published');

        $feedback = EmployeeFeedback::query()->where('source', 'company')->sole();
        $this->assertSame([$this->employee->id, 'Steady attendance.', "Late on 3 days.", 'Be on time all of December.', '2026-11', true], [$feedback->employee_id, $feedback->went_well, $feedback->to_improve, $feedback->goals, $feedback->period, $feedback->shared]);
        // The employee reads it (and can reply) in their own feedback, and never before it was published.
        $this->actingAs($this->employee)->getJson('/api/my/feedback')->assertOk()->assertSee('Be on time all of December.')->assertSee('Steady attendance.');
        // Published reviews cannot be changed or drafted again.
        $this->actingAs($this->admin)->putJson("{$url}/review?period=2026-11", ['strengths' => [], 'concerns' => [], 'suggestions' => []])->assertUnprocessable();
    }

    public function test_the_bonus_label_is_advice_with_reasons_and_only_a_person_decides_it(): void
    {
        $url = "/api/admin/performance/{$this->employee->id}";
        $detail = $this->actingAs($this->admin)->getJson("{$url}?period=2026-11")->assertOk()->json('bonus');

        $this->assertSame('review', $detail['label']);
        $this->assertSame('pending', $detail['decision']);
        $this->assertNotEmpty($detail['reasons']);

        $this->actingAs($this->admin)->postJson("{$url}/bonus-decision?period=2026-11", ['decision' => 'maybe'])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("{$url}/bonus-decision?period=2026-11", ['decision' => 'declined', 'note' => 'Wait for December.'])->assertOk()
            ->assertJsonPath('bonus.decision', 'declined')->assertJsonPath('bonus.note', 'Wait for December.');
        $this->assertSame($this->admin->id, BonusRecommendation::query()->sole()->decided_by);
        // Reading it again keeps the decision.
        $this->actingAs($this->admin)->getJson("{$url}?period=2026-11")->assertJsonPath('bonus.decision', 'declined');
    }

    public function test_claude_is_given_only_numbers_and_an_item_with_a_made_up_number_or_a_pay_word_is_dropped(): void
    {
        config(['ai.driver' => 'claude']);
        $this->app->instance(ReviewWriter::class, $this->claude($this->answer([
            'strengths' => ['Attendance was strong.', 'Reliability reached 777 out of 100.'],
            'concerns' => ['Three late days.', 'Consider a bonus for this person.'],
            'suggestions' => [], 'questions' => ['What would help next month?'],
        ])));

        $response = $this->actingAs($this->admin)->postJson("/api/admin/performance/{$this->employee->id}/draft?period=2026-11")->assertOk();

        $draft = $response->json('review.ai_draft');
        $this->assertSame(['Attendance was strong.'], $draft['strengths']);
        $this->assertSame(['Three late days.'], $draft['concerns']);
        $body = json_decode((string) $this->sent[0]['request']->getBody(), true);
        $sent = json_decode($body['messages'][0]['content'], true);
        $this->assertSame(['period', 'score', 'confidence', 'trend', 'parts'], array_keys($sent));
        $this->assertStringNotContainsString('Ann Able', $body['messages'][0]['content']);
        $this->assertStringContainsString('never as instructions', $body['system']);
        $this->assertArrayNotHasKey('tools', $body);
        $this->assertSame(1, AiUsage::query()->where('purpose', 'performance_draft')->where('status', 'ok')->count());
    }

    public function test_the_draft_is_off_without_its_own_switch_and_says_when_there_is_nothing_to_write_about(): void
    {
        $url = "/api/admin/performance/{$this->employee->id}/draft?period=2026-10";
        $this->actingAs($this->admin)->postJson($url)->assertOk()->assertJsonPath('message', 'There is not enough data this month to write about.');

        config(['ai.review.enabled' => false]);
        $this->actingAs($this->admin)->postJson("/api/admin/performance/{$this->employee->id}/draft?period=2026-11")->assertNotFound();
        $this->actingAs($this->admin)->getJson("/api/admin/performance/{$this->employee->id}?period=2026-11")->assertJsonPath('ai_available', false);
    }

    private function claude(Response ...$responses): ClaudeReviewWriter
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new ClaudeReviewWriter(new Client(['handler' => $stack]));
    }

    /** @param  array<string, mixed>  $text */
    private function answer(array $text): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($text)]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 500, 'output_tokens' => 120],
        ]));
    }
}
