<?php

namespace App\Http\Requests;

use App\Actions\Mail\ChangeMailMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeMailMessagesRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'messages' => ['required', 'array', 'min:1', 'max:100'],
            'messages.*' => ['required', 'integer', 'min:1', 'distinct'],
            'action' => ['required', 'string', Rule::in(ChangeMailMessages::ACTIONS)],
            'mailbox' => ['required_if:action,move', 'nullable', 'integer', 'min:1'],
            'permanent' => ['sometimes', 'boolean'],
        ];
    }
}
