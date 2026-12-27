<?php

namespace Tests\Fakes;

use App\Contracts\DnsResolver;

class FakeDnsResolver implements DnsResolver
{
    /** @var list<string> */
    public array $lookups = [];

    /**
     * @param  array<string, list<string>>  $mailExchangers
     * @param  array<string, list<array{target: string, port: int, priority: int, weight: int}>>  $serviceRecords
     */
    public function __construct(private array $mailExchangers = [], private array $serviceRecords = []) {}

    public function mailExchangers(string $domain): array
    {
        $this->lookups[] = "MX {$domain}";

        return $this->mailExchangers[$domain] ?? [];
    }

    public function serviceRecords(string $name): array
    {
        $this->lookups[] = "SRV {$name}";

        return $this->serviceRecords[$name] ?? [];
    }
}
