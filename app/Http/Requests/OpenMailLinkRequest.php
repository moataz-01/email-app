<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OpenMailLinkRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:2048', 'regex:/\A(?:https?:\/\/|mailto:)[^\s\x00-\x1F\x7F]+\z/i'],
        ];
    }
}
