<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListAdminTicketsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', 'string', 'in:todo,in_progress,in_internal_review,in_review,done,cancelled,blocked,waiting_on_client,changes_requested'],
            'agency_id' => ['sometimes', 'integer'],
            'employee_id' => ['sometimes', 'integer'],
            // The agency's account manager.
            'manager_id' => ['sometimes', 'integer'],
            'waiting_on' => ['sometimes', 'string', 'in:client,employee,team'],
            'search' => ['sometimes', 'string', 'max:120'],
            'priority' => ['sometimes', 'string', 'in:urgent,high,normal,low'],
            'overdue' => ['sometimes', 'boolean'],
            'due_soon' => ['sometimes', 'boolean'],
            // Created today, this week (Monday on) or this month.
            'period' => ['sometimes', 'string', 'in:today,week,month'],
            // Or any created-on range (inclusive days).
            'created_from' => ['sometimes', 'date_format:Y-m-d'],
            'created_to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:created_from'],
            // recent = newest first, due = soonest due first. Without it the list keeps project order.
            'sort' => ['sometimes', 'string', 'in:recent,due'],
        ];
    }
}
