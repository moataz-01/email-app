<?php

namespace App\Services\Mail\Discovery;

use App\Services\Mail\ConnectionTesting\MailServerRules;
use Illuminate\Support\Str;
use SimpleXMLElement;

/**
 * Reads Thunderbird autoconfig (config-v1.1.xml) documents published by mail providers and the ISPDB.
 */
class AutoconfigParser
{
    public const MAX_DOCUMENT_BYTES = 65_536;

    private const PASSWORD_AUTHENTICATION = ['password-cleartext', 'password-encrypted', 'plain', 'secure'];

    /**
     * Return the first IMAP, POP3 and SMTP servers that use TLS or STARTTLS and accept a password.
     * A document must offer at least one usable incoming server.
     *
     * @return array{imap: DiscoveredServer|null, pop3: DiscoveredServer|null, smtp: DiscoveredServer|null}|null
     */
    public function parse(string $document, string $email): ?array
    {
        if (strlen($document) > self::MAX_DOCUMENT_BYTES || stripos($document, '<!DOCTYPE') !== false) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($document, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($root === false || $root->getName() !== 'clientConfig' || ! isset($root->emailProvider)) {
            return null;
        }

        $imap = $this->firstUsableServer($root->emailProvider->incomingServer, 'imap', $email);
        $pop3 = $this->firstUsableServer($root->emailProvider->incomingServer, 'pop3', $email);
        if ($imap === null && $pop3 === null) {
            return null;
        }

        return ['imap' => $imap, 'pop3' => $pop3, 'smtp' => $this->firstUsableServer($root->emailProvider->outgoingServer, 'smtp', $email)];
    }

    private function firstUsableServer(?SimpleXMLElement $servers, string $type, string $email): ?DiscoveredServer
    {
        foreach ($servers ?? [] as $server) {
            if (strtolower((string) $server['type']) !== $type) {
                continue;
            }

            $encryption = match (strtoupper(trim((string) $server->socketType))) {
                'SSL' => 'tls',
                'STARTTLS' => 'starttls',
                default => null,
            };
            $methods = [];
            foreach ($server->authentication ?? [] as $method) {
                $methods[] = strtolower(trim((string) $method));
            }
            $acceptsPassword = $methods === [] || array_intersect($methods, self::PASSWORD_AUTHENTICATION) !== [];
            $host = strtolower($this->substitute(trim((string) $server->hostname), $email));
            $port = filter_var(trim((string) $server->port), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

            if ($encryption === null || ! $acceptsPassword || $port === false || preg_match(MailServerRules::HOSTNAME_PATTERN, $host) !== 1) {
                continue;
            }

            $username = $this->substitute(trim((string) $server->username), $email);
            if ($username === '' || strlen($username) > 255 || preg_match('/[\r\n\x00]/', $username) === 1) {
                $username = $email;
            }

            return new DiscoveredServer($host, $port, $encryption, $username);
        }

        return null;
    }

    private function substitute(string $template, string $email): string
    {
        return strtr($template, [
            '%EMAILADDRESS%' => $email,
            '%EMAILLOCALPART%' => Str::beforeLast($email, '@'),
            '%EMAILDOMAIN%' => Str::afterLast($email, '@'),
        ]);
    }
}
