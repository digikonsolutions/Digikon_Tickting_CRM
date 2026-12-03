<?php

namespace App\Services\Ai;

use App\Enums\Role;
use App\Models\EmployeeAssignment;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\ServiceCatalog;
use Illuminate\Support\Collection;

/**
 * "Smart fill": turns what the model understood into answers of the assistant's forms (frontend flows.js), keyed by
 * their step ids. Only values the form accepts are kept, and a project or employee is matched by name among those this
 * person may choose; anything else is left out for the person to answer. Nothing is created or saved here.
 */
class FormFill
{
    private const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    private const REQUESTS = ['more_hours', 'employee', 'renewal', 'upgrade'];

    /**
     * @param  array<string, mixed>  $input  from the model
     * @return array<string, mixed> step id => value
     */
    public function values(User $user, string $form, array $input): array
    {
        $values = match ($form) {
            'ticket' => [
                'project' => $this->byName($input['project'] ?? null, $this->projects($user)),
                'title' => $this->text($input['title'] ?? null, 160),
                'description' => $this->text($input['description'] ?? null, 5000),
                'hours' => $this->number($input['hours'] ?? null, 1000),
                'priority' => $this->one($input['priority'] ?? null, self::PRIORITIES),
            ],
            'project' => $this->project($user, $input),
            'support' => $this->support($input),
            'request' => $this->request($input),
            default => [],
        };

        return array_filter($values, fn ($value): bool => $value !== null && $value !== []);
    }

    /** What the model must know to fill in the answers a service or a support type needs. */
    public function fieldGuide(): string
    {
        $services = [];
        foreach (ServiceCatalog::types() as $key => $type) {
            $fields = [];
            foreach ($type['fields'] ?? [] as $field) {
                if (! empty($field['required'])) {
                    $fields[] = $field['key'].(isset($field['options']) ? '='.implode('|', array_keys($field['options'])) : '');
                }
            }
            $services[] = "{$key} ({$type['label']}): ".implode(', ', $fields);
        }
        $support = [];
        foreach (config('support.type_fields', []) as $type => $fields) {
            $support[] = "{$type}: ".implode(', ', array_keys(array_filter($fields, fn (array $f): bool => $f[1])));
        }

        return 'Project services and their fields: '.implode('; ', $services).'. Support types and their fields: '.implode('; ', $support).'.';
    }

    /** @param  array<string, mixed>  $input */
    private function project(User $user, array $input): array
    {
        $service = $this->choice($input['service'] ?? null, array_map(fn (array $type): string => $type['label'], ServiceCatalog::types()) + ['none' => 'Not sure yet']);
        $values = [
            'description' => $this->text($input['description'] ?? null, 5000),
            'service' => $service,
            'title' => $this->text($input['title'] ?? null, 160),
            'assignment' => $this->byName($input['employee'] ?? null, $this->assignments($user)),
            'priority' => $this->one($input['priority'] ?? null, self::PRIORITIES),
        ];
        $answers = $this->details($input);
        foreach (ServiceCatalog::types()[$service]['fields'] ?? [] as $field) {
            $given = $answers[$field['key']] ?? null;
            if ($given === null) {
                continue;
            }
            $options = $field['options'] ?? [];
            $values["detail:{$field['key']}"] = match ($field['type']) {
                'select' => $this->choice($given, $options),
                'checkbox' => array_values(array_unique(array_filter(array_map(fn (string $one): ?string => $this->choice($one, $options), explode(',', $given))))),
                default => $this->text($given, (int) ($field['max'] ?? 300)),
            };
        }

        return $values;
    }

    /** @param  array<string, mixed>  $input */
    private function support(array $input): array
    {
        $type = $this->choice($input['support_type'] ?? null, array_map(fn (array $t): string => $t['label'], config('support.types')));
        $values = [
            'type' => $type,
            'title' => $this->text($input['title'] ?? null, 160),
            'description' => $this->text($input['description'] ?? null, 10000),
            'expected' => $this->text($input['expected_result'] ?? null, 5000),
            'broken' => is_bool($input['broken'] ?? null) ? ($input['broken'] ? 'yes' : 'no') : null,
        ];
        $answers = $this->details($input);
        foreach (array_keys($type === null ? [] : config("support.type_fields.{$type}", [])) as $key) {
            $values["detail:{$key}"] = $this->text($answers[$key] ?? null, 5000);
        }

        return $values;
    }

    /** @param  array<string, mixed>  $input */
    private function request(array $input): array
    {
        return [
            'type' => $this->one($input['request_type'] ?? null, self::REQUESTS),
            'role' => $this->choice($input['role'] ?? null, config('service_catalog.employee_request.roles', [])),
            'hours_per_week' => $this->number($input['hours_per_week'] ?? null, (int) config('service_catalog.employee_request.max_hours_per_week'), whole: true),
            'duration_weeks' => $this->number($input['duration_weeks'] ?? null, (int) config('service_catalog.employee_request.max_duration_weeks'), whole: true),
            'message' => $this->text($input['message'] ?? null, 1000),
        ];
    }

    /** Open projects this person may add a ticket to. @return Collection<int, array{id: int, name: string}> */
    private function projects(User $user): Collection
    {
        return WorkItem::query()->where('agency_id', $user->agency_id)->whereIn('status', ['scheduled', 'in_progress'])
            ->when($user->role === Role::AgencyClient, fn ($q) => $q->where('client_id', $user->id))
            ->get(['id', 'title'])->map(fn (WorkItem $w): array => ['id' => $w->id, 'name' => $w->title])->toBase();
    }

    /** Employees this person may start a project with. @return Collection<int, array{id: int, name: string}> */
    private function assignments(User $user): Collection
    {
        return EmployeeAssignment::query()->with('employee:id,name')->where('agency_id', $user->agency_id)->where('status', 'active')->get()
            ->filter(fn (EmployeeAssignment $a): bool => $a->usableBy($user) && $a->employee !== null)
            ->map(fn (EmployeeAssignment $a): array => ['id' => $a->id, 'name' => $a->employee->name])->values()->toBase();
    }

    /**
     * The key of an option, given as the key or as the words people see.
     *
     * @param  array<string, string>  $options  key => label
     */
    private function choice(mixed $value, array $options): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $said = mb_strtolower(trim($value));
        foreach ($options as $key => $label) {
            if (mb_strtolower((string) $key) === $said || mb_strtolower($label) === $said) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * The one entry whose name is what was said, or the only one containing it. The id, as the form holds it.
     *
     * @param  Collection<int, array{id: int, name: string}>  $entries
     */
    private function byName(mixed $said, Collection $entries): ?string
    {
        $said = is_string($said) ? mb_strtolower(trim($said)) : '';
        if ($said === '') {
            return null;
        }
        $exact = $entries->filter(fn (array $e): bool => mb_strtolower($e['name']) === $said);
        $found = $exact->count() === 1 ? $exact : $entries->filter(fn (array $e): bool => mb_strlen($said) >= 3 && str_contains(mb_strtolower($e['name']), $said));

        return $found->count() === 1 ? (string) $found->first()['id'] : null;
    }

    /** @param  array<string, mixed>  $input @return array<string, string> field => value */
    private function details(array $input): array
    {
        $answers = [];
        foreach (is_array($input['details'] ?? null) ? $input['details'] : [] as $pair) {
            $pair = (array) $pair;
            if (is_string($pair['field'] ?? null) && is_string($pair['value'] ?? null)) {
                $answers[$pair['field']] = $pair['value'];
            }
        }

        return $answers;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** @param  list<string>  $allowed */
    private function one(mixed $value, array $allowed): ?string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }

    private function number(mixed $value, int $max, bool $whole = false): int|float|null
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $value = $whole ? (int) round($value) : round($value, 2);

        return $value > 0 && $value <= $max ? $value : null;
    }
}
