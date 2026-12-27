<?php

namespace App\Actions\Mail;

use App\Models\Mailbox;
use App\Models\MailMessage;
use Illuminate\Support\Facades\DB;

/**
 * Saves a downloaded message, with its body, recipients and attachments, as a member of a mailbox.
 * Shared by IMAP and POP3 sync; call it inside a transaction.
 */
class StoreSyncedMessage
{
    /**
     * @param  string  $providerId  Account-scoped and stable: IMAP folder, UIDVALIDITY and UID, or the POP3 unique ID.
     * @param  array<string, mixed>  $parsed  The output of ImapMessageParser::parse().
     * @param  string|null  $uid  The IMAP UID within the mailbox; POP3 has none.
     */
    public function handle(
        Mailbox $mailbox,
        string $providerId,
        array $parsed,
        bool $isRead,
        bool $isStarred,
        ?string $uid = null,
        ?string $uidValidity = null,
    ): MailMessage {
        $accountId = $mailbox->mail_account_id;
        $message = MailMessage::query()->updateOrCreate(
            ['mail_account_id' => $accountId, 'provider_id' => $providerId],
            [
                'subject' => $parsed['subject'],
                'from_name' => $parsed['from_name'],
                'from_email' => $parsed['from_email'],
                'message_id_header' => $parsed['message_id_header'],
                'snippet' => $parsed['snippet'],
                'received_at' => $parsed['received_at'],
                'is_read' => $isRead,
                'is_starred' => $isStarred,
            ],
        );
        DB::table('mailbox_messages')->updateOrInsert(
            ['mailbox_id' => $mailbox->id, 'mail_message_id' => $message->id],
            ['mail_account_id' => $accountId, 'uid' => $uid, 'uid_validity' => $uidValidity],
        );
        $message->body()->updateOrCreate([], [
            'text' => $parsed['text'], 'html' => $parsed['html'] ?? null, 'raw' => $parsed['raw'],
            'references' => $parsed['references'], 'notice' => $parsed['notice'],
        ]);
        $message->recipients()->delete();
        $message->recipients()->createMany($parsed['recipients']);
        $attachmentIds = [];
        foreach ($parsed['attachments'] as $attachment) {
            $cached = $message->attachments()->updateOrCreate(['provider_id' => $attachment['provider_id']], $attachment);
            $attachmentIds[] = $cached->id;
        }
        $message->attachments()->whereNotIn('id', $attachmentIds)->delete();

        return $message;
    }
}
