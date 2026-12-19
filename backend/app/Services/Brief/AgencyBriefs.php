<?php

namespace App\Services\Brief;

use App\Models\AiUsage;
use App\Models\User;
use App\Services\AgencyDashboardService;
use App\Services\AgencyInsights;
use App\Services\Ai\AiAccess;
use App\Services\Ai\AiBudget;
use App\Services\Ai\BriefWriter;
use App\Services\Ai\Grounding;
use Throwable;

/**
 * "Today's brief" for an agency owner. The rules (BriefFacts) decide what matters; when the AI is on, it rewords those
 * facts into a headline and a few points, once a day per agency. What the AI writes is checked before it is shown:
 * each point must name one of the facts, and every number in it must appear in that fact, or the rules' own sentence
 * is used. People are sent as [P1], [P2]… and put back afterwards, so no name leaves the system.
 */
class AgencyBriefs
{
    public const PURPOSE = 'agency_brief';

    public const FAILED = 'The brief could not be written this time. The facts below are up to date.';

    private const MAX_POINTS = 4;

    public function __construct(
        private AgencyDashboardService $dashboard,
        private AgencySnapshots $snapshots,
        private AiBudget $budget,
    ) {}

    public function available(User $owner): bool
    {
        return (bool) config('ai.brief.enabled') && AiAccess::allows($owner) && $this->writerReady();
    }

    /**
     * Whether the configured writer could run, read from the settings alone: showing the brief never so much as builds
     * the AI writer (see AiCreditUseTest). Mirrors the writers' own ready().
     */
    private function writerReady(): bool
    {
        return match (config('ai.driver')) {
            'claude' => filled(config('ai.api_key')),
            'fake' => app()->environment('local', 'testing'),
            default => false,
        };
    }

    /** The AI writer, built only when a brief is really being written. */
    private function writer(): BriefWriter
    {
        return app(BriefWriter::class);
    }

    /**
     * The facts of today, and the AI brief written today if there is one. Reading costs nothing and sends nothing out.
     *
     * @return array<string, mixed>
     */
    public function show(User $owner): array
    {
        $facts = $this->facts($owner);

        return $this->respond($owner, $facts, $this->saved($owner));
    }

    /**
     * Writes today's brief with the AI. Without `$refresh`, the brief already written today is returned at no cost.
     *
     * @return array<string, mixed>
     */
    public function write(User $owner, bool $refresh = false): array
    {
        abort_unless($this->available($owner), 404);
        $facts = $this->facts($owner);
        $saved = $this->saved($owner);
        if ($saved !== null && ! $refresh) {
            return $this->respond($owner, $facts, $saved);
        }

        [$request, $people] = $this->request($facts);
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-brief' : (string) config('ai.model');
        $usage = $this->budget->reserve(
            ['agency_id' => $owner->agency_id, 'user_id' => $owner->id, 'purpose' => self::PURPOSE, 'driver' => $driver, 'model' => $model, 'input_hash' => $this->hash($request)],
            $driver === 'fake' ? 0.0 : $this->estimate($request),
        );
        if (is_string($usage)) {
            return $this->respond($owner, $facts, $saved, $usage);
        }

        try {
            $writer = $this->writer();
            if (! $writer->ready()) {
                throw new \RuntimeException('The brief writer is not ready.');
            }
            $answer = $writer->write($request);
        } catch (Throwable $e) {
            report($e);
            $usage->update(['status' => 'failed']);

            return $this->respond($owner, $facts, $saved, self::FAILED);
        }
        $brief = $this->check($answer->draft, $facts, $people);
        $usage->update([
            'status' => $brief === null ? 'failed' : 'ok', 'reply' => $brief,
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens, 'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return $this->respond($owner, $facts, $brief === null ? $saved : $usage->fresh(), $brief === null ? self::FAILED : null);
    }

    /** @return list<array<string, mixed>> */
    public function facts(User $owner): array
    {
        $agencyId = (int) $owner->agency_id;
        $today = AgencyInsights::today();
        $metrics = $this->snapshots->measure($agencyId, $today);
        // Reading the brief also keeps today's numbers, so a trend builds up even before the nightly run.
        $this->snapshots->record($agencyId, $metrics, $today);

        return BriefFacts::build(
            $this->dashboard->payload($owner),
            $metrics,
            $this->snapshots->around($agencyId, 7, $today),
            $this->snapshots->around($agencyId, 14, $today),
            $today,
        );
    }

    /**
     * What is sent: the facts' keys, severities and sentences, with every name swapped for [P1], [P2]…
     *
     * @return array{0: array{kind: string, date: string, facts: list<array{key: string, severity: string, text: string}>}, 1: array<string, string>}
     */
    public function request(array $facts): array
    {
        [$hidden, $people] = Grounding::hide($facts);

        return [['kind' => 'brief', 'date' => AgencyInsights::today()->format('l j F Y'), 'facts' => $hidden], $people];
    }

    /** See Grounding::check. @return array{headline: string|null, points: list<array{fact: string, text: string}>}|null */
    public function check(array $draft, array $facts, array $people): ?array
    {
        return Grounding::check($draft, $facts, $people, self::MAX_POINTS);
    }

    /** @return list<string> */
    public static function numbers(string $text): array
    {
        return Grounding::numbers($text);
    }

    // ---- internals --------------------------------------------------------------------------------------------------

    private function saved(User $owner): ?AiUsage
    {
        if (! AiAccess::offered($owner)) {
            return null;
        }

        return AiUsage::query()->where('agency_id', $owner->agency_id)->where('purpose', self::PURPOSE)->where('status', 'ok')
            ->where('created_at', '>=', AgencyInsights::today())->latest('id')->first();
    }

    /** @return array<string, mixed> */
    private function respond(User $owner, array $facts, ?AiUsage $saved, ?string $message = null): array
    {
        $byKey = array_column($facts, null, 'key');
        $available = $this->available($owner);
        $brief = null;
        if ($available && $saved !== null && is_array($saved->reply)) {
            $brief = [
                'headline' => $saved->reply['headline'] ?? null,
                // A point whose fact is gone since it was written (fixed meanwhile) is left out.
                'points' => array_values(array_filter(array_map(fn (array $p): ?array => isset($byKey[$p['fact']])
                    ? ['fact' => $p['fact'], 'text' => $p['text'], 'severity' => $byKey[$p['fact']]['severity'], 'link' => $byKey[$p['fact']]['link']]
                    : null, $saved->reply['points'] ?? []))),
                'written_at' => $saved->created_at?->toISOString(),
                'stale' => $saved->input_hash !== $this->hash($this->request($facts)[0]),
            ];
        }

        return [
            'date' => AgencyInsights::today()->toDateString(),
            'headline' => BriefFacts::headline($facts),
            'facts' => array_map(fn (array $f): array => ['key' => $f['key'], 'severity' => $f['severity'], 'text' => $f['text'], 'link' => $f['link']], $facts),
            'ai' => [
                'available' => $available,
                'brief' => $brief,
                'message' => $message,
                'allowance' => $available ? $this->budget->allowance((int) $owner->agency_id, 0.0, $owner) : null,
            ],
        ];
    }

    private function hash(array $request): string
    {
        // The date is left out so a brief written this morning is "up to date" as long as the facts are the same.
        return hash('sha256', json_encode([config('ai.driver'), $request['facts']]));
    }

    private function estimate(array $request): float
    {
        $inputTokens = (int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.brief.prompt_overhead_tokens');

        return $this->budget->cost($inputTokens, (int) config('ai.brief.max_output_tokens'));
    }
}
