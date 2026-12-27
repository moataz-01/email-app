<?php

namespace App\Services\Mail\Discovery;

use App\Contracts\DnsResolver;
use Throwable;

class SystemDnsResolver implements DnsResolver
{
    public function mailExchangers(string $domain): array
    {
        $records = $this->lookup($domain, DNS_MX);
        usort($records, fn (array $first, array $second): int => (int) ($first['pri'] ?? 0) <=> (int) ($second['pri'] ?? 0));

        return array_values(array_filter(array_map(
            fn (array $record): string => rtrim((string) ($record['target'] ?? ''), '.'),
            $records,
        )));
    }

    public function serviceRecords(string $name): array
    {
        return array_map(fn (array $record): array => [
            'target' => (string) ($record['target'] ?? ''),
            'port' => (int) ($record['port'] ?? 0),
            'priority' => (int) ($record['pri'] ?? 0),
            'weight' => (int) ($record['weight'] ?? 0),
        ], $this->lookup($name, DNS_SRV));
    }

    /** @return list<array<string, mixed>> */
    private function lookup(string $name, int $type): array
    {
        try {
            $records = @dns_get_record($name, $type);
        } catch (Throwable) {
            return [];
        }

        return is_array($records) ? $records : [];
    }
}
