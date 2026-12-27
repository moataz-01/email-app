<?php

namespace Tests\Fakes;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/**
 * Replays SMTP server replies in order and records every command, without opening a socket.
 * EsmtpTransport configures its stream through SocketStream's methods, which is final, so they are mirrored here.
 */
class ScriptedSmtpStream extends AbstractStream
{
    private bool $tls = true;

    /** @var list<string> */
    public array $commands = [];

    /** @param list<string> $replies */
    public function __construct(private array $replies) {}

    public function initialize(): void {}

    public function write(string $bytes, bool $debug = true): void
    {
        $this->commands[] = $bytes;
    }

    public function readLine(): string
    {
        return array_shift($this->replies) ?? throw new TransportException('No scripted SMTP reply is left.');
    }

    public function flush(): void {}

    public function terminate(): void {}

    public function hasPendingData(): bool
    {
        return false;
    }

    public function startTLS(): bool
    {
        return $this->tls = true;
    }

    public function setHost(string $host): static
    {
        return $this;
    }

    public function setPort(int $port): static
    {
        return $this;
    }

    public function disableTls(): static
    {
        $this->tls = false;

        return $this;
    }

    public function isTLS(): bool
    {
        return $this->tls;
    }

    protected function getReadConnectionDescription(): string
    {
        return 'scripted SMTP replies';
    }
}
