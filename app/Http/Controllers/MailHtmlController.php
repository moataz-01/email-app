<?php

namespace App\Http\Controllers;

use App\Models\MailAccount;
use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Services\Mail\Html\MailHtmlRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MailHtmlController extends Controller
{
    /** The formatted view of a message, for the sandboxed frame in the reading pane only. */
    public function show(Request $request, MailAccount $account, MailMessage $message, MailHtmlRenderer $renderer): Response
    {
        abort_unless($message->mail_account_id === $account->id, 404);
        $html = $message->body()->value('html');
        abort_if(! is_string($html), 404);
        $showRemoteImages = $request->boolean('remote_images');

        return response($renderer->render($html, $this->inlineImages($message), $showRemoteImages), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => MailHtmlRenderer::contentSecurityPolicy($showRemoteImages),
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, array{mime_type: string, content: string}> */
    private function inlineImages(MailMessage $message): array
    {
        $images = [];
        $totalBytes = 0;
        $attachments = $message->attachments()->whereNotNull('content_id')->whereNotNull('content')
            ->whereIn('mime_type', MailHtmlRenderer::INLINE_IMAGE_TYPES)->orderBy('id')
            ->get(['id', 'content_id', 'mime_type', 'size', 'content']);
        foreach ($attachments as $attachment) {
            /** @var MailAttachment $attachment */
            $totalBytes += $attachment->size;
            if ($totalBytes > MailHtmlRenderer::MAX_INLINE_IMAGE_BYTES) {
                break;
            }
            $contentId = trim((string) $attachment->content_id, " \t<>");
            $images[$contentId] ??= ['mime_type' => $attachment->mime_type, 'content' => (string) $attachment->content];
        }

        return $images;
    }
}
