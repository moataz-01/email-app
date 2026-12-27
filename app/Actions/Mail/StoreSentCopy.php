<?php

namespace App\Actions\Mail;

use App\Jobs\AppendSentCopyJob;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Services\Mail\Imap\ImapMessageParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\MailboxListHeader;

/**
 * Keeps a copy of a message the SMTP server accepted. Google and Microsoft save sent mail themselves;
 * other IMAP accounts get it appended to their Sent folder; POP3 accounts keep it in a local Sent folder.
 */
class StoreSentCopy
{
    public function __construct(
        private ImapMessageParser $parser,
        private StoreSyncedMessage $store = new StoreSyncedMessage,
    ) {}

    /** @return string A confirmation that says where the copy went. */
    public function handle(MailAccount $account, Email $message): string
    {
        if ($account->usesOAuth()) {
            return 'Message sent.';
        }
        $raw = $this->copyOf($message);
        if ($account->usesPop3()) {
            DB::transaction(function () use ($account, $raw): void {
                $sent = Mailbox::query()->firstOrCreate(
                    ['mail_account_id' => $account->id, 'provider_id' => 'Sent'],
                    ['name' => 'Sent', 'kind' => 'sent'],
                );
                $this->store->handle($sent, 'local:'.Str::uuid(), $this->parser->parse($raw), isRead: true, isStarred: false);
            });

            return 'Message sent and saved to Sent.';
        }
        $sent = $account->mailboxes()->where('kind', 'sent')->orderBy('id')->first();
        if ($sent === null) {
            return 'Message sent. This account has no Sent folder, so Letter did not save a copy.';
        }
        AppendSentCopyJob::dispatch($sent->id, $raw);

        return "Message sent. A copy is being saved to {$sent->name}.";
    }

    /** The message as sent, with the Bcc header that sending leaves out, so the sender can see it. */
    private function copyOf(Email $message): string
    {
        $raw = $message->toString();
        $bcc = $message->getBcc();

        return $bcc === [] ? $raw : (new MailboxListHeader('Bcc', $bcc))->toString()."\r\n".$raw;
    }
}
