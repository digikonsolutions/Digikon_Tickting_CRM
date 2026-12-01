<?php

namespace App\Services\Ai;

use App\Models\AiUsage;
use App\Models\User;
use App\Services\Support\SecretScanner;
use App\Services\TicketTemplateRegistry;
use App\Support\ServiceCatalog;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "Help me fill this ticket": a draft to read and change, never a ticket. In order: the switch, the secret check, a
 * saved reply for the same request, the limits, one call, and a check of what came back.
 */
class TicketDrafts
{
    public const FAILED = 'The AI helper could not prepare this one. Please fill in the ticket yourself.';

    private const PURPOSE = 'ticket_draft';

    public function __construct(private TicketWriter $writer, private AiBudget $budget, private TicketTemplateRegistry $templates, private SecretScanner $secrets) {}

    public function available(User $user): bool
    {
        if (! config('ai.enabled') || $user->agency_id === null || ! $this->writer->ready()) {
            return false;
        }
        $allowed = trim((string) config('ai.agencies'));
        $listed = $allowed === '*' || in_array((string) $user->agency_id, array_map('trim', explode(',', $allowed)), true);

        // Switched on before the database was updated: stay hidden instead of failing.
        return $listed && Schema::hasTable('ai_usages');
    }

    public function testMode(): bool
    {
        return config('ai.driver') === 'fake';
    }

    /** What this agency has used and has left today (see AiBudget::allowance). @return array{limit: int, used: int, left: int, paused: bool} */
    public function allowance(User $user): array
    {
        // The smallest call there can be: instructions and a full reply, with nothing typed.
        $next = $this->testMode() ? 0.0 : $this->estimate($this->request('', '', null));

        return $this->budget->allowance((int) $user->agency_id, $next);
    }

    /**
     * @param  array{title: string, description?: string|null, service_type?: string|null}  $input
     * @return array{draft: array<string, mixed>|null, draft_id: int|null, message: string|null, reused: bool}
     */
    public function draft(User $user, array $input): array
    {
        abort_unless($this->available($user), 404);
        $title = trim($input['title']);
        $description = trim((string) ($input['description'] ?? ''));
        if ($this->secrets->scan($title, $description) !== []) {
            throw ValidationException::withMessages(['description' => SecretScanner::MESSAGE]);
        }
        $request = $this->request($title, $description, $input['service_type'] ?? null);
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-writer' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([$driver, $model, $request]));

        $saved = AiUsage::query()->where('agency_id', $user->agency_id)->where('input_hash', $hash)->where('status', 'ok')
            ->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();
        if ($saved !== null) {
            return ['draft' => $saved->reply, 'draft_id' => $saved->id, 'message' => null, 'reused' => true];
        }

        $estimate = $driver === 'fake' ? 0.0 : $this->estimate($request);
        $usage = $this->budget->reserve([
            'agency_id' => $user->agency_id, 'user_id' => $user->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash,
        ], $estimate);
        if (is_string($usage)) {
            return ['draft' => null, 'draft_id' => null, 'message' => $usage, 'reused' => false];
        }

        try {
            $reply = $this->writer->write($request);
        } catch (Throwable $e) {
            report($e);
            // What it cost is unknown, so the estimate stays counted.
            $usage->update(['status' => 'failed']);

            return ['draft' => null, 'draft_id' => null, 'message' => self::FAILED, 'reused' => false];
        }
        $draft = $this->checked($reply->draft);
        $usage->update([
            'status' => $draft === null ? 'failed' : 'ok', 'reply' => $draft,
            'input_tokens' => $reply->inputTokens, 'output_tokens' => $reply->outputTokens,
            'cost_usd' => $this->budget->cost($reply->inputTokens, $reply->outputTokens),
        ]);

        return ['draft' => $draft, 'draft_id' => $draft === null ? null : $usage->id, 'message' => $draft === null ? self::FAILED : null, 'reused' => false];
    }

    /**
     * Everything a writer is given about one ticket.
     *
     * @return array{title: string, description: string, service: string|null, work_types: array<string, string>, usual_hours: array<string, int|float>}
     */
    public function request(string $title, string $description, ?string $service): array
    {
        return [
            'title' => $title,
            'description' => $description,
            'service' => ServiceCatalog::has($service) ? ServiceCatalog::types()[$service]['label'] : null,
            'work_types' => array_column($this->templates->all(), 'label', 'key'),
            'usual_hours' => config('ticket_suggestions.usual_hours', []),
        ];
    }

    /** The most one call is likely to cost: the text and instructions sent, and a reply of full length. */
    public function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen(json_encode($request)) / 3) + (int) config('ai.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.max_output_tokens'));
    }

    /**
     * A reply is used only when every part fits what a ticket accepts; anything extra is dropped. "urgent" is never
     * taken from it, and the acceptance criteria come from our own template.
     *
     * @param  array<string, mixed>  $reply
     * @return array<string, mixed>|null
     */
    public function checked(array $reply): ?array
    {
        $check = Validator::make($reply, [
            'title' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:5000'],
            'work_type' => ['nullable', 'string', Rule::in(TicketTemplateRegistry::types())],
            'priority' => ['required', Rule::in(['low', 'normal', 'high'])],
            'checklist' => ['present', 'array', 'max:15'],
            'checklist.*' => ['required', 'string', 'max:300'],
            'questions' => ['present', 'array', 'max:6'],
            'questions.*' => ['required', 'string', 'max:300'],
        ]);
        if ($check->fails()) {
            return null;
        }
        $template = $this->templates->find($reply['work_type'] ?? null);
        $hours = $this->hours($reply['estimated_hours'] ?? null);
        $reason = $reply['hours_reason'] ?? null;

        return [
            'title' => $reply['title'],
            'description' => $reply['description'],
            'work_type' => $reply['work_type'] ?? null,
            'work_type_label' => $template['label'] ?? null,
            'acceptance' => $template['acceptance'] ?? null,
            'priority' => $reply['priority'],
            'estimated_hours' => $hours,
            'hours_reason' => $hours !== null && is_string($reason) && trim($reason) !== '' ? mb_substr(trim($reason), 0, 200) : null,
            'checklist' => array_values($reply['checklist']),
            'questions' => array_values($reply['questions']),
        ];
    }

    /**
     * An estimate in quarter hours, or none. A missing or impossible figure costs only the estimate, not the draft.
     */
    private function hours(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $rounded = round($value * 4) / 4;

        return $rounded >= 0.25 && $rounded <= (float) config('ai.max_draft_hours') ? (float) $rounded : null;
    }
}
