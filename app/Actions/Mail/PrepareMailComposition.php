<?php

namespace App\Actions\Mail;

use App\Models\MailMessage;
use Illuminate\Database\Eloquent\Relations\Relation;

class PrepareMailComposition
{
    /** @return array<string, mixed> */
    public function handle(MailMessage $message, string $mode): array
    {
        $message->loadMissing([
            'account:id,email',
            'body:id,mail_message_id,text',
            'recipients',
            'attachments' => fn (Relation $query) => $query->select(['id', 'mail_message_id', 'filename', 'size'])
                ->selectRaw('content IS NOT NULL AS is_downloadable')->orderBy('id'),
        ]);
        $ownAddress = $message->account->email;
        $originalTo = $message->recipients->where('kind', 'to')->pluck('email')->all();
        $replyTo = $message->recipients->where('kind', 'reply_to')->pluck('email')->all();
        $to = $this->uniqueAddresses($replyTo !== [] ? $replyTo : array_filter([$message->from_email]), [$ownAddress]);
        if ($to === []) {
            $to = $this->uniqueAddresses($originalTo, [$ownAddress]);
        }
        $cc = $mode === 'reply_all'
            ? $this->uniqueAddresses([...$originalTo, ...$message->recipients->where('kind', 'cc')->pluck('email')->all()], [$ownAddress, ...$to])
            : [];
        $text = mb_substr($message->body->text ?? '[No readable body. See the original message and attachments.]', 0, 90000);
        $from = $message->from_name
            ? $message->from_name.' <'.($message->from_email ?? 'unknown').'>' : ($message->from_email ?? 'Unknown sender');
        $date = $message->received_at->toRfc2822String();
        if ($mode === 'forward') {
            $subject = preg_match('/^(?:fw|fwd):/i', $message->subject) ? $message->subject : 'Fwd: '.$message->subject;
            $body = "\n\n---------- Forwarded message ----------\nFrom: {$from}\nDate: {$date}\nSubject: {$message->subject}\nTo: ".implode(', ', $originalTo);
            $originalCc = $message->recipients->where('kind', 'cc')->pluck('email')->all();
            if ($originalCc !== []) {
                $body .= "\nCc: ".implode(', ', $originalCc);
            }
            $body .= "\n\n".$text;
        } else {
            $subject = preg_match('/^re(?:\[\d+\])?:/i', $message->subject) ? $message->subject : 'Re: '.$message->subject;
            $body = "\n\nOn {$date}, {$from} wrote:\n".implode("\n", array_map(
                fn (string $line): string => '> '.$line, preg_split('/\r?\n/', $text) ?: [],
            ));
        }
        $attachments = $mode === 'forward' ? $message->attachments->filter(fn ($attachment): bool => (bool) $attachment->getAttribute('is_downloadable')) : collect();

        return [
            'account' => (string) $message->mail_account_id,
            'mode' => $mode,
            'original_message' => $message->id,
            'to' => $mode === 'forward' ? '' : implode(', ', $to),
            'cc' => implode(', ', $cc),
            'bcc' => '',
            'subject' => mb_substr($subject, 0, 255),
            'body' => mb_substr($body, 0, 100000),
            'forward_attachments' => $attachments->pluck('id')->values()->all(),
            'cached_attachments' => $attachments->map->only(['id', 'filename', 'size'])->values()->all(),
            'attachment_notice' => $mode === 'forward' && $attachments->count() !== $message->attachments->count()
                ? 'Some original attachments are not cached and will not be forwarded.' : null,
        ];
    }

    /**
     * @param  array<array-key, string>  $addresses
     * @param  list<string>  $excluded
     * @return list<string>
     */
    private function uniqueAddresses(array $addresses, array $excluded): array
    {
        $seen = array_fill_keys(array_map(mb_strtolower(...), $excluded), true);
        $result = [];
        foreach ($addresses as $address) {
            $key = mb_strtolower($address);
            if (! isset($seen[$key])) {
                $result[] = $address;
                $seen[$key] = true;
            }
        }

        return $result;
    }
}
