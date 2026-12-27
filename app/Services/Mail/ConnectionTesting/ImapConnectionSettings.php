<?php

namespace App\Services\Mail\ConnectionTesting;

/**
 * Signed-in accounts pass an access token, which switches authentication to XOAUTH2; the password stays empty.
 */
final readonly class ImapConnectionSettings
{
    public function __construct(
        public string $host,
        public int $port,
        public string $encryption,
        public string $username,
        #[\SensitiveParameter] public string $password,
        public float $connectTimeoutSeconds = 5.0,
        public float $readTimeoutSeconds = 5.0,
        #[\SensitiveParameter] public ?string $accessToken = null,
    ) {}
}
