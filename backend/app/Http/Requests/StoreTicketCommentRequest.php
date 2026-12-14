<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTicketCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:10000'],
            'is_internal' => ['sometimes', 'boolean'],
            'topic' => ['sometimes', 'nullable', \Illuminate\Validation\Rule::in(\App\Services\Conversation\ClientConversation::TOPICS)],
        ];
    }
}
