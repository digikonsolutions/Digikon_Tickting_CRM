<?php

namespace App\Services\Reports;

use App\Enums\Role;
use App\Models\AiUsage;
use App\Models\User;
use App\Services\Ai\AiAccess;
use App\Services\Ai\AiBudget;
use App\Services\Ai\BriefWriter;
use App\Services\Ai\Grounding;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * "Summarize with AI" on a report: the AI rewords facts decided by plain rules (ReportInsights for a report tab,
 * ClientMonthReport for a client's month). Owner only, one press is one use, and the same facts again are answered
 * from the saved summary at no cost. Every number is checked against the facts (Grounding); names go out as [P1].
 */
class ReportSummaries
{
    public const PURPOSE = 'report_summary';

    public const CLIENT_PURPOSE = 'client_report';

    public const PROJECT_PURPOSE = 'project_report';

    public const FAILED = 'The summary could not be written this time. The facts above are up to date.';

    public function __construct(private AiBudget $budget) {}

    public function available(User $user): bool
    {
        return $user->role === Role::AgencyOwner && (bool) config('ai.report.enabled') && AiAccess::allows($user) && match (config('ai.driver')) {
            'claude' => filled(config('ai.api_key')),
            'fake' => app()->environment('local', 'testing'),
            default => false,
        };
    }

    // ---- a report tab -----------------------------------------------------------------------------------------------

    public function saved(User $user, array $insights): ?array
    {
        return $this->savedFor($user, self::PURPOSE, $this->request($insights)[0], $insights['facts']);
    }

    /** @return array{summary: array<string, mixed>|null, message: string|null} */
    public function write(User $user, array $insights): array
    {
        [$request, $people] = $this->request($insights);

        return $this->writeFor($user, self::PURPOSE, $request, $people, $insights['facts']);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    public function request(array $insights): array
    {
        [$facts, $people] = Grounding::hide($insights['facts']);

        return [[
            'kind' => 'report',
            'report' => $insights['tab'],
            'period' => self::period($insights['range']['from'], $insights['range']['to']),
            'facts' => $facts,
        ], $people];
    }

    // ---- a client's month -------------------------------------------------------------------------------------------

    public function savedForClient(User $user, array $report): ?array
    {
        return $this->savedFor($user, self::CLIENT_PURPOSE, $this->clientRequest($report)[0], $report['facts']);
    }

    /** @return array{summary: array<string, mixed>|null, message: string|null} */
    public function writeForClient(User $user, array $report): array
    {
        [$request, $people] = $this->clientRequest($report);

        return $this->writeFor($user, self::CLIENT_PURPOSE, $request, $people, $report['facts']);
    }

    /** No client, project or agency name is sent: only the month and the counted facts. */
    public function clientRequest(array $report): array
    {
        [$facts, $people] = Grounding::hide($report['facts']);

        return [['kind' => 'client_report', 'period' => self::period($report['range']['from'], $report['range']['to']), 'facts' => $facts], $people];
    }

    // ---- one project ------------------------------------------------------------------------------------------------

    public function savedForProject(User $user, array $report): ?array
    {
        return $this->savedFor($user, self::PROJECT_PURPOSE, $this->projectRequest($report)[0], $report['facts']);
    }

    /** @return array{summary: array<string, mixed>|null, message: string|null} */
    public function writeForProject(User $user, array $report): array
    {
        [$request, $people] = $this->projectRequest($report);

        return $this->writeFor($user, self::PROJECT_PURPOSE, $request, $people, $report['facts']);
    }

    /** No project, client or ticket names are sent: only the counted facts and today's date. */
    public function projectRequest(array $report): array
    {
        [$facts, $people] = Grounding::hide($report['facts']);

        return [['kind' => 'project_report', 'period' => self::period($report['range']['from'], $report['range']['to']), 'facts' => $facts], $people];
    }

    // ---- shared -----------------------------------------------------------------------------------------------------

    private function savedFor(User $user, string $purpose, array $request, array $facts): ?array
    {
        if (! $this->available($user)) {
            return null;
        }
        $usage = AiUsage::query()->where('agency_id', $user->agency_id)->where('purpose', $purpose)->where('status', 'ok')
            ->where('input_hash', $this->hash($request))
            ->where('created_at', '>=', now()->subDays((int) config('ai.reuse_days')))->latest('id')->first();

        return $usage === null ? null : $this->present($usage, $facts);
    }

    /** @return array{summary: array<string, mixed>|null, message: string|null} */
    private function writeFor(User $user, string $purpose, array $request, array $people, array $facts): array
    {
        abort_unless($this->available($user), 404);
        if ($facts === []) {
            return ['summary' => null, 'message' => 'There is nothing to summarise for this period yet.'];
        }
        if (($saved = $this->savedFor($user, $purpose, $request, $facts)) !== null) {
            return ['summary' => $saved, 'message' => null];
        }
        $driver = (string) config('ai.driver');
        $model = $driver === 'fake' ? 'test-report' : (string) config('ai.model');
        $usage = $this->budget->reserve(
            ['agency_id' => $user->agency_id, 'user_id' => $user->id, 'purpose' => $purpose, 'driver' => $driver, 'model' => $model, 'input_hash' => $this->hash($request)],
            $driver === 'fake' ? 0.0 : $this->budget->cost((int) ceil(strlen((string) json_encode($request)) / 3) + (int) config('ai.report.prompt_overhead_tokens'), (int) config('ai.report.max_output_tokens')),
        );
        if (is_string($usage)) {
            return ['summary' => null, 'message' => $usage];
        }

        try {
            $writer = app(BriefWriter::class);
            if (! $writer->ready()) {
                throw new \RuntimeException('The summary writer is not ready.');
            }
            $answer = $writer->write($request);
        } catch (Throwable $e) {
            report($e);
            $usage->update(['status' => 'failed']);

            return ['summary' => null, 'message' => self::FAILED];
        }
        $checked = Grounding::check($answer->draft, $facts, $people);
        $usage->update([
            'status' => $checked === null ? 'failed' : 'ok', 'reply' => $checked,
            'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens, 'cost_usd' => $this->budget->cost($answer->inputTokens, $answer->outputTokens),
        ]);

        return $checked === null
            ? ['summary' => null, 'message' => self::FAILED]
            : ['summary' => $this->present($usage->fresh(), $facts), 'message' => null];
    }

    private function present(AiUsage $usage, array $facts): array
    {
        $byKey = array_column($facts, null, 'key');

        return [
            'headline' => $usage->reply['headline'] ?? null,
            'points' => array_values(array_filter(array_map(fn (array $p): ?array => isset($byKey[$p['fact']])
                ? ['fact' => $p['fact'], 'text' => $p['text'], 'severity' => $byKey[$p['fact']]['severity']]
                : null, $usage->reply['points'] ?? []))),
            'written_at' => $usage->created_at?->toISOString(),
        ];
    }

    private static function period(string $from, string $to): string
    {
        return CarbonImmutable::parse($from)->format('j M Y').' to '.CarbonImmutable::parse($to)->format('j M Y');
    }

    private function hash(array $request): string
    {
        return hash('sha256', json_encode([config('ai.driver'), $request]));
    }
}
