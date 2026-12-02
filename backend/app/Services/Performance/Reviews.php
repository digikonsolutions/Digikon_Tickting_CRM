<?php

namespace App\Services\Performance;

use App\Models\AiUsage;
use App\Models\BonusRecommendation;
use App\Models\EmployeeFeedback;
use App\Models\EmployeePerformancePeriod;
use App\Models\EmployeeReviewDraft;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\ReviewWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The monthly review of one employee: the computed scorecard, an AI draft about its numbers, what the reviewer made of it, the
 * admin feedback it becomes, and the bonus advice. A person decides at every step: the draft is never published by itself,
 * and the bonus label is only advice.
 */
class Reviews
{
    public const PARTS = ['strengths', 'concerns', 'suggestions', 'questions'];

    private const PURPOSE = 'performance_draft';

    public function __construct(private Scorecard $scorecards, private BonusAdvice $bonus, private ReviewWriter $writer, private AiBudget $budget) {}

    public function enabled(): bool
    {
        return (bool) config('performance.enabled');
    }

    public function aiAvailable(): bool
    {
        return $this->enabled() && (bool) config('ai.review.enabled') && (bool) config('ai.enabled') && $this->writer->ready();
    }

    /** Computes and keeps the scorecard of one month. @return array<string, mixed> */
    public function card(User $employee, string $period): array
    {
        $card = $this->scorecards->compute($employee, $period);
        EmployeePerformancePeriod::query()->updateOrCreate(['user_id' => $employee->id, 'period' => $period], [
            'parts' => $card['parts'], 'score' => $card['score'], 'confidence' => $card['confidence'], 'points' => $card['points'], 'computed_at' => now(),
        ]);

        return $card;
    }

    /** Scores of the three months before this one, as kept. @return list<array{period: string, score: int|null}> */
    public function trend(User $employee, string $period): array
    {
        $month = CarbonImmutable::createFromFormat('!Y-m', $period);
        $periods = array_map(fn (int $i): string => $month->subMonths($i)->format('Y-m'), [3, 2, 1]);
        $kept = EmployeePerformancePeriod::query()->where('user_id', $employee->id)->whereIn('period', $periods)->pluck('score', 'period');

        return array_map(fn (string $p): array => ['period' => $p, 'score' => $kept[$p] ?? null], $periods);
    }

    /** One AI draft about the numbers, kept for review. @return array{draft: EmployeeReviewDraft|null, message: string|null} */
    public function draft(User $admin, User $employee, string $period): array
    {
        abort_unless($this->aiAvailable(), 404);
        $card = $this->card($employee, $period);
        if ($card['score'] === null) {
            return ['draft' => null, 'message' => 'There is not enough data this month to write about.'];
        }
        $request = [
            'period' => $period, 'score' => $card['score'], 'confidence' => $card['confidence'], 'trend' => $this->trend($employee, $period),
            'parts' => array_map(fn (array $p): array => ['label' => $p['label'], 'score' => $p['score'], 'points' => $p['points'], 'detail' => $p['detail']], $card['parts']),
        ];
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-review' : (string) config('ai.model');
        $hash = hash('sha256', json_encode([$driver, $model, $request]));
        $row = EmployeeReviewDraft::query()->firstOrNew(['user_id' => $employee->id, 'period' => $period]);
        if ($row->status === 'published') {
            return ['draft' => $row, 'message' => 'This review is already published.'];
        }

        $saved = AiUsage::query()->where('input_hash', $hash)->where('purpose', self::PURPOSE)->where('status', 'ok')->latest('id')->first();
        if ($saved !== null) {
            $row->fill(['ai_draft' => $saved->reply, 'ai_usage_id' => $saved->id])->save();

            return ['draft' => $row, 'message' => null];
        }
        $usage = $this->budget->reserve(['agency_id' => null, 'user_id' => $admin->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $hash], $driver === 'fake' ? 0.0 : $this->estimate($request));
        if (is_string($usage)) {
            return ['draft' => $row->exists ? $row : null, 'message' => $usage];
        }
        try {
            $answer = $this->writer->write($request);
        } catch (Throwable $e) {
            report($e);
            $usage->update(['status' => 'failed']);

            return ['draft' => $row->exists ? $row : null, 'message' => 'The draft could not be written this time. You can write the review yourself.'];
        }
        $checked = $this->checked($answer->draft, $request);
        $usage->update([
            'status' => $checked === null ? 'failed' : 'ok', 'reply' => $checked,
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens, 'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);
        if ($checked === null) {
            return ['draft' => $row->exists ? $row : null, 'message' => 'The draft could not be written this time. You can write the review yourself.'];
        }
        $row->fill(['ai_draft' => $checked, 'ai_usage_id' => $usage->id])->save();

        return ['draft' => $row, 'message' => null];
    }

    /**
     * What the reviewer made of it. Their own words are kept as they wrote them.
     *
     * @param  array{strengths: list<string>, concerns: list<string>, suggestions: list<string>, goals: string}  $edited
     */
    public function saveReview(User $admin, User $employee, string $period, array $edited): EmployeeReviewDraft
    {
        $row = EmployeeReviewDraft::query()->firstOrNew(['user_id' => $employee->id, 'period' => $period]);
        if ($row->status === 'published') {
            throw ValidationException::withMessages(['review' => 'This review is already published.']);
        }
        $row->fill(['edited' => $edited, 'status' => 'reviewed', 'reviewer_id' => $admin->id])->save();

        return $row;
    }

    /** Publishes the reviewed text as the administrator's feedback for the month; the employee can read and reply to it. */
    public function publish(User $admin, User $employee, string $period, int $rating): EmployeeReviewDraft
    {
        $row = EmployeeReviewDraft::query()->where('user_id', $employee->id)->where('period', $period)->first();
        if ($row === null || $row->status !== 'reviewed' || empty($row->edited)) {
            throw ValidationException::withMessages(['review' => 'Review and save the text first.']);
        }
        $edited = $row->edited;

        return DB::transaction(function () use ($row, $admin, $employee, $period, $rating, $edited): EmployeeReviewDraft {
            $feedback = EmployeeFeedback::forceCreate([
                'agency_id' => null, 'employee_id' => $employee->id, 'assignment_id' => null, 'author_id' => $admin->id, 'rating' => $rating,
                'went_well' => implode("\n", $edited['strengths'] ?? []) ?: null,
                'to_improve' => implode("\n", [...($edited['concerns'] ?? []), ...($edited['suggestions'] ?? [])]) ?: null,
                'goals' => ($edited['goals'] ?? '') !== '' ? $edited['goals'] : null,
                'editable_until' => now()->addDays(2), 'status' => 'published', 'source' => 'company', 'shared' => true, 'period' => $period,
            ]);
            $row->fill(['status' => 'published', 'feedback_id' => $feedback->id, 'published_at' => now()])->save();

            return $row;
        });
    }

    /** The administrator's decision on the bonus advice. A person decides; nothing here creates a payment. */
    public function decide(User $admin, User $employee, string $period, string $decision, ?string $note): BonusRecommendation
    {
        $row = BonusRecommendation::query()->where('user_id', $employee->id)->where('period', $period)->first();
        if ($row === null) {
            throw ValidationException::withMessages(['decision' => 'There is no bonus advice for this month yet.']);
        }
        $row->fill(['decision' => $decision, 'decided_by' => $admin->id, 'decided_at' => now(), 'note' => $note])->save();

        return $row;
    }

    /**
     * Only lists of short strings; any item holding a number that is not in the scorecard (so one the writer made up or
     * calculated itself) is dropped. Null when nothing usable is left.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $request
     * @return array<string, list<string>>|null
     */
    private function checked(array $draft, array $request): ?array
    {
        preg_match_all('/\d+(?:\.\d+)?/', (string) json_encode($request), $found);
        // The scale itself (out of 100) is not a made-up number.
        $allowed = array_flip($found[0]) + ['100' => 0];
        $clean = [];
        foreach (self::PARTS as $part) {
            $clean[$part] = [];
            foreach ((array) ($draft[$part] ?? []) as $item) {
                $text = is_string($item) ? trim($item) : '';
                if ($text === '' || mb_strlen($text) > 220 || preg_match('/\b(bonus|salary|pay|promotion|dismiss|fire)\b/i', $text) === 1) {
                    continue;
                }
                preg_match_all('/\d+(?:\.\d+)?/', $text, $nums);
                if (array_filter($nums[0], fn (string $n): bool => ! isset($allowed[$n])) !== []) {
                    continue;
                }
                $clean[$part][] = $text;
            }
            $clean[$part] = array_slice($clean[$part], 0, 4);
        }

        return array_sum(array_map('count', $clean)) === 0 ? null : $clean;
    }

    private function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.review.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.review.max_output_tokens'));
    }
}
