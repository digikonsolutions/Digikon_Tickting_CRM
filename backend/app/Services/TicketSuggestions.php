<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\ServiceCatalog;
use Illuminate\Support\Collection;

/**
 * Suggests which open project, and so which employee, should take a new ticket. Plain rules (config/ticket_suggestions.php):
 * no AI, nothing is sent anywhere and nothing is saved. The person still creates the ticket.
 *
 * Only the caller's own agency is read: its projects, the employees behind their active assignments and its own tickets.
 * The one wider figure is free time, which counts every booking exactly like the availability endpoint already does, and
 * of approved leave only the dates are shown, never the type or the reason.
 */
class TicketSuggestions
{
    public function __construct(private StaffTime $staffTime, private TicketTemplateRegistry $templates, private AgencyUsualHours $usualHours, private SimilarTickets $similar) {}

    /**
     * @param  array{title: string, description?: string|null, service_type?: string|null, work_type?: string|null, estimated_hours?: float|int|string|null}  $request
     * @return array{suggestions: list<array<string, mixed>>, clear: bool, message: string|null, work_type: array<string, mixed>|null, priority: string}
     */
    public function suggest(User $user, array $request): array
    {
        $serviceType = $request['service_type'] ?? null;
        $serviceLabel = ServiceCatalog::has($serviceType) ? ServiceCatalog::types()[$serviceType]['label'] : '';
        $text = mb_strtolower(trim($request['title'].' '.($request['description'] ?? '')));
        $workType = $this->workTypeFor($text, $request['work_type'] ?? null);
        $estimate = isset($request['estimated_hours']) && $request['estimated_hours'] !== '' ? (float) $request['estimated_hours'] : null;

        $projects = $this->openProjects($user);
        $employees = $projects->pluck('employee')->unique('id')->values();
        $time = $this->staffTime->look($employees);
        $openTickets = $this->openTickets((int) $user->agency_id, $employees->pluck('id')->all());

        $words = $this->words($text.' '.mb_strtolower($serviceLabel));
        $rows = $projects->map(fn (WorkItem $project): array => $this->score(
            $project, $text.' '.mb_strtolower($serviceLabel), $words, $serviceType, $estimate,
            $time[$project->employee_id], (int) ($openTickets[$project->employee_id] ?? 0),
        ))->sortBy([['can_create', 'desc'], ['score', 'desc'], ['project.id', 'asc']])->values();

        $first = $rows->first();
        $second = $rows->get(1);
        // A project that fits the request at least as well but cannot take the ticket must be said, not passed over.
        $full = $first !== null && $first['can_create']
            ? $rows->first(fn (array $row): bool => ! $row['can_create'] && $row['matched'] > 0 && $row['matched'] >= $first['matched'])
            : null;
        $clear = $full === null && $first !== null && $first['can_create'] && $first['matched'] > 0
            && ($second === null || ! $second['can_create'] || $first['score'] - $second['score'] >= (int) config('ticket_suggestions.clear_lead'));
        $shown = $rows->take((int) config('ticket_suggestions.limit'));
        if ($full !== null && ! $shown->contains(fn (array $row): bool => $row['project']['id'] === $full['project']['id'])) {
            $shown = $shown->slice(0, -1)->push($full);
        }

        return [
            'suggestions' => $shown->map(fn (array $row): array => array_diff_key($row, ['score' => 0, 'matched' => 0]))->values()->all(),
            'clear' => $clear,
            'message' => match (true) {
                $first === null => 'There is no open project with an active employee yet. Create a project first.',
                ! $first['can_create'] => 'No open project has enough hours left for this ticket. Lower the estimate or add hours to a project.',
                $full !== null => "The closest match, {$full['project']['title']}, does not have enough hours left. Add hours to it or choose another.",
                ! $clear => 'There is no single clear choice. Check the reasons and choose the one you want.',
                default => null,
            },
            'work_type' => $workType,
            // "Usually N h": this agency's own finished tickets of the type, else the general figure.
            'usual_hours' => $this->usualHours->forType((int) $user->agency_id, $workType['key'] ?? null),
            'priority' => $this->priorityFor($text),
            'size_hint' => self::sizeHint($estimate),
            // Open tickets that may already say the same: shown before a second one is made.
            'similar' => $this->similar->find($user, $request['title'], $request['description'] ?? null),
        ];
    }

    /** A nudge to split a ticket whose estimate is a lot for one ticket, or nothing. */
    public static function sizeHint(?float $hours): ?string
    {
        if ($hours === null || $hours <= (float) config('ticket_suggestions.split_hours')) {
            return null;
        }
        $shown = rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');

        return "{$shown} h is a lot for one ticket. Smaller tickets are easier to finish, review and approve one by one: consider splitting it.";
    }

    /** "high" when the (lower-case) words say something is broken or pressing; "urgent" is a person's choice. */
    public function priorityFor(string $text): string
    {
        return $this->found($text, config('ticket_suggestions.high_priority_words', [])) > 0 ? 'high' : 'normal';
    }

    /** Open projects of the caller's agency whose employee still holds an active assignment. @return Collection<int, WorkItem> */
    private function openProjects(User $user): Collection
    {
        return WorkItem::query()
            ->with(['employee.employeeProfile', 'employee.skills', 'assignment', 'services'])
            ->withSum(['tickets as ticket_hours' => fn ($q) => $q->where('status', '!=', 'cancelled')], 'estimated_hours')
            ->where('agency_id', $user->agency_id)
            ->whereIn('status', ['scheduled', 'in_progress'])
            ->orderBy('id')
            ->get()
            ->filter(fn (WorkItem $p): bool => $p->assignment !== null && $p->assignment->status === 'active'
                && $p->assignment->agency_id === $p->agency_id && $p->assignment->employee_id === $p->employee_id
                && $p->employee !== null && $p->employee->is_active && $p->employee->role === Role::Employee)
            ->values();
    }

    /**
     * @param  list<string>  $words
     * @param  array{points: int, free: string, warnings: list<string>}  $time
     * @return array<string, mixed>
     */
    private function score(WorkItem $project, string $text, array $words, ?string $serviceType, ?float $estimate, array $time, int $openTickets): array
    {
        $points = config('ticket_suggestions.points');
        $employee = $project->employee;
        $reasons = [];
        $warnings = [];
        $score = 0;
        // The part of the score that comes from the request itself: service, words and skills.
        $matched = 0;

        $serviceKeys = $project->services->pluck('service_key')->push($project->service_type)->filter()->unique();
        if ($serviceType && $serviceKeys->contains($serviceType)) {
            $matched += $points['same_service'];
            $reasons[] = 'This project already includes '.(ServiceCatalog::types()[$serviceType]['label'] ?? $serviceType).'.';
        }

        $labels = $project->services->map(fn ($s): string => $s->label())->implode(' ');
        $shared = array_values(array_intersect($words, $this->words(mb_strtolower($project->title.' '.$project->description.' '.$labels))));
        if ($shared !== []) {
            $matched += min($points['word_max'], count($shared) * $points['word']);
            $reasons[] = 'The project mentions: '.implode(', ', array_slice($shared, 0, 5)).'.';
        }

        [$skillPoints, $skillReason] = $this->skillMatch($employee, $text);
        $matched += $skillPoints;
        if ($skillReason !== null) {
            $reasons[] = $skillReason;
        }

        $score += $matched;

        $score += $time['points'];
        $reasons[] = $time['free'];

        if ($openTickets > 0) {
            $score += max($points['open_ticket_max'], $openTickets * $points['open_ticket']);
        }
        $reasons[] = match ($openTickets) {
            0 => 'No open tickets on your projects.',
            1 => '1 open ticket on your projects.',
            default => "{$openTickets} open tickets on your projects.",
        };

        array_push($warnings, ...$time['warnings']);

        // The same limit the planner enforces on creation: a project with planned hours cannot be over-filled.
        $total = round($project->scheduledHours(), 2);
        $remaining = $total > 0 ? round(max(0, $total - (float) $project->ticket_hours), 2) : null;
        $canCreate = true;
        if ($remaining !== null && ($remaining <= 0 || ($estimate !== null && $estimate > $remaining + 0.0001))) {
            $canCreate = false;
            $warnings[] = $remaining <= 0 ? 'No hours left on this project.' : 'Only '.$this->number($remaining).' h left on this project.';
        } elseif ($remaining !== null) {
            $reasons[] = $this->number($remaining).' h left on this project.';
        }

        return [
            'project' => ['id' => $project->id, 'title' => $project->title],
            'employee' => ['id' => $employee->id, 'name' => $employee->name],
            'reasons' => $reasons,
            'warnings' => $warnings,
            'can_create' => $canCreate,
            'score' => $score,
            'matched' => $matched,
        ];
    }

    /**
     * Unfinished project tickets each employee has for this agency only.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, int>
     */
    private function openTickets(int $agencyId, array $employeeIds): array
    {
        return Ticket::query()
            ->join('work_items', 'work_items.id', '=', 'tickets.work_item_id')
            ->where('work_items.agency_id', $agencyId)->whereIn('work_items.employee_id', $employeeIds)
            ->whereNotIn('work_items.status', ['completed', 'cancelled'])
            ->whereNotIn('tickets.status', ['done', 'cancelled'])
            ->selectRaw('work_items.employee_id AS employee_id, COUNT(*) AS open_tickets')
            ->groupBy('work_items.employee_id')
            ->pluck('open_tickets', 'employee_id')->all();
    }

    /**
     * The chosen work type, or the one the (lower-case) words point to, with its starting checklist.
     *
     * @return array<string, mixed>|null
     */
    public function workTypeFor(string $text, ?string $chosen = null): ?array
    {
        $key = $chosen;
        if ($key === null) {
            $best = 0;
            foreach (config('ticket_suggestions.work_type_words', []) as $type => $words) {
                $count = $this->found($text, $words);
                if ($count > $best) {
                    [$key, $best] = [$type, $count];
                }
            }
        }
        $template = $this->templates->find($key);

        return $template === null ? null : [
            'key' => $key, 'label' => $template['label'], 'checklist' => $template['checklist'], 'acceptance' => $template['acceptance'],
        ];
    }

    /**
     * What a person's skills are worth against a (lower-case) request, and the line that says which matched.
     *
     * @return array{0: int, 1: string|null}
     */
    public function skillMatch(User $person, string $text): array
    {
        $points = config('ticket_suggestions.points');
        $skills = $person->skills->filter(fn ($skill): bool => $this->skillMatches($text, mb_strtolower($skill->name)));
        if ($skills->isEmpty()) {
            return [0, null];
        }

        return [
            (int) min($points['skill_max'], $skills->sum(fn ($skill): int => $points['skill'][$skill->level] ?? 0)),
            'Matching skills: '.$skills->map(fn ($skill): string => "{$skill->name} ({$skill->level})")->implode(', ').'.',
        ];
    }

    /**
     * Profiles name skills in full ("GHL Workflow Automation") while a request uses one word of it, so a skill matches
     * on its whole name or on any telling word of it, singular or plural.
     */
    private function skillMatches(string $text, string $name): bool
    {
        if ($this->contains($text, $name)) {
            return true;
        }
        foreach (array_diff($this->words($name), config('ticket_suggestions.ignored_skill_words', [])) as $word) {
            if ($this->contains($text, mb_strlen($word) > 4 ? preg_replace('/s$/', '', $word) : $word)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $phrases */
    private function found(string $text, array $phrases): int
    {
        return count(array_filter($phrases, fn (string $phrase): bool => $this->contains($text, $phrase)));
    }

    /** Whole words only (a plural "s" is allowed), so "form" is not found in "platform". */
    private function contains(string $text, string $phrase): bool
    {
        return $phrase !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($phrase, '/').'s?(?![\p{L}\p{N}])/u', $text) === 1;
    }

    /** The telling words of a text, each once. @return list<string> */
    private function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', $text, $matches);

        return array_values(array_diff(array_unique($matches[0]), config('ticket_suggestions.ignored_words', [])));
    }

    private function number(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
    }
}
