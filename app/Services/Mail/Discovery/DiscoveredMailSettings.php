<?php

namespace App\Services\Mail\Discovery;

final readonly class DiscoveredMailSettings
{
    /**
     * @param  string  $source  Where the settings came from: known, autoconfig, ispdb, mx, srv or probe.
     * @param  string|null  $signInProvider  The OAuth provider the address must sign in with, instead of a password.
     */
    public function __construct(
        public string $source,
        public ?string $signInProvider = null,
        public ?DiscoveredServer $imap = null,
        public ?DiscoveredServer $smtp = null,
        public ?DiscoveredServer $pop3 = null,
    ) {}

    /**
     * @return array{
     *     source: string,
     *     sign_in: string|null,
     *     imap: array{host: string, port: int, encryption: string, username: string}|null,
     *     smtp: array{host: string, port: int, encryption: string, username: string}|null,
     *     pop3: array{host: string, port: int, encryption: string, username: string}|null,
     * }
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'sign_in' => $this->signInProvider,
            'imap' => $this->imap?->toArray(),
            'smtp' => $this->smtp?->toArray(),
            'pop3' => $this->pop3?->toArray(),
        ];
    }
}
