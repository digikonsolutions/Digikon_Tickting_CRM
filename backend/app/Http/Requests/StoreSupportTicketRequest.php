<?php

namespace App\Http\Requests;

use App\Support\ServiceCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A ticket submitted from the agency portal. Everything the server owns (kind, ref, status, owner, SLA) is prohibited. */
class StoreSupportTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return self::rulesFor((string) $this->input('type'), $this->user()?->agency_id) + $this->serviceRules();
    }

    /** The extra questions of a Web or ads ticket. All optional: the person may not know the answers yet. @return array<string, mixed> */
    private function serviceRules(): array
    {
        $service = $this->input('service');
        $types = array_column(ServiceCatalog::supportQuestions(is_string($service) ? $service : null), 'key');
        $type = $this->input('service_type');
        if (! is_string($type) || ! in_array($type, $types, true)) {
            return ['service_type' => ['nullable', 'string', Rule::in($types)], 'service_answers' => ['prohibited']];
        }
        $rules = ['service_type' => ['required', 'string'], 'service_answers' => ['nullable', 'array:'.implode(',', array_column(ServiceCatalog::fields($type, 'ticket'), 'key'))]];
        foreach (ServiceCatalog::detailRules($type, 'ticket', true) as $key => $rule) {
            if ($key !== 'details.notes') {
                $rules['service_answers.'.substr($key, strlen('details.'))] = $rule;
            }
        }

        return $rules;
    }

    /** @return array<string, mixed> shared with the recurring-ticket form, which needs the same answers */
    public static function rulesFor(string $type, ?int $agencyId): array
    {
        $rules = [
            'type' => ['required', Rule::in(array_keys(config('support.types')))],
            'title' => ['required', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:10000'],
            'expected_result' => ['required', 'string', 'max:5000'],
            'service' => ['nullable', Rule::in(array_keys(config('support.services')))],
            // Both must belong to the caller's own agency: another agency's ids are simply not found.
            'end_client_id' => ['nullable', 'integer', Rule::exists('end_clients', 'id')->where('agency_id', $agencyId)],
            'related_project_id' => ['nullable', 'integer', Rule::exists('work_items', 'id')->where('agency_id', $agencyId)],
            'requested_deadline' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'issue_started_at' => ['nullable', 'date'],
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'confirm_urgent' => ['sometimes', 'boolean'],
            'impact' => ['nullable', 'array'],
            'impact.live_broken' => ['nullable', 'boolean'],
            'impact.revenue_affected' => ['nullable', 'boolean'],
            'impact.workaround' => ['nullable', 'boolean'],
            // Only the questions this type asks; anything else would be stored and shown as it came.
            'details' => ['nullable', rtrim('array:'.implode(',', array_keys(config("support.type_fields.{$type}", []))), ':')],
        ];
        foreach (config("support.type_fields.{$type}", []) as $key => [$label, $required]) {
            $rules["details.{$key}"] = [$required ? 'required' : 'nullable', 'string', 'max:5000'];
        }
        foreach (['kind', 'ref', 'status', 'assigned_to_id', 'assigned_team', 'reviewer_id', 'agency_id', 'submitted_by_id', 'scope_classification', 'billing_status', 'resolution_summary', 'resolution_category'] as $owned) {
            $rules[$owned] = ['prohibited'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        $type = (string) $this->input('type');
        $names = [];
        foreach (config("support.type_fields.{$type}", []) as $key => [$label]) {
            $names["details.{$key}"] = mb_strtolower($label);
        }

        return $names;
    }
}
