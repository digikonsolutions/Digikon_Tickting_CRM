<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The project (and so the employee) that will take the ticket. Ownership is checked in the controller.
            'work_item_id' => ['required', 'integer'],
        ];
    }
}
