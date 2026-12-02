<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\AgencyBrandingPresenter;
use App\Services\ProjectHours;
use App\Services\Support\SecretScanner;
use Throwable;

/**
 * "Write the update for my client": from a project's real facts (ticket titles and statuses, hours, planned finish date) a
 * short progress update for the owner to read, change and send. Only the owner of that agency; one press is one use, and the
 * same facts asked again are answered from the saved text at no cost. Nothing is sent to the client from here.
 */
class ProjectUpdates
{
    public const FAILED = 'The update could not be written this time. Please write it yourself.';

    private const PURPOSE = 'project_update';

    public function __construct(private UpdateWriter $writer, private AiBudget $budget, private SecretScanner $secrets) {}

    public function available(User $user): bool
    {
        return (bool) config('ai.update.enabled') && AiAccess::allows($user) && $this->writer->ready();
    }

    /** What this agency has used and has left today. @return array{limit: int, used: int, left: int, paused: bool} */
    public function allowance(User $user): array
    {
        return $this->budget->allowance((int) $user->agency_id, 0.0, $user);
    }

    /** @return array{text: string|null, message: string|null, reused: bool} */
    public function write(User $user, WorkItem $project): array
    {
        abort_unless($this->available($user) && $project->agency_id === $user->agency_id, 404);
        $request = $this->request($user, $project);
        if ($request['tickets'] === []) {
            return ['text' => null, 'message' => 'This project has no tickets yet, so there is nothing to report.', 'reused' => false];
        }
        if ($this->secrets->scan((string) $request['project']['title'], ...array_column($request['tickets'], 'title')) !== []) {
            return ['text' => null, 'message' => 'A title holds what looks like a password or key, so nothing was sent.', 'reused' => false];
        }
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-update' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([$driver, $model, $request]));

        $saved = AiUsage::query()->where('agency_id', $user->agency_id)->where('input_hash', $hash)->where('purpose', self::PURPOSE)->where('status', 'ok')
            ->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();
        if ($saved !== null) {
            return ['text' => (string) ($saved->reply['text'] ?? ''), 'message' => null, 'reused' => true];
        }
        $usage = $this->budget->reserve(['agency_id' => $user->agency_id, 'user_id' => $user->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash], $driver === 'fake' ? 0.0 : $this->estimate($request));
        if (is_string($usage)) {
            return ['text' => null, 'message' => $usage, 'reused' => false];
        }

        try {
            $answer = $this->writer->write($request);
        } catch (Throwable $e) {
            report($e);
            $usage->update(['status' => 'failed']);

            return ['text' => null, 'message' => self::FAILED, 'reused' => false];
        }
        $text = is_string($answer->draft['text'] ?? null) ? trim($answer->draft['text']) : '';
        $text = $text === '' || mb_strlen($text) > 2000 || $this->secrets->scan($text) !== [] ? null : $text;
        $usage->update([
            'status' => $text === null ? 'failed' : 'ok', 'reply' => $text === null ? null : ['text' => $text],
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens, 'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return ['text' => $text, 'message' => $text === null ? self::FAILED : null, 'reused' => false];
    }

    /**
     * The facts only: titles and statuses of the project's tickets, its hours and its planned finish. No descriptions,
     * comments, names or internal notes.
     *
     * @return array{team: string, project: array<string, mixed>, tickets: list<array{title: string, status: string}>}
     */
    public function request(User $user, WorkItem $project): array
    {
        $tickets = $project->tickets()->where('status', '!=', 'cancelled')->orderBy('position')->orderBy('id')->limit((int) config('ai.update.tickets'))->get(['title', 'status'])
            ->map(fn ($t): array => ['title' => mb_substr((string) $t->title, 0, 120), 'status' => (string) $t->status])->all();
        $hours = app(ProjectHours::class)->summary($project);

        return [
            'team' => $user->agency ? AgencyBrandingPresenter::displayName($user->agency) : 'the agency',
            'project' => ['title' => mb_substr((string) $project->title, 0, 120), 'status' => $project->status, 'due_date' => $project->due_date?->toDateString(), 'hours_total' => $hours['total'], 'hours_planned_for_tickets' => $hours['allocated']],
            'tickets' => $tickets,
        ];
    }

    private function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.update.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.update.max_output_tokens'));
    }
}
