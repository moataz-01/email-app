<?php

namespace App\Services\Mail\Html;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Turns a message's untrusted HTML into a standalone document for the sandboxed message view (ADR-003).
 * The sanitizer removes scripts, forms, frames and unsafe links. The Content-Security-Policy from
 * contentSecurityPolicy() is the second barrier, and the one that blocks remote loads the sanitizer
 * cannot see, such as images in inline CSS.
 */
class MailHtmlRenderer
{
    /** Image types shown inline from a message's own attachments. */
    public const INLINE_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'];

    /** Inline images beyond this many bytes in total stay attachments. */
    public const MAX_INLINE_IMAGE_BYTES = 10_485_760;

    private const DOCUMENT_STYLE = ':root{color-scheme:light}'
        .'body{margin:0;padding:4px 2px;font:14px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif;color:#1f2937;background:#fff;overflow-wrap:anywhere}'
        .'img{max-width:100%;height:auto}table{max-width:100%}a{color:#0f766e}';

    public static function contentSecurityPolicy(bool $showRemoteImages): string
    {
        $images = $showRemoteImages ? 'data: https: http:' : 'data:';

        return "default-src 'none'; img-src {$images}; style-src 'unsafe-inline'; font-src data:; "
            ."base-uri 'none'; form-action 'none'; frame-ancestors 'self'; sandbox allow-same-origin";
    }

    /**
     * @param  array<string, array{mime_type: string, content: string}>  $inlineImages  Base64 image content keyed by Content-ID, without angle brackets.
     */
    public function render(string $html, array $inlineImages, bool $showRemoteImages): string
    {
        $config = (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowAttribute('style', '*')
            ->allowAttribute('bgcolor', '*')
            ->allowAttribute('background', '*')
            ->allowAttribute('border', '*')
            ->allowAttribute('color', '*')
            ->dropElement('title')
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes($showRemoteImages ? ['data', 'https', 'http'] : ['data'])
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withMaxInputLength(-1);
        $body = (new HtmlSanitizer($config))->sanitize($this->embedInlineImages($html, $inlineImages));

        // The optional </body></html> end tags are left out: NativePHP adds its own script to every response
        // that contains "</html>", and no script belongs in this document.
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="referrer" content="no-referrer">'
            .'<style>'.self::DOCUMENT_STYLE.'</style></head><body>'.$body;
    }

    /**
     * Whether the message asks for images or backgrounds from the internet. This only decides whether
     * Letter offers to show them; the Content-Security-Policy blocks them either way until the user does.
     */
    public function hasRemoteContent(string $html): bool
    {
        return preg_match('~(?:\b(?:src|srcset|background|poster)\s*=\s*["\']?\s*|url\(\s*["\']?\s*)(?:https?:)?//~i', $html) === 1;
    }

    /** @param array<string, array{mime_type: string, content: string}> $inlineImages */
    private function embedInlineImages(string $html, array $inlineImages): string
    {
        if ($inlineImages === []) {
            return $html;
        }

        return preg_replace_callback('/\bcid:([^\s"\'<>]+)/i', function (array $match) use ($inlineImages): string {
            $image = $inlineImages[rawurldecode($match[1])] ?? null;

            return $image === null ? $match[0] : 'data:'.$image['mime_type'].';base64,'.$image['content'];
        }, $html) ?? $html;
    }
}
