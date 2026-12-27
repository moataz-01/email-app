<?php

namespace App\Contracts;

interface DnsResolver
{
    /**
     * Mail exchanger hostnames for a domain, most preferred first.
     *
     * @return list<string>
     */
    public function mailExchangers(string $domain): array;

    /**
     * Service (SRV) records for a fully qualified service name such as _imaps._tcp.example.com.
     *
     * @return list<array{target: string, port: int, priority: int, weight: int}>
     */
    public function serviceRecords(string $name): array;
}
