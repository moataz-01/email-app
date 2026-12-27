<?php

namespace App\Services\Mail\ConnectionTesting;

/**
 * Signed-in accounts pass an access token, which switches authentication to XOAUTH2; the password stays empty.
 */
final readonly class SmtpConnectionSettings
{
    public function __construct(
        public string $host,
        public int $port,
        public string $encryption,
        public string $username,
        #[\SensitiveParameter] public string $password,
        public float $timeoutSeconds = 10.0,
        #[\SensitiveParameter] public ?string $accessToken = null,
    ) {}
}
