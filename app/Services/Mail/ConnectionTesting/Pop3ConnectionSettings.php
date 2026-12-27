<?php

namespace App\Services\Mail\ConnectionTesting;

/**
 * A POP3 server and the password to log in with. POP3 accounts always use a password; sign-in accounts use IMAP.
 */
final readonly class Pop3ConnectionSettings
{
    public function __construct(
        public string $host,
        public int $port,
        public string $encryption,
        public string $username,
        #[\SensitiveParameter] public string $password,
        public float $connectTimeoutSeconds = 5.0,
        public float $readTimeoutSeconds = 5.0,
    ) {}
}
