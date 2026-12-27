<?php

namespace App\Jobs;

use App\Exceptions\MailSignInRequired;
use App\Models\Mailbox;
use App\Services\Mail\Imap\Exceptions\ImapCommandRejectedException;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Saves a sent message to an IMAP account's Sent folder, retrying while the server cannot be reached. */
class AppendSentCopyJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $mailboxId, public string $rawMessage) {}

    public function handle(MailServerConnections $connections, RawImapClient $client): void
    {
        $mailbox = Mailbox::query()->with('account')->find($this->mailboxId);
        if ($mailbox === null || ! $mailbox->account->usesImap() || $mailbox->account->status === 'demo') {
            return;
        }
        try {
            $settings = $connections->imap($mailbox->account);
        } catch (MailSignInRequired) {
            return;
        }
        $client->open($settings);
        try {
            $client->append($mailbox->provider_id, $this->rawMessage, ['\\Seen'], 60.0);
        } catch (ImapCommandRejectedException $exception) {
            // The server will not take it, for example because the folder is gone; retrying cannot help.
            $this->fail($exception);

            return;
        } finally {
            $client->close();
        }
        SyncImapMailboxJob::dispatch($mailbox->id);
    }
}
