<?php

namespace Tests\Fakes;

use App\Contracts\MailServerProbe;
use Closure;

class FakeMailServerProbe implements MailServerProbe
{
    /** @var list<string> */
    public array $tried = [];

    /**
     * @param  list<string>  $answering  Servers that answer, such as "imap mail.example.test:993 tls".
     * @param  Closure(): void|null  $onProbe  Runs for every server tried, for example to let time pass.
     */
    public function __construct(private array $answering = [], private ?Closure $onProbe = null) {}

    public function answers(string $protocol, string $host, int $port, string $encryption): bool
    {
        $server = "{$protocol} {$host}:{$port} {$encryption}";
        $this->tried[] = $server;
        if ($this->onProbe !== null) {
            ($this->onProbe)();
        }

        return in_array($server, $this->answering, true);
    }
}
