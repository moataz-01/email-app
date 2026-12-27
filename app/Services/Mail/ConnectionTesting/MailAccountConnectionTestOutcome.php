<?php

namespace App\Services\Mail\ConnectionTesting;

final readonly class MailAccountConnectionTestOutcome
{
    public bool $successful;

    /**
     * @param  string  $incomingProtocol  The label of the incoming server's protocol: IMAP or POP3.
     */
    public function __construct(
        public ConnectionTestResult $incoming,
        public ConnectionTestResult $smtp,
        public string $incomingProtocol = 'IMAP',
    ) {
        $this->successful = $incoming->successful && $smtp->successful;
    }
}
