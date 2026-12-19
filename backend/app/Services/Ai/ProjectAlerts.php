<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Support\SecretScanner;
use Throwable;

/**
 * AI wording for the note "ask for an update" sends to an employee. Optional and quiet: when AI is off, over budget, or
 * anything goes wrong, it returns null and the plain rule-written sentence is sent instead. Counts against the agency's
 * daily AI allowance like every other helper.
 */
class ProjectAlerts
{
    private const PURPOSE = 'project_alert';

    public function __construct(private AlertWriter $writer, private AiBudget $budget, private SecretScanner $secrets) {}

    public function available(User $owner): bool
    {
        return (bool) config('ai.alert.enabled') && AiAccess::allows($owner) && $this->writer->ready();
    }

    /** @param  string  $behind  for example "2 days past its due date" */
    public function note(User $owner, WorkItem $project, string $behind): ?string
    {
        return $project->agency_id === $owner->agency_id ? $this->wording($owner, (string) $project->title, $behind) : null;
    }

    /** The same for one ticket: only its title and how far behind it is are sent. */
    public function ticketNote(User $owner, Ticket $ticket, string $behind): ?string
    {
        return $ticket->agency_id === $owner->agency_id ? $this->wording($owner, (string) $ticket->title, $behind) : null;
    }

    private function wording(User $owner, string $title, string $behind): ?string
    {
        if (! $this->available($owner)) {
            return null;
        }
        $request = ['team' => (string) ($owner->agency?->name ?? 'the agency'), 'project' => ['title' => mb_substr($title, 0, 120), 'behind' => $behind]];
        if ($this->secrets->scan($request['project']['title']) !== []) {
            return null;
        }
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-alert' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([$driver, $model, $request]));
        $saved = AiUsage::query()->where('agency_id', $owner->agency_id)->where('input_hash', $hash)->where('purpose', self::PURPOSE)->where('status', 'ok')
            ->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();
        if ($saved !== null) {
            return (string) ($saved->reply['text'] ?? '') ?: null;
        }
        $inputTokens = (int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.alert.prompt_overhead_tokens');
        $usage = $this->budget->reserve(['agency_id' => $owner->agency_id, 'user_id' => $owner->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash],
            $driver === 'fake' ? 0.0 : $this->budget->cost($inputTokens, (int) config('ai.alert.max_output_tokens')));
        if (is_string($usage)) {
            return null;
        }
        try {
            $answer = $this->writer->write($request);
        } catch (Throwable $e) {
            report($e);
            $usage->update(['status' => 'failed']);

            return null;
        }
        $text = is_string($answer->draft['text'] ?? null) ? trim($answer->draft['text']) : '';
        $text = $text === '' || mb_strlen($text) > 400 || $this->secrets->scan($text) !== [] ? null : $text;
        $usage->update([
            'status' => $text === null ? 'failed' : 'ok', 'reply' => $text === null ? null : ['text' => $text],
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens, 'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return $text;
    }
}
