<?php

namespace App\Services\Mail\Pop3;

use App\Contracts\ImapSocket;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationFailedException;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationUnsupportedException;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use App\Services\Mail\Imap\Exceptions\ImapTlsHandshakeException;
use App\Services\Mail\Pop3\Exceptions\Pop3MailboxBusyException;
use Throwable;

/**
 * A small POP3 client: RFC 1939, with CAPA (RFC 2449), STLS (RFC 2595) and AUTH PLAIN (RFC 5034).
 *
 * It shares the IMAP socket transport and its connection exceptions, whose failure reasons are protocol-neutral.
 * Credentials are only ever sent over TLS.
 */
class RawPop3Client
{
    public const MAX_MESSAGE_BYTES = 52_428_800;

    private const MAX_CAPABILITIES = 100;

    private const MAX_LISTING_ENTRIES = 500_000;

    /** RFC 5034 limits a command with an initial response to 255 octets. */
    private const MAX_INITIAL_RESPONSE_COMMAND = 255;

    /** Response codes (RFC 2449, RFC 3206) for a refusal that may pass when the user tries again later. */
    private const TEMPORARY_RESPONSE_CODES = ['[IN-USE]', '[LOGIN-DELAY]', '[SYS/TEMP]'];

    public function __construct(private readonly ImapSocket $socket, private readonly int $maxMessageBytes = self::MAX_MESSAGE_BYTES) {}

    /** Log in and out once, to check the settings and password. */
    public function connectAndAuthenticate(#[\SensitiveParameter] Pop3ConnectionSettings $settings): void
    {
        $this->open($settings);
        try {
            try {
                $this->quit($settings->readTimeoutSeconds);
            } catch (ImapConnectionException) {
                /** Login already succeeded; a failed goodbye cannot undo that result. */
            }
        } finally {
            $this->close();
        }
    }

    /** Connect, secure the connection with TLS, and log in. */
    public function open(#[\SensitiveParameter] Pop3ConnectionSettings $settings): void
    {
        $timeout = $settings->readTimeoutSeconds;
        try {
            if (! in_array($settings->encryption, ['tls', 'starttls'], true)) {
                throw new ImapProtocolException;
            }
            $this->socket->connect($settings->host, $settings->port, $settings->connectTimeoutSeconds);
            if ($settings->encryption === 'tls') {
                $this->socket->enableTls($timeout);
                $this->readGreeting($timeout);
            } else {
                $this->readGreeting($timeout);
                // Capabilities sent before TLS can be forged, so they are read only to follow the protocol.
                $this->capabilities($timeout);
                if (! $this->isOk($this->command('STLS', $timeout))) {
                    throw new ImapTlsHandshakeException;
                }
                $this->socket->enableTls($timeout);
            }
            $this->authenticate($settings, $this->capabilities($timeout));
        } catch (Throwable $exception) {
            $this->socket->close();
            throw $exception;
        }
    }

    public function close(): void
    {
        $this->socket->close();
    }

    /**
     * Each message's unique ID, which stays the same across sessions, by message number.
     *
     * @return array<int, string>
     */
    public function uniqueIds(float $timeout): array
    {
        $ids = [];
        foreach ($this->listing('UIDL', $timeout) as $line) {
            if (preg_match('/^([1-9][0-9]{0,9}) ([\x21-\x7E]{1,70})\r\n$/', $line, $matches) !== 1 || isset($ids[(int) $matches[1]])) {
                throw new ImapProtocolException;
            }
            $ids[(int) $matches[1]] = $matches[2];
        }

        return $ids;
    }

    /**
     * Each message's size in octets, by message number.
     *
     * @return array<int, int>
     */
    public function sizes(float $timeout): array
    {
        $sizes = [];
        foreach ($this->listing('LIST', $timeout) as $line) {
            if (preg_match('/^([1-9][0-9]{0,9}) ([0-9]{1,15})(?: [^\r\n]*)?\r\n$/', $line, $matches) !== 1 || isset($sizes[(int) $matches[1]])) {
                throw new ImapProtocolException;
            }
            $sizes[(int) $matches[1]] = (int) $matches[2];
        }

        return $sizes;
    }

    /** Download one message as it is stored on the server, with CRLF line endings. */
    public function retrieve(int $number, float $timeout): string
    {
        if ($number < 1 || ! $this->isOk($this->command("RETR {$number}", $timeout))) {
            throw new ImapProtocolException;
        }

        $message = '';
        while (($line = $this->socket->readLine($timeout)) !== ".\r\n") {
            $message .= str_starts_with($line, '.') ? substr($line, 1) : $line;
            if (strlen($message) > $this->maxMessageBytes) {
                throw new ImapProtocolException;
            }
        }

        return $message;
    }

    /** Mark a message for deletion. The server removes it only after a successful QUIT. */
    public function delete(int $number, float $timeout): void
    {
        if ($number < 1 || ! $this->isOk($this->command("DELE {$number}", $timeout))) {
            throw new ImapProtocolException;
        }
    }

    /** End the session, which makes the server remove the messages marked for deletion. */
    public function quit(float $timeout): void
    {
        if (! $this->isOk($this->command('QUIT', $timeout))) {
            throw new ImapProtocolException;
        }
    }

    /** @param list<string>|null $capabilities null when the server does not support CAPA */
    private function authenticate(#[\SensitiveParameter] Pop3ConnectionSettings $settings, ?array $capabilities): void
    {
        $timeout = $settings->readTimeoutSeconds;
        if (preg_match('/[\r\n\x00]/', $settings->username.$settings->password) === 1) {
            throw new ImapProtocolException;
        }

        if ($capabilities !== null && $this->offersSaslPlain($capabilities)) {
            $response = base64_encode("\0{$settings->username}\0{$settings->password}");
            $command = "AUTH PLAIN {$response}";
            if (strlen($command) + 2 <= self::MAX_INITIAL_RESPONSE_COMMAND) {
                $this->expectLoggedIn($this->command($command, $timeout));

                return;
            }
            $continuation = $this->command('AUTH PLAIN', $timeout);
            if ($continuation !== "+\r\n" && ! str_starts_with($continuation, '+ ')) {
                throw new ImapProtocolException;
            }
            $this->expectLoggedIn($this->command($response, $timeout));

            return;
        }

        if ($capabilities !== null && ! in_array('USER', $this->capabilityNames($capabilities), true)) {
            throw new ImapAuthenticationUnsupportedException;
        }
        $this->expectLoggedIn($this->command("USER {$settings->username}", $timeout));
        $this->expectLoggedIn($this->command("PASS {$settings->password}", $timeout));
    }

    private function expectLoggedIn(string $status): void
    {
        if ($this->isOk($status)) {
            return;
        }
        if (! str_starts_with($status, '-ERR')) {
            throw new ImapProtocolException;
        }
        foreach (self::TEMPORARY_RESPONSE_CODES as $code) {
            if (stripos($status, '-ERR '.$code) === 0) {
                throw new Pop3MailboxBusyException;
            }
        }

        throw new ImapAuthenticationFailedException;
    }

    private function readGreeting(float $timeout): void
    {
        if (! $this->isOk($this->socket->readLine($timeout))) {
            throw new ImapProtocolException;
        }
    }

    /**
     * The server's capability lines, or null when it does not support CAPA.
     *
     * @return list<string>|null
     */
    private function capabilities(float $timeout): ?array
    {
        $status = $this->command('CAPA', $timeout);
        if (str_starts_with($status, '-ERR')) {
            return null;
        }
        if (! $this->isOk($status)) {
            throw new ImapProtocolException;
        }

        return array_map(fn (string $line): string => strtoupper(trim($line)), $this->readLines($timeout, self::MAX_CAPABILITIES));
    }

    /** @param list<string> $capabilities */
    private function offersSaslPlain(array $capabilities): bool
    {
        foreach ($capabilities as $capability) {
            $words = preg_split('/\s+/', $capability) ?: [];
            if (($words[0] ?? '') === 'SASL' && in_array('PLAIN', $words, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $capabilities
     * @return list<string>
     */
    private function capabilityNames(array $capabilities): array
    {
        return array_map(fn (string $capability): string => strtok($capability, ' ') ?: '', $capabilities);
    }

    /** @return list<string> */
    private function listing(string $command, float $timeout): array
    {
        if (! $this->isOk($this->command($command, $timeout))) {
            throw new ImapProtocolException;
        }

        return $this->readLines($timeout, self::MAX_LISTING_ENTRIES);
    }

    /**
     * Read the lines of a multi-line response, without the final dot and with byte-stuffing removed.
     *
     * @return list<string>
     */
    private function readLines(float $timeout, int $maxLines): array
    {
        $lines = [];
        while (($line = $this->socket->readLine($timeout)) !== ".\r\n") {
            if (count($lines) >= $maxLines) {
                throw new ImapProtocolException;
            }
            $lines[] = str_starts_with($line, '.') ? substr($line, 1) : $line;
        }

        return $lines;
    }

    private function command(#[\SensitiveParameter] string $command, float $timeout): string
    {
        $this->socket->write($command."\r\n");

        return $this->socket->readLine($timeout);
    }

    private function isOk(string $status): bool
    {
        return $status === "+OK\r\n" || str_starts_with($status, '+OK ');
    }
}
