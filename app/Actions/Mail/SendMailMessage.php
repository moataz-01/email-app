<?php

namespace App\Actions\Mail;

use App\Contracts\SmtpMessageSender;
use App\Models\MailAccount;
use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\Imap\ImapMessageParser;
use App\Services\Mail\MailServerConnections;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class SendMailMessage
{
    public function __construct(
        private MailServerConnections $connections,
        private SmtpMessageSender $sender,
        private ImapMessageParser $parser,
    ) {}

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  list<UploadedFile>  $attachments
     * @param  list<MailAttachment>  $forwardAttachments
     * @return Email|ConnectionFailureReason The message as the SMTP server accepted it, or why it was not sent.
     */
    public function handle(MailAccount $account, array $to, array $cc, array $bcc, string $subject, string $body, array $attachments, ?MailMessage $original = null, string $mode = 'new', array $forwardAttachments = []): Email|ConnectionFailureReason
    {
        if ($original !== null && $original->mail_account_id !== $account->id) {
            return ConnectionFailureReason::Unknown;
        }
        if ($account->smtp_host === null || $account->smtp_port === null
            || $account->smtp_encryption === null || $account->smtp_username === null) {
            return ConnectionFailureReason::Unknown;
        }

        $settings = $this->connections->smtp($account);
        $message = (new Email)
            ->from(new Address($account->email, $account->name))
            ->to(...$to)
            ->subject($subject)
            ->text($body)
            ->date(now()->toDateTimeImmutable());
        // Fixed before sending, so the saved Sent copy has the same Message-ID and Date as the sent message.
        $message->getHeaders()->addIdHeader('Message-ID', $message->generateMessageId());
        if ($cc !== []) {
            $message->cc(...$cc);
        }
        if ($bcc !== []) {
            $message->bcc(...$bcc);
        }
        if ($original !== null && in_array($mode, ['reply', 'reply_all'], true)) {
            $parent = $this->parser->messageIds($original->message_id_header ?? '')[0] ?? null;
            if ($parent !== null) {
                $references = $this->parser->messageIds(implode(' ', array_map(
                    fn (string $id): string => '<'.$id.'>', $original->body->references ?? [],
                )));
                $references = array_values(array_unique([...array_slice($references, -99), $parent]));
                $message->getHeaders()->addIdHeader('In-Reply-To', $parent);
                $message->getHeaders()->addIdHeader('References', $references);
            }
        }
        foreach ($forwardAttachments as $attachment) {
            if ($original === null || $attachment->mail_message_id !== $original->id || $attachment->content === null) {
                return ConnectionFailureReason::Unknown;
            }
            $content = base64_decode($attachment->content, true);
            if ($content === false || strlen($content) !== $attachment->size) {
                return ConnectionFailureReason::Unknown;
            }
            $filename = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', $attachment->filename))) ?: 'Attachment', 0, 200);
            $message->attach($content, $filename, $attachment->mime_type);
        }
        foreach ($attachments as $attachment) {
            $path = $attachment->getRealPath();
            if ($path === false) {
                return ConnectionFailureReason::Unknown;
            }
            $filename = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', $attachment->getClientOriginalName()))) ?: 'Attachment', 0, 200);
            $message->attachFromPath($path, $filename, $attachment->getMimeType() ?: 'application/octet-stream');
        }

        return $this->sender->send($settings, $message) ?? $message;
    }
}
