<?php

namespace App\Services\Mail\Discovery;

final readonly class DiscoveredServer
{
    public function __construct(
        public string $host,
        public int $port,
        public string $encryption,
        public string $username,
    ) {}

    /** @return array{host: string, port: int, encryption: string, username: string} */
    public function toArray(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'encryption' => $this->encryption, 'username' => $this->username];
    }
}
