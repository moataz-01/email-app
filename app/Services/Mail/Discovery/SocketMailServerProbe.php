<?php

namespace App\Services\Mail\Discovery;

use App\Contracts\ImapSocket;
use App\Contracts\MailServerProbe;
use Throwable;

/**
 * Connects to a possible mail server, checks its certificate and reads its greeting. It never signs in.
 */
class SocketMailServerProbe implements MailServerProbe
{
    private const TIMEOUT_SECONDS = 3.0;

    private const GREETINGS = ['imap' => '* OK', 'pop3' => '+OK', 'smtp' => '220'];

    public function __construct(private ImapSocket $socket) {}

    public function answers(string $protocol, string $host, int $port, string $encryption): bool
    {
        try {
            $this->socket->connect($host, $port, self::TIMEOUT_SECONDS);
            if ($encryption === 'starttls') {
                return $this->switchesToTls();
            }

            $this->socket->enableTls(self::TIMEOUT_SECONDS);

            return str_starts_with($this->socket->readLine(self::TIMEOUT_SECONDS), self::GREETINGS[$protocol]);
        } catch (Throwable) {
            return false;
        } finally {
            $this->socket->close();
        }
    }

    private function switchesToTls(): bool
    {
        if ($this->smtpReply('220') === null) {
            return false;
        }

        $this->socket->write("EHLO [127.0.0.1]\r\n");
        $capabilities = $this->smtpReply('250');
        if ($capabilities === null || ! in_array('STARTTLS', $capabilities, true)) {
            return false;
        }

        $this->socket->write("STARTTLS\r\n");
        if ($this->smtpReply('220') === null) {
            return false;
        }

        $this->socket->enableTls(self::TIMEOUT_SECONDS);

        return true;
    }

    /**
     * Read a whole SMTP reply, which may span several lines.
     *
     * @phpstan-impure Every call reads the next reply from the server.
     *
     * @return list<string>|null The text of each line in upper case, or null when the reply has another code.
     */
    private function smtpReply(string $expectedCode): ?array
    {
        $lines = [];
        do {
            $line = $this->socket->readLine(self::TIMEOUT_SECONDS);
            if (! str_starts_with($line, $expectedCode)) {
                return null;
            }
            $lines[] = strtoupper(trim(substr($line, 4)));
        } while (($line[3] ?? '') === '-');

        return $lines;
    }
}
