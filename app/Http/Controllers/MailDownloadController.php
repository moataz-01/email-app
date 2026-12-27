<?php

namespace App\Http\Controllers;

use App\Models\MailAccount;
use App\Models\MailAttachment;
use App\Models\MailMessage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MailDownloadController extends Controller
{
    public function attachment(MailAccount $account, MailMessage $message, MailAttachment $attachment): StreamedResponse
    {
        abort_unless($message->mail_account_id === $account->id && $attachment->mail_message_id === $message->id, 404);
        abort_if($attachment->content === null, 404);
        $content = base64_decode($attachment->content, true);
        abort_if($content === false, 404);

        return $this->download($content, $attachment->filename);
    }

    public function source(MailAccount $account, MailMessage $message): StreamedResponse
    {
        abort_unless($message->mail_account_id === $account->id, 404);
        $raw = $message->body?->raw;
        abort_if($raw === null, 404);
        $content = base64_decode($raw, true);
        abort_if($content === false, 404);

        return $this->download($content, 'message-'.$message->id.'.eml');
    }

    private function download(string $content, string $filename): StreamedResponse
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/', '', $filename) ?? '', ' .'), 0, 200) ?: 'Attachment';

        return response()->streamDownload(function () use ($content): void {
            echo $content;
        }, $filename, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
