<?php

namespace App\Services\Mail\Imap;

use App\Contracts\ImapSocket;
use App\Services\Mail\ConnectionTesting\ImapConnectionSettings;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationFailedException;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationUnsupportedException;
use App\Services\Mail\Imap\Exceptions\ImapCommandRejectedException;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use DateTimeInterface;

class RawImapClient
{
    private const MAX_RESPONSE_LINES = 100;

    private const MAX_MESSAGE_BYTES = 52_428_800;

    private int $tagCounter = 0;

    /** Flags Letter may set or clear on the server. */
    private const CHANGEABLE_FLAGS = ['\\Seen', '\\Flagged', '\\Deleted', '\\Answered', '\\Draft'];

    /**
     * Folder names that give a role when the server marks no folder for it (RFC 6154 special-use is missing).
     *
     * @var array<string, list<string>>
     */
    private const ROLE_NAMES = [
        'sent' => ['sent', 'sent items', 'sent messages', 'sent mail'],
        'trash' => ['trash', 'deleted items', 'deleted messages', 'bin'],
        'drafts' => ['drafts', 'draft'],
        'spam' => ['junk', 'junk e-mail', 'junk email', 'spam', 'bulk mail'],
        'archive' => ['archive', 'archives'],
    ];

    /** @var list<string>|null Capabilities of the authenticated session, read on first use. */
    private ?array $sessionCapabilities = null;

    /** The tagged completion line of the last command, which can carry response codes such as COPYUID. */
    private string $lastCompletion = '';

    public function __construct(private readonly ImapSocket $socket) {}

    public function connectAndAuthenticate(#[\SensitiveParameter] ImapConnectionSettings $settings): void
    {
        $this->open($settings);
        try {
            try {
                $this->logout($settings->readTimeoutSeconds);
            } catch (ImapConnectionException) {
                /** Authentication already succeeded; disconnect errors cannot undo that result. */
            }
        } finally {
            $this->close();
        }
    }

    public function open(#[\SensitiveParameter] ImapConnectionSettings $settings): void
    {
        $this->tagCounter = 0;
        $this->sessionCapabilities = null;
        try {
            if (! in_array($settings->encryption, ['tls', 'starttls'], true)) {
                throw new ImapProtocolException;
            }
            $this->socket->connect($settings->host, $settings->port, $settings->connectTimeoutSeconds);
            if ($settings->encryption === 'tls') {
                $this->socket->enableTls($settings->readTimeoutSeconds);
                $this->readGreeting($settings->readTimeoutSeconds);
                $capabilities = $this->capability($settings->readTimeoutSeconds);
            } else {
                $this->readGreeting($settings->readTimeoutSeconds);
                $capabilities = array_map(strtoupper(...), $this->capability($settings->readTimeoutSeconds));
                if (! in_array('STARTTLS', $capabilities, true)) {
                    throw new ImapProtocolException;
                }
                $this->command('STARTTLS', $settings->readTimeoutSeconds);
                $this->socket->enableTls($settings->readTimeoutSeconds);
                $capabilities = $this->capability($settings->readTimeoutSeconds);
            }

            $capabilities = array_map(strtoupper(...), $capabilities);
            if ($settings->accessToken !== null) {
                if (! in_array('AUTH=XOAUTH2', $capabilities, true)) {
                    throw new ImapAuthenticationUnsupportedException;
                }
                $this->authenticateXOAuth2($settings, in_array('SASL-IR', $capabilities, true));
            } elseif (in_array('AUTH=PLAIN', $capabilities, true)) {
                $this->authenticatePlain($settings);
            } elseif (in_array('LOGINDISABLED', $capabilities, true)) {
                throw new ImapAuthenticationUnsupportedException;
            } else {
                $this->login($settings->username, $settings->password, $settings->readTimeoutSeconds);
            }
        } catch (\Throwable $exception) {
            $this->socket->close();
            throw $exception;
        }
    }

    public function close(): void
    {
        $this->socket->close();
    }

    /** @return list<array{name: string, kind: string}> */
    public function listMailboxes(float $timeout): array
    {
        $mailboxes = [];
        $leafNames = [];
        foreach ($this->execute('LIST "" "*"', $timeout, 500) as $response) {
            if (! preg_match('/^\* LIST \(([^)]*)\) (NIL|"(?:[^"\\\\]|\\\\.)*") (.+)\r\n$/is', $response, $matches)) {
                throw new ImapProtocolException;
            }
            $attributes = strtoupper($matches[1]);
            if (str_contains($attributes, '\\NOSELECT') || $this->isVirtualMailbox($attributes)) {
                continue;
            }
            $name = $this->decodeMailboxName($matches[3]);
            $delimiter = strtoupper($matches[2]) === 'NIL' ? '' : stripcslashes(substr($matches[2], 1, -1));
            $leafNames[] = mb_strtolower($delimiter === '' ? $name : (string) last(explode($delimiter, $name)));
            $kind = match (true) {
                strcasecmp($name, 'INBOX') === 0, str_contains($attributes, '\\INBOX') => 'inbox',
                str_contains($attributes, '\\SENT') => 'sent',
                str_contains($attributes, '\\DRAFTS') => 'drafts',
                str_contains($attributes, '\\TRASH') => 'trash',
                str_contains($attributes, '\\JUNK') => 'spam',
                str_contains($attributes, '\\ARCHIVE') => 'archive',
                default => 'custom',
            };
            $mailboxes[] = ['name' => $name, 'kind' => $kind];
        }

        return $this->assignRolesByName($mailboxes, $leafNames);
    }

    /** @return array{uid_validity: string, uid_next: string} */
    public function select(string $name, float $timeout): array
    {
        return $this->openMailbox('SELECT', $name, $timeout);
    }

    /**
     * Capabilities of the authenticated session. Servers often add MOVE and UIDPLUS only after login.
     *
     * @return list<string>
     */
    public function capabilities(float $timeout): array
    {
        return $this->sessionCapabilities ??= array_map(strtoupper(...), $this->capability($timeout));
    }

    /** @param list<string> $flags */
    public function storeFlags(string $uid, bool $add, array $flags, float $timeout): void
    {
        $command = 'UID STORE '.$this->uid($uid).' '.($add ? '+' : '-').'FLAGS.SILENT ('.$this->flagList($flags).')';
        $this->execute($command, $timeout);
    }

    /**
     * Moves one message to another folder of the same account, in the folder opened with select().
     * Returns the message's UIDVALIDITY and UID in the new folder when the server reports them (UIDPLUS).
     *
     * @return array{uid_validity: string, uid: string}|null
     */
    public function moveMessage(string $uid, string $target, float $timeout): ?array
    {
        $uid = $this->uid($uid);
        $target = $this->quoteMailboxName($target);
        if (in_array('MOVE', $this->capabilities($timeout), true)) {
            $responses = $this->execute("UID MOVE {$uid} {$target}", $timeout, 500);

            return $this->copiedUid([...$responses, $this->lastCompletion], $uid);
        }
        $responses = $this->execute("UID COPY {$uid} {$target}", $timeout);
        $copied = $this->copiedUid([...$responses, $this->lastCompletion], $uid);
        $this->deleteMessage($uid, $timeout);

        return $copied;
    }

    /**
     * Marks one message deleted and, when the server can expunge single messages (UIDPLUS), removes it.
     * Without UIDPLUS it stays flagged: a plain EXPUNGE would also remove messages other apps flagged.
     */
    public function deleteMessage(string $uid, float $timeout): void
    {
        $uid = $this->uid($uid);
        $canExpungeOne = in_array('UIDPLUS', $this->capabilities($timeout), true);
        $this->storeFlags($uid, true, ['\\Deleted'], $timeout);
        if ($canExpungeOne) {
            $this->execute("UID EXPUNGE {$uid}", $timeout, 500);
        }
    }

    /** @param list<string> $flags */
    public function append(string $mailbox, string $raw, array $flags, float $timeout): void
    {
        if (strlen($raw) > self::MAX_MESSAGE_BYTES) {
            throw new ImapProtocolException;
        }
        $tag = $this->nextTag();
        $this->socket->write(sprintf("%s APPEND %s (%s) {%d}\r\n", $tag, $this->quoteMailboxName($mailbox), $this->flagList($flags), strlen($raw)));
        for ($lines = 0; ; $lines++) {
            if ($lines >= self::MAX_RESPONSE_LINES) {
                throw new ImapProtocolException;
            }
            $line = $this->socket->readLine($timeout);
            if (preg_match('/^\+(?: |\r\n)/', $line)) {
                break;
            }
            if (str_starts_with($line, $tag.' ')) {
                $this->failCompletion($line, $tag);
            }
            if (! str_starts_with($line, '* ') || preg_match('/^\* BYE(?: |\r\n)/i', $line)) {
                throw new ImapProtocolException;
            }
        }
        $this->socket->write($raw);
        $this->socket->write("\r\n");
        $this->readResponses($tag, $timeout, self::MAX_RESPONSE_LINES, 4_194_304);
    }

    /**
     * @param  list<array{name: string, kind: string}>  $mailboxes
     * @param  list<string>  $leafNames  Each folder's last path segment, lower case.
     * @return list<array{name: string, kind: string}>
     */
    private function assignRolesByName(array $mailboxes, array $leafNames): array
    {
        $kinds = array_column($mailboxes, 'kind');
        foreach (self::ROLE_NAMES as $kind => $names) {
            if (in_array($kind, $kinds, true)) {
                continue;
            }
            foreach ($mailboxes as $index => $mailbox) {
                if ($mailbox['kind'] === 'custom' && in_array($leafNames[$index], $names, true)) {
                    $mailboxes[$index]['kind'] = $kind;

                    break;
                }
            }
        }

        return $mailboxes;
    }

    /**
     * @param  list<string>  $responses
     * @return array{uid_validity: string, uid: string}|null
     */
    private function copiedUid(array $responses, string $uid): ?array
    {
        foreach ($responses as $response) {
            if (preg_match('/\[COPYUID ([0-9]+) ([0-9]+) ([0-9]+)\]/i', $response, $matches) && $matches[2] === $uid) {
                return ['uid_validity' => $matches[1], 'uid' => $matches[3]];
            }
        }

        return null;
    }

    private function uid(string $uid): string
    {
        if (! preg_match('/^[1-9][0-9]{0,19}$/', $uid)) {
            throw new ImapProtocolException;
        }

        return $uid;
    }

    /** @param list<string> $flags */
    private function flagList(array $flags): string
    {
        foreach ($flags as $flag) {
            if (! in_array($flag, self::CHANGEABLE_FLAGS, true)) {
                throw new ImapProtocolException;
            }
        }

        return implode(' ', $flags);
    }

    /** @return array{uid_validity: string, uid_next: string} */
    public function examine(string $name, float $timeout): array
    {
        return $this->openMailbox('EXAMINE', $name, $timeout);
    }

    /** @return array{uid_validity: string, uid_next: string} */
    private function openMailbox(string $verb, string $name, float $timeout): array
    {
        $responses = $this->execute($verb.' '.$this->quoteMailboxName($name), $timeout);
        $validity = null;
        $next = null;
        foreach ($responses as $response) {
            if (preg_match('/\[UIDVALIDITY ([0-9]+)\]/i', $response, $matches)) {
                $validity = $matches[1];
            }
            if (preg_match('/\[UIDNEXT ([0-9]+)\]/i', $response, $matches)) {
                $next = $matches[1];
            }
        }
        if ($validity === null || $next === null) {
            throw new ImapProtocolException;
        }

        return ['uid_validity' => $validity, 'uid_next' => $next];
    }

    /** @return list<string> */
    public function searchUids(int $start, int $end, float $timeout, ?DateTimeInterface $since = null): array
    {
        if ($start < 1 || $end < $start || $end - $start > 199) {
            throw new ImapProtocolException;
        }
        $criteria = $since === null ? '' : ' SINCE '.$since->format('j-M-Y');
        foreach ($this->execute("UID SEARCH UID {$start}:{$end}{$criteria}", $timeout) as $response) {
            if (preg_match('/^\* SEARCH(.*)\r\n$/s', $response, $matches)) {
                $uids = trim($matches[1]);
                if ($uids === '') {
                    return [];
                }
                if (! preg_match('/^[0-9 ]+$/', $uids)) {
                    throw new ImapProtocolException;
                }

                $found = array_values(array_filter(explode(' ', $uids), fn (string $uid): bool => $uid !== ''));
                foreach ($found as $uid) {
                    if ((int) $uid < $start || (int) $uid > $end) {
                        throw new ImapProtocolException;
                    }
                }

                return $found;
            }
        }

        throw new ImapProtocolException;
    }

    /** @return array{raw: string, flags: list<string>, size: int} */
    public function fetchMessage(string $uid, float $timeout): array
    {
        if (! preg_match('/^[1-9][0-9]*$/', $uid)) {
            throw new ImapProtocolException;
        }
        foreach ($this->execute("UID FETCH {$uid} (UID FLAGS RFC822.SIZE BODY.PEEK[])", $timeout, maxBytes: self::MAX_MESSAGE_BYTES + 65_536) as $response) {
            if (! preg_match('/^\* [0-9]+ FETCH \(/i', $response)) {
                continue;
            }
            if (! preg_match('/\bUID '.preg_quote($uid, '/').'\b/', $response)
                || ! preg_match('/\bRFC822\.SIZE ([0-9]+)/i', $response, $size)
                || ! preg_match('/\bFLAGS \(([^)]*)\)/i', $response, $flags)
                || ! preg_match('/BODY\[\] \{([0-9]+)\}\r\n/i', $response, $literal, PREG_OFFSET_CAPTURE)) {
                throw new ImapProtocolException;
            }
            $length = (int) $literal[1][0];
            $offset = $literal[0][1] + strlen($literal[0][0]);
            $raw = substr($response, $offset, $length);
            if (strlen($raw) !== $length) {
                throw new ImapProtocolException;
            }

            return [
                'raw' => $raw,
                'flags' => preg_split('/\s+/', trim($flags[1])) ?: [],
                'size' => (int) $size[1],
            ];
        }

        throw new ImapProtocolException;
    }

    /** @return list<string> */
    public function fetchFlags(int $start, int $end, float $timeout): array
    {
        if ($start < 1 || $end < $start || $end - $start > 49) {
            throw new ImapProtocolException;
        }

        return $this->execute("UID FETCH {$start}:{$end} (UID FLAGS)", $timeout);
    }

    /**
     * Folders that only re-list messages stored in other folders (RFC 6154 \\All and \\Flagged, RFC 8457
     * \\Important), such as Gmail's All Mail, Starred and Important. Syncing them would store messages twice.
     */
    private function isVirtualMailbox(string $attributes): bool
    {
        return preg_match('/\\\\(?:ALL|FLAGGED|IMPORTANT)(?![A-Z])/', $attributes) === 1;
    }

    private function decodeMailboxName(string $encoded): string
    {
        if (preg_match('/^\{([0-9]+)\}\r\n(.*)$/s', $encoded, $matches)) {
            $encoded = substr($matches[2], 0, (int) $matches[1]);
        } elseif (str_starts_with($encoded, '"') && str_ends_with($encoded, '"')) {
            $encoded = preg_replace('/\\\\(.)/s', '$1', substr($encoded, 1, -1)) ?? '';
        } elseif (! preg_match('/^[\x21\x23-\x24\x26-\x27\x2B-\x5B\x5D-\x7A\x7C-\x7E]+$/D', $encoded)) {
            throw new ImapProtocolException;
        }

        return mb_convert_encoding($encoded, 'UTF-8', 'UTF7-IMAP');
    }

    private function quoteMailboxName(string $value): string
    {
        $encoded = mb_convert_encoding($value, 'UTF7-IMAP', 'UTF-8');
        if (strlen($encoded) > 1024 || str_contains($encoded, "\r") || str_contains($encoded, "\n")) {
            throw new ImapProtocolException;
        }

        return '"'.addcslashes($encoded, '\\"').'"';
    }

    /** @return list<string> */
    private function execute(string $command, float $timeout, int $maxResponses = self::MAX_RESPONSE_LINES, int $maxBytes = 4_194_304): array
    {
        $tag = $this->nextTag();
        $this->socket->write("{$tag} {$command}\r\n");

        return $this->readResponses($tag, $timeout, $maxResponses, $maxBytes);
    }

    /** @return list<string> */
    private function readResponses(string $tag, float $timeout, int $maxResponses, int $maxBytes): array
    {
        $responses = [];
        $totalBytes = 0;
        for ($count = 0; $count < $maxResponses; $count++) {
            $record = $this->readRecord($timeout, $maxBytes);
            $totalBytes += strlen($record);
            if ($totalBytes > $maxBytes) {
                throw new ImapProtocolException;
            }
            if (str_starts_with($record, $tag.' ')) {
                if (preg_match('/^'.preg_quote($tag, '/').' OK(?: |\r\n)/i', $record)) {
                    $this->lastCompletion = $record;

                    return $responses;
                }
                $this->failCompletion($record, $tag);
            }
            if (! str_starts_with($record, '* ') || preg_match('/^\* BYE(?: |\r\n)/i', $record)) {
                throw new ImapProtocolException;
            }
            $responses[] = $record;
        }
        throw new ImapProtocolException;
    }

    private function failCompletion(string $line, string $tag): never
    {
        if (preg_match('/^'.preg_quote($tag, '/').' NO(?: |\r\n)/i', $line)) {
            throw new ImapCommandRejectedException;
        }

        throw new ImapProtocolException;
    }

    private function readRecord(float $timeout, int $maxBytes): string
    {
        $record = $this->socket->readLine($timeout);
        while (preg_match('/\{([0-9]+)\}\r\n$/', $record, $matches)) {
            $length = (int) $matches[1];
            if ($length > min(self::MAX_MESSAGE_BYTES, $maxBytes - 65_536) || strlen($record) + $length > $maxBytes) {
                throw new ImapProtocolException;
            }
            $record .= $this->socket->readBytes($length, $timeout);
            $record .= $this->socket->readLine($timeout);
        }

        return $record;
    }

    private function readGreeting(float $timeout): void
    {
        $line = $this->socket->readLine($timeout);
        if (! preg_match('/^\* OK(?: |\r\n)/i', $line)) {
            throw new ImapProtocolException;
        }
    }

    /** @return list<string> */
    private function capability(float $timeout): array
    {
        $untagged = $this->command('CAPABILITY', $timeout, captureUntagged: true);

        foreach ($untagged as $line) {
            if (stripos($line, '* CAPABILITY ') === 0) {
                $capabilities = preg_split('/\s+/', trim(substr($line, strlen('* CAPABILITY '))));

                return $capabilities === false ? [] : $capabilities;
            }
        }

        return [];
    }

    private function login(string $username, #[\SensitiveParameter] string $password, float $timeout): void
    {
        $tag = $this->nextTag();
        $this->socket->write(sprintf("%s LOGIN {%d}\r\n", $tag, strlen($username)));
        $this->expectContinuation($tag, $timeout);
        $this->socket->write($username);
        $this->socket->write(sprintf(" {%d}\r\n", strlen($password)));
        $this->expectContinuation($tag, $timeout);
        $this->socket->write($password);
        $this->socket->write("\r\n");
        $this->readTagged($tag, $timeout, ImapAuthenticationFailedException::class);
    }

    private function authenticatePlain(#[\SensitiveParameter] ImapConnectionSettings $settings): void
    {
        $tag = $this->nextTag();
        $this->socket->write("{$tag} AUTHENTICATE PLAIN\r\n");
        $this->expectContinuation($tag, $settings->readTimeoutSeconds);
        $this->socket->write(base64_encode("\0{$settings->username}\0{$settings->password}")."\r\n");
        $this->readTagged($tag, $settings->readTimeoutSeconds, ImapAuthenticationFailedException::class);
    }

    /**
     * SASL XOAUTH2 as Google and Microsoft define it. A rejected token gets a continuation carrying an error;
     * it is answered with an empty line, after which the server sends the tagged NO.
     */
    private function authenticateXOAuth2(#[\SensitiveParameter] ImapConnectionSettings $settings, bool $initialResponseAllowed): void
    {
        $tag = $this->nextTag();
        $response = base64_encode("user={$settings->username}\x01auth=Bearer {$settings->accessToken}\x01\x01");
        if ($initialResponseAllowed) {
            $this->socket->write("{$tag} AUTHENTICATE XOAUTH2 {$response}\r\n");
        } else {
            $this->socket->write("{$tag} AUTHENTICATE XOAUTH2\r\n");
            $this->expectContinuation($tag, $settings->readTimeoutSeconds);
            $this->socket->write($response."\r\n");
        }

        $answeredError = false;
        for ($lines = 0; $lines < self::MAX_RESPONSE_LINES; $lines++) {
            $line = $this->socket->readLine($settings->readTimeoutSeconds);
            if (str_starts_with($line, '+') && ! $answeredError) {
                $this->socket->write("\r\n");
                $answeredError = true;

                continue;
            }
            if (str_starts_with($line, $tag.' ')) {
                $status = strtoupper(explode(' ', trim(substr($line, strlen($tag) + 1)), 2)[0]);
                if ($status === 'OK') {
                    return;
                }
                if ($status === 'NO') {
                    throw new ImapAuthenticationFailedException;
                }

                throw new ImapProtocolException;
            }
            if (! str_starts_with($line, '* ') || preg_match('/^\* BYE(?: |\r\n)/i', $line)) {
                throw new ImapProtocolException;
            }
        }
        throw new ImapProtocolException;
    }

    private function logout(float $timeout): void
    {
        $this->command('LOGOUT', $timeout);
    }

    /** @return list<string> */
    private function command(string $command, float $timeout, bool $captureUntagged = false): array
    {
        $tag = $this->nextTag();
        $this->socket->write(sprintf("%s %s\r\n", $tag, $command));

        return $this->readTagged($tag, $timeout, ImapProtocolException::class, captureUntagged: $captureUntagged, allowBye: $command === 'LOGOUT');
    }

    private function expectContinuation(string $tag, float $timeout): void
    {
        for ($lines = 0; $lines < self::MAX_RESPONSE_LINES; $lines++) {
            $line = $this->socket->readLine($timeout);
            if (preg_match('/^\+(?: |\r\n)/', $line)) {
                return;
            }
            if (preg_match('/^'.preg_quote($tag, '/').' NO(?: |\r\n)/i', $line)) {
                throw new ImapAuthenticationFailedException;
            }
            if (! str_starts_with($line, '* ') || preg_match('/^\* BYE(?: |\r\n)/i', $line)) {
                throw new ImapProtocolException;
            }
        }
        throw new ImapProtocolException;
    }

    /**
     * @param  class-string<ImapConnectionException>  $failureExceptionClass
     * @return list<string>
     */
    private function readTagged(string $tag, float $timeout, string $failureExceptionClass, bool $captureUntagged = false, bool $allowBye = false): array
    {
        $untagged = [];
        $prefix = $tag.' ';

        for ($lines = 0; $lines < self::MAX_RESPONSE_LINES; $lines++) {
            $line = $this->socket->readLine($timeout);

            if (str_starts_with($line, $prefix)) {
                $status = strtoupper(explode(' ', trim(substr($line, strlen($prefix))), 2)[0]);

                if ($status === 'OK') {
                    return $untagged;
                }

                if ($status === 'NO') {
                    throw new $failureExceptionClass;
                }

                throw new ImapProtocolException;
            }

            if (str_starts_with($line, '* ')) {
                if (! $allowBye && preg_match('/^\* BYE(?: |\r\n)/i', $line)) {
                    throw new ImapProtocolException;
                }
                if ($captureUntagged) {
                    $untagged[] = $line;
                }

                continue;
            }

            throw new ImapProtocolException;
        }
        throw new ImapProtocolException;
    }

    private function nextTag(): string
    {
        return 'a'.++$this->tagCounter;
    }
}
