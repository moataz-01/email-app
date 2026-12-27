<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StartOAuthSignInRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'login_hint' => ['nullable', 'string', 'email', 'max:255'],
        ];
    }
}
