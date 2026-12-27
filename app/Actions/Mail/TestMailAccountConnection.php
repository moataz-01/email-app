<?php

namespace App\Actions\Mail;

use App\Contracts\ImapConnectionTester;
use App\Contracts\Pop3ConnectionTester;
use App\Contracts\SmtpConnectionTester;
use App\Models\MailAccount;
use App\Services\Mail\ConnectionTesting\MailAccountConnectionTestOutcome;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;
use App\Services\Mail\MailServerConnections;

class TestMailAccountConnection
{
    public function __construct(
        private MailServerConnections $connections,
        private ImapConnectionTester $imap,
        private Pop3ConnectionTester $pop3,
        private SmtpConnectionTester $smtp,
    ) {}

    /**
     * Test the account's incoming server (IMAP or POP3) and its SMTP server, and record both results.
     */
    public function handle(MailAccount $account): MailAccountConnectionTestOutcome
    {
        $usesPop3 = $account->usesPop3();
        $incomingSettings = $usesPop3 ? $this->connections->pop3($account) : $this->connections->imap($account);
        $smtpSettings = $this->connections->smtp($account);

        $incomingResult = $incomingSettings instanceof Pop3ConnectionSettings
            ? $this->pop3->test($incomingSettings)
            : $this->imap->test($incomingSettings);
        $smtpResult = $this->smtp->test($smtpSettings);

        $account->update([
            ($usesPop3 ? 'pop3_status' : 'imap_status') => $incomingResult->successful ? 'connected' : 'failed',
            'smtp_status' => $smtpResult->successful ? 'connected' : 'failed',
            'status' => ($incomingResult->successful && $smtpResult->successful) ? 'connected' : 'connection_failed',
            'last_connection_tested_at' => now(),
        ]);

        return new MailAccountConnectionTestOutcome($incomingResult, $smtpResult, $usesPop3 ? 'POP3' : 'IMAP');
    }
}
