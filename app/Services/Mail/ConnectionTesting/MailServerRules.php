<?php

namespace App\Services\Mail\ConnectionTesting;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;

class MailServerRules
{
    /** A DNS hostname: dot-separated labels of letters, digits and inner hyphens. */
    public const HOSTNAME_PATTERN = '/\A(?=.{1,253}\z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\z/';

    /**
     * @param  string|RequiredIf  $passwordRequirement  'required', or a conditional rule when a saved password may be kept.
     * @return array<string, array<int, mixed>>
     */
    public static function forProtocol(string $protocol, string|RequiredIf $passwordRequirement = 'required'): array
    {
        return [
            $protocol.'_host' => ['required', 'string', 'max:253', 'regex:'.self::HOSTNAME_PATTERN],
            $protocol.'_port' => ['required', 'integer', 'between:1,65535'],
            $protocol.'_encryption' => ['required', Rule::in(['tls', 'starttls'])],
            $protocol.'_username' => ['required', 'string', 'max:255', 'not_regex:/[\r\n\x00]/'],
            $protocol.'_password' => [$passwordRequirement, 'nullable', 'string', 'max:4096', 'not_regex:/[\r\n\x00]/'],
        ];
    }
}
