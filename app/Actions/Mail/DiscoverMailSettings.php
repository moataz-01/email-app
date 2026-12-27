<?php

namespace App\Actions\Mail;

use App\Contracts\DnsResolver;
use App\Contracts\MailServerProbe;
use App\Services\Mail\ConnectionTesting\MailServerRules;
use App\Services\Mail\Discovery\AutoconfigParser;
use App\Services\Mail\Discovery\DiscoveredMailSettings;
use App\Services\Mail\Discovery\DiscoveredServer;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Finds incoming and outgoing server settings for an email address, the way Thunderbird does.
 * Only the domain leaves this device, except to the domain's own autoconfig server. When nothing is
 * published, common server names in the domain are tried without signing in.
 */
class DiscoverMailSettings
{
    private const GOOGLE_DOMAINS = ['gmail.com', 'googlemail.com'];

    private const MICROSOFT_DOMAINS = [
        'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'passport.com',
        'hotmail.co.uk', 'live.co.uk', 'outlook.co.uk', 'hotmail.fr', 'live.fr', 'outlook.fr',
        'hotmail.de', 'outlook.de', 'hotmail.it', 'outlook.it', 'hotmail.es', 'outlook.es',
    ];

    private const ISPDB_URL = 'https://autoconfig.thunderbird.net/v1.1/';

    /** Second-level labels that sit under a country code, such as co.uk or com.eg. */
    private const SECOND_LEVEL_LABELS = ['ac', 'co', 'com', 'edu', 'go', 'gov', 'ne', 'net', 'or', 'org'];

    /** Common server names are tried until this long after the lookup started. */
    private const TIME_LIMIT_SECONDS = 20;

    public function __construct(private DnsResolver $dns, private AutoconfigParser $parser, private MailServerProbe $probe) {}

    public function handle(string $email): ?DiscoveredMailSettings
    {
        $deadline = now()->addSeconds(self::TIME_LIMIT_SECONDS);
        $domain = $this->asciiDomain(Str::afterLast($email, '@'));
        if ($domain === null) {
            return null;
        }

        if (($provider = $this->signInProviderForDomain($domain)) !== null) {
            return new DiscoveredMailSettings('known', signInProvider: $provider);
        }

        return $this->fromAutoconfig("https://autoconfig.{$domain}/mail/config-v1.1.xml", $email, 'autoconfig')
            ?? $this->fromAutoconfig("https://{$domain}/.well-known/autoconfig/mail/config-v1.1.xml", $email, 'autoconfig')
            ?? $this->fromAutoconfig(self::ISPDB_URL.$domain, $email, 'ispdb')
            ?? $this->fromMailExchangers($domain, $email)
            ?? $this->fromServiceRecords($domain, $email)
            ?? $this->fromCommonServerNames($domain, $email, $deadline);
    }

    private function asciiDomain(string $domain): ?string
    {
        $ascii = idn_to_ascii(Str::lower($domain), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return is_string($ascii) && str_contains($ascii, '.') && preg_match(MailServerRules::HOSTNAME_PATTERN, $ascii) === 1
            ? $ascii : null;
    }

    private function signInProviderForDomain(string $domain): ?string
    {
        return match (true) {
            in_array($domain, self::GOOGLE_DOMAINS, true) => 'gmail',
            in_array($domain, self::MICROSOFT_DOMAINS, true) => 'microsoft',
            default => null,
        };
    }

    private function fromAutoconfig(string $url, string $email, string $source): ?DiscoveredMailSettings
    {
        try {
            $response = Http::accept('application/xml, text/xml')
                ->connectTimeout(3)
                ->timeout(5)
                ->withOptions(['allow_redirects' => ['max' => 3, 'protocols' => ['https'], 'strict' => true]])
                ->get($url);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $servers = $this->parser->parse($response->body(), $email);

        return $servers === null ? null : new DiscoveredMailSettings($source, imap: $servers['imap'], smtp: $servers['smtp'], pop3: $servers['pop3']);
    }

    private function fromMailExchangers(string $domain, string $email): ?DiscoveredMailSettings
    {
        $exchanger = $this->preferredMailExchanger($domain);
        if ($exchanger === '') {
            return null;
        }

        if (Str::endsWith($exchanger, ['.google.com', '.googlemail.com'])) {
            return new DiscoveredMailSettings('mx', signInProvider: 'gmail');
        }
        if (Str::endsWith($exchanger, '.protection.outlook.com')) {
            return new DiscoveredMailSettings('mx', signInProvider: 'microsoft');
        }

        $hostingDomain = $this->registrableDomain($exchanger);

        return $hostingDomain === $domain ? null : $this->fromAutoconfig(self::ISPDB_URL.$hostingDomain, $email, 'mx');
    }

    private function preferredMailExchanger(string $domain): string
    {
        return Str::lower($this->dns->mailExchangers($domain)[0] ?? '');
    }

    /**
     * Approximate the registrable domain of a mail exchanger without the public suffix list.
     */
    private function registrableDomain(string $host): string
    {
        $labels = explode('.', $host);
        $length = count($labels) >= 3 && in_array($labels[count($labels) - 2], self::SECOND_LEVEL_LABELS, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$length));
    }

    private function fromServiceRecords(string $domain, string $email): ?DiscoveredMailSettings
    {
        $imap = $this->serviceRecord("_imaps._tcp.{$domain}", 'tls', $email)
            ?? $this->serviceRecord("_imap._tcp.{$domain}", 'starttls', $email);
        $pop3 = $this->serviceRecord("_pop3s._tcp.{$domain}", 'tls', $email)
            ?? $this->serviceRecord("_pop3._tcp.{$domain}", 'starttls', $email);
        if ($imap === null && $pop3 === null) {
            return null;
        }

        $smtp = $this->serviceRecord("_submissions._tcp.{$domain}", 'tls', $email)
            ?? $this->serviceRecord("_submission._tcp.{$domain}", 'starttls', $email);

        return new DiscoveredMailSettings('srv', imap: $imap, smtp: $smtp, pop3: $pop3);
    }

    private function serviceRecord(string $name, string $encryption, string $email): ?DiscoveredServer
    {
        $records = $this->dns->serviceRecords($name);
        usort($records, fn (array $first, array $second): int => [$first['priority'], -$first['weight']] <=> [$second['priority'], -$second['weight']]);

        foreach ($records as $record) {
            $host = Str::lower(rtrim($record['target'], '.'));
            if ($host !== '' && $record['port'] >= 1 && $record['port'] <= 65535 && preg_match(MailServerRules::HOSTNAME_PATTERN, $host) === 1) {
                return new DiscoveredServer($host, $record['port'], $encryption, $email);
            }
        }

        return null;
    }

    /**
     * Try the names that hosting companies usually give their mail servers. Only names inside the address's own
     * domain are tried, so a password is never suggested for another company's server.
     */
    private function fromCommonServerNames(string $domain, string $email, CarbonInterface $deadline): ?DiscoveredMailSettings
    {
        $exchanger = $this->preferredMailExchanger($domain);
        $isInDomain = $exchanger === $domain || Str::endsWith($exchanger, ".{$domain}");
        $ownExchanger = $isInDomain && preg_match(MailServerRules::HOSTNAME_PATTERN, $exchanger) === 1 ? [$exchanger] : [];

        $imap = $this->firstAnswering('imap', ["mail.{$domain}", "imap.{$domain}", ...$ownExchanger], [993 => 'tls'], $email, $deadline);
        $pop3 = $imap === null
            ? $this->firstAnswering('pop3', ["mail.{$domain}", "pop.{$domain}", ...$ownExchanger], [995 => 'tls'], $email, $deadline)
            : null;
        $incoming = $imap ?? $pop3;
        if ($incoming === null) {
            return null;
        }

        $smtp = $this->firstAnswering('smtp', [$incoming->host, "smtp.{$domain}", "mail.{$domain}"], [465 => 'tls', 587 => 'starttls'], $email, $deadline);

        return new DiscoveredMailSettings('probe', imap: $imap, smtp: $smtp, pop3: $pop3);
    }

    /**
     * @param  'imap'|'pop3'|'smtp'  $protocol
     * @param  list<string>  $hosts
     * @param  array<int, 'tls'|'starttls'>  $encryptionByPort
     */
    private function firstAnswering(string $protocol, array $hosts, array $encryptionByPort, string $email, CarbonInterface $deadline): ?DiscoveredServer
    {
        foreach (array_unique($hosts) as $host) {
            foreach ($encryptionByPort as $port => $encryption) {
                if (now()->greaterThanOrEqualTo($deadline)) {
                    return null;
                }
                if ($this->probe->answers($protocol, $host, $port, $encryption)) {
                    return new DiscoveredServer($host, $port, $encryption, $email);
                }
            }
        }

        return null;
    }
}
