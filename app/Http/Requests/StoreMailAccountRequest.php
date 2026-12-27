<?php

namespace App\Http\Requests;

use App\Services\Mail\ConnectionTesting\MailServerRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;

class StoreMailAccountRequest extends FormRequest
{
    /** How long a POP3 account may keep server copies before Letter removes them; null keeps them. */
    public const POP3_DELETE_AFTER_DAYS = [7, 14, 30, 90];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match('/@(gmail|googlemail)\.com$/i', $value)) {
                    $fail('Use Sign in with Google for Gmail addresses. Google passwords are not accepted.');
                }
            }],
            'incoming_protocol' => ['sometimes', Rule::in(['imap', 'pop3'])],
        ];
        $incoming = $this->incomingProtocol();
        foreach ([$incoming, 'smtp'] as $protocol) {
            $rules = [...$rules, ...MailServerRules::forProtocol($protocol, $this->passwordRequirement($protocol))];
        }
        if ($incoming === 'pop3') {
            $rules['pop3_delete_after_days'] = ['nullable', 'integer', Rule::in(self::POP3_DELETE_AFTER_DAYS)];
        }

        return $rules;
    }

    /** The protocol for incoming mail: IMAP unless the user chose POP3. */
    public function incomingProtocol(): string
    {
        return $this->input('incoming_protocol') === 'pop3' ? 'pop3' : 'imap';
    }

    protected function passwordRequirement(string $protocol): string|RequiredIf
    {
        return 'required';
    }
}
