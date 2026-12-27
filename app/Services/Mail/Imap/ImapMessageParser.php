<?php

namespace App\Services\Mail\Imap;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMNode;
use DOMXPath;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * @phpstan-type ParsedAttachment array{provider_id: string, filename: string, mime_type: string, size: int, content_id: ?string, content: string}
 * @phpstan-type PartText array{plain: ?string, html: ?string, markup: ?string}
 */
class ImapMessageParser
{
    /** The largest HTML part kept for the formatted view; larger messages show their text. */
    private const MAX_HTML_BYTES = 5_242_880;

    /**
     * `text` is what the plain view shows. `html` is the message's untrusted HTML part, kept for the sanitized
     * formatted view and never displayed as is.
     *
     * @return array{subject: string, from_name: ?string, from_email: ?string, message_id_header: ?string, received_at: CarbonImmutable, snippet: string, text: ?string, html: ?string, raw: string, references: list<string>, notice: ?string, recipients: list<array{kind: string, name: ?string, email: string}>, attachments: list<ParsedAttachment>}
     */
    public function parse(string $raw): array
    {
        [$headerBlock, $body] = $this->splitPart($raw);
        $headers = $this->headers($headerBlock);
        $attachments = [];
        $partCount = 0;
        $notices = [];
        $parts = $this->visitPart($headers, $body, $attachments, $partCount, 0, $notices);
        $text = $parts['plain'] ?? $parts['html'];
        if ($text !== null && mb_strlen($text) > 1_000_000) {
            $text = mb_substr($text, 0, 1_000_000);
            $notices[] = 'The displayed body is shortened. Download the original message for the complete content.';
        }
        $html = $parts['markup'];
        if ($html !== null && strlen($html) > self::MAX_HTML_BYTES) {
            $html = null;
            $notices[] = 'The formatted version of this message is too large to display, so it is shown as text.';
        }
        [$fromName, $fromEmail] = $this->firstAddress($headers['from'] ?? '');
        $recipients = [];
        foreach (['to', 'cc', 'bcc', 'reply_to'] as $kind) {
            foreach ($this->addresses($headers[str_replace('_', '-', $kind)] ?? '') as [$name, $email]) {
                $recipients[] = ['kind' => $kind, 'name' => $name, 'email' => $email];
            }
        }
        try {
            $receivedAt = isset($headers['date']) ? CarbonImmutable::parse($headers['date']) : CarbonImmutable::now();
        } catch (Throwable) {
            $receivedAt = CarbonImmutable::now();
        }

        return [
            'subject' => mb_substr($this->decodeHeader($headers['subject'] ?? ''), 0, 255),
            'from_name' => $fromName,
            'from_email' => $fromEmail,
            'message_id_header' => isset($this->messageIds($headers['message-id'] ?? '')[0])
                ? '<'.$this->messageIds($headers['message-id'])[0].'>' : null,
            'received_at' => $receivedAt,
            'snippet' => mb_substr(preg_replace('/\s+/u', ' ', trim($text ?? '')) ?? '', 0, 500),
            'text' => $text,
            'html' => $html,
            'raw' => base64_encode($raw),
            'references' => $this->messageIds($headers['references'] ?? $headers['in-reply-to'] ?? ''),
            'notice' => $notices === [] ? null : implode(' ', array_unique($notices)),
            'recipients' => $recipients,
            'attachments' => $attachments,
        ];
    }

    /** @return list<string> */
    public function messageIds(string $value): array
    {
        preg_match_all('/<([^<>\s\x00-\x1F\x7F]+@[^<>\s\x00-\x1F\x7F]+)>/', $value, $matches);
        $ids = [];
        foreach ($matches[1] as $id) {
            try {
                new Address($id);
                $ids[] = $id;
            } catch (Throwable) {
                continue;
            }
        }

        return array_values(array_unique(array_slice($ids, -100)));
    }

    /** @return array{string, string} */
    private function splitPart(string $raw): array
    {
        if (str_starts_with($raw, "\r\n")) {
            return ['', substr($raw, 2)];
        }
        if (str_starts_with($raw, "\n")) {
            return ['', substr($raw, 1)];
        }
        if (preg_match('/\r?\n\r?\n/', $raw, $match, PREG_OFFSET_CAPTURE)) {
            $position = $match[0][1];

            return [substr($raw, 0, $position), substr($raw, $position + strlen($match[0][0]))];
        }

        return [$raw, ''];
    }

    /** @return array<string, string> */
    private function headers(string $raw): array
    {
        $headers = [];
        $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $raw) ?? $raw;
        foreach (preg_split("/\r?\n/", $unfolded) ?: [] as $line) {
            if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/s', $line, $matches)) {
                $key = strtolower($matches[1]);
                $headers[$key] = isset($headers[$key]) ? $headers[$key].', '.$matches[2] : $matches[2];
            }
        }

        return $headers;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<ParsedAttachment>  $attachments
     * @param  list<string>  $notices
     * @return PartText
     */
    private function visitPart(array $headers, string $body, array &$attachments, int &$partCount, int $depth, array &$notices): array
    {
        $empty = ['plain' => null, 'html' => null, 'markup' => null];
        if ($depth > 30 || ++$partCount > 500) {
            $notices[] = 'Some MIME parts exceed the display limit. Download the original message to retain every part.';

            return $empty;
        }
        $contentType = $headers['content-type'] ?? 'text/plain';
        $mimeType = strtolower(trim(explode(';', $contentType, 2)[0]));
        if (! preg_match('~^[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+$~', $mimeType)) {
            $mimeType = 'application/octet-stream';
        }
        $disposition = $headers['content-disposition'] ?? '';
        $filename = $this->parameter($disposition, 'filename') ?? $this->parameter($contentType, 'name');
        $isAttachment = $filename !== null || strtolower(trim(explode(';', $disposition, 2)[0])) === 'attachment';
        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
        $decoded = match ($encoding) {
            'base64' => base64_decode(preg_replace('/\s+/', '', $body) ?? '', true),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
        if ($decoded === false) {
            $notices[] = 'A part has invalid transfer encoding. Download the original message to recover its source.';
            $decoded = $body;
        }
        if (str_starts_with($mimeType, 'multipart/') && ! $isAttachment) {
            if ($mimeType === 'multipart/encrypted') {
                $notices[] = 'This message is encrypted. Download the original message to decrypt it in a compatible client.';
            }
            $boundary = $this->parameter($contentType, 'boundary');
            if ($boundary !== null && $boundary !== '' && strlen($boundary) <= 200) {
                $children = [];
                foreach ($this->multipartParts($decoded, $boundary) as $part) {
                    [$partHeaders, $partBody] = $this->splitPart($part);
                    $childHeaders = $this->headers($partHeaders);
                    if ($mimeType === 'multipart/digest' && ! isset($childHeaders['content-type'])) {
                        $childHeaders['content-type'] = 'message/rfc822';
                    }
                    $children[] = $this->visitPart($childHeaders, $partBody, $attachments, $partCount, $depth + 1, $notices);
                }
                if ($children !== []) {
                    $markups = array_values(array_filter(
                        array_column($children, 'markup'),
                        fn (?string $markup): bool => $markup !== null && trim($markup) !== '',
                    ));
                    if ($mimeType === 'multipart/alternative') {
                        // Alternatives are listed plainest first, so the last HTML part is the richest one.
                        $markup = $markups === [] ? null : $markups[array_key_last($markups)];
                        foreach (['plain', 'html'] as $kind) {
                            foreach ($children as $child) {
                                if ($child[$kind] !== null && trim($child[$kind]) !== '') {
                                    return $kind === 'plain'
                                        ? ['plain' => $child['plain'], 'html' => null, 'markup' => $markup]
                                        : ['plain' => null, 'html' => $child['html'], 'markup' => $markup];
                                }
                            }
                        }

                        return $empty;
                    }
                    $texts = [];
                    foreach ($children as $child) {
                        $value = $child['plain'] ?? $child['html'];
                        if ($value !== null && trim($value) !== '') {
                            $texts[] = $value;
                        }
                    }

                    return ['plain' => $texts === [] ? null : implode("\n\n", $texts), 'html' => null, 'markup' => $markups[0] ?? null];
                }
            }
            $notices[] = 'A multipart message has an invalid boundary. Its content is preserved in the original message.';
        }
        if (! $isAttachment && in_array($mimeType, ['text/plain', 'text/html'], true)) {
            $converted = $this->utf8($decoded, $this->parameter($contentType, 'charset') ?? 'UTF-8');
            if ($mimeType === 'text/html') {
                return ['plain' => null, 'html' => $this->htmlText($converted), 'markup' => $converted];
            }
            if (strtolower($this->parameter($contentType, 'format') ?? '') === 'flowed') {
                $converted = $this->flowedText($converted, strtolower($this->parameter($contentType, 'delsp') ?? '') === 'yes');
            }

            return ['plain' => $converted, 'html' => null, 'markup' => null];
        }
        $fallbackName = match ($mimeType) {
            'message/rfc822', 'message/global' => 'Attached message.eml',
            'text/calendar' => 'Invitation.ics',
            'application/pkcs7-mime', 'application/x-pkcs7-mime' => 'Encrypted message.p7m',
            default => 'Attachment',
        };
        if (in_array($mimeType, ['application/pkcs7-mime', 'application/x-pkcs7-mime'], true)) {
            $notices[] = 'This message contains S/MIME content. Download the original message to open it in a compatible client.';
        }
        $attachments[] = [
            'provider_id' => (string) $partCount,
            'filename' => $this->filename($filename ?? $fallbackName),
            'mime_type' => $mimeType,
            'size' => strlen($decoded),
            'content_id' => isset($headers['content-id']) ? mb_substr(trim($headers['content-id']), 0, 255) : null,
            'content' => base64_encode($decoded),
        ];

        return $empty;
    }

    /** @return list<string> */
    private function multipartParts(string $body, string $boundary): array
    {
        preg_match_all('/(?:^|\r?\n)--'.preg_quote($boundary, '/')."(--)?[ \t]*(?:\r?\n|$)/", $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $parts = [];
        foreach ($matches as $index => $match) {
            if (($match[1][0] ?? '') === '--') {
                break;
            }
            $start = $match[0][1] + strlen($match[0][0]);
            $end = $matches[$index + 1][0][1] ?? strlen($body);
            $parts[] = substr($body, $start, $end - $start);
        }

        return $parts;
    }

    private function parameter(string $header, string $name): ?string
    {
        preg_match_all('/(?:^|;)\s*([a-z0-9_-]+(?:\*\d+\*?|\*)?)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^;]*)/i', $header, $matches, PREG_SET_ORDER);
        $parameters = [];
        foreach ($matches as $match) {
            $value = trim($match[2]);
            if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
                $value = preg_replace('/\\\\(.)/s', '$1', substr($value, 1, -1)) ?? '';
            }
            $parameters[strtolower($match[1])] = $value;
        }
        if (isset($parameters[$name.'*'])) {
            return $this->extendedParameter($parameters[$name.'*']);
        }
        if (isset($parameters[$name.'*0']) || isset($parameters[$name.'*0*'])) {
            $value = '';
            $charset = 'UTF-8';
            for ($index = 0; $index < 100; $index++) {
                $encoded = isset($parameters[$name.'*'.$index.'*']);
                $segment = $parameters[$name.'*'.$index.'*'] ?? $parameters[$name.'*'.$index] ?? null;
                if ($segment === null) {
                    break;
                }
                if ($index === 0 && $encoded && preg_match("/^([^']*)'[^']*'(.*)$/s", $segment, $match)) {
                    $charset = $match[1] ?: 'UTF-8';
                    $segment = $match[2];
                }
                $value .= $encoded ? rawurldecode($segment) : $segment;
            }

            return $this->utf8($value, $charset);
        }

        return $parameters[$name] ?? null;
    }

    private function extendedParameter(string $value): string
    {
        if (preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $matches)) {
            return $this->utf8(rawurldecode($matches[2]), $matches[1] ?: 'UTF-8');
        }

        return $this->utf8(rawurldecode($value), 'UTF-8');
    }

    private function utf8(string $value, string $charset): string
    {
        try {
            $converted = mb_convert_encoding($value, 'UTF-8', $charset);
        } catch (Throwable) {
            $converted = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }

        return str_replace("\0", '', $converted === false ? '' : $converted);
    }

    private function decodeHeader(string $value): string
    {
        $value = preg_replace('/(?<=\?=)[ \t\r\n]+(?==\?)/', '', $value) ?? $value;
        $decoded = preg_replace_callback('/=\?([^?]+)\?([bq])\?([^?]*)\?=/i', function (array $match): string {
            $bytes = strtolower($match[2]) === 'b'
                ? base64_decode($match[3], true) : quoted_printable_decode(str_replace('_', ' ', $match[3]));

            return $bytes === false ? $match[0] : $this->utf8($bytes, $match[1]);
        }, $value) ?? $value;

        return $this->utf8($decoded, 'UTF-8');
    }

    private function filename(string $value): string
    {
        $value = basename(str_replace('\\', '/', $this->decodeHeader($value)));
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';

        return mb_substr(trim($value, " .\t"), 0, 200) ?: 'Attachment';
    }

    private function htmlText(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $document->loadHTML('<?xml encoding="UTF-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            foreach ($xpath->query('//head|//script|//style|//iframe|//object|//embed|//svg|//math|//form|//template|//noscript') ?: [] as $node) {
                if ($node instanceof DOMNode) {
                    $node->parentNode?->removeChild($node);
                }
            }
            foreach ($xpath->query('//br|//p|//div|//tr|//li|//h1|//h2|//h3|//h4|//h5|//h6|//blockquote|//section|//hr') ?: [] as $node) {
                if ($node instanceof DOMNode) {
                    $node->parentNode?->insertBefore($document->createTextNode("\n"), $node);
                    $node->appendChild($document->createTextNode("\n"));
                }
            }
            $text = preg_replace('/[ \t]+\n/', "\n", $document->textContent) ?? '';

            return trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? '');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function flowedText(string $text, bool $deleteSpace): string
    {
        $result = [];
        $pending = '';
        $pendingDepth = 0;
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if (! preg_match('/^(>*)( ?)(.*)$/s', $line, $match)) {
                continue;
            }
            $depth = strlen($match[1]);
            $content = $match[3];
            if ($pending !== '' && ($depth !== $pendingDepth || $content === '-- ')) {
                $result[] = str_repeat('>', $pendingDepth).($pendingDepth > 0 ? ' ' : '').$pending;
                $pending = '';
            }
            $flowed = str_ends_with($content, ' ') && $content !== '-- ';
            $pending .= $flowed && $deleteSpace ? substr($content, 0, -1) : $content;
            $pendingDepth = $depth;
            if (! $flowed) {
                $result[] = str_repeat('>', $depth).($depth > 0 ? ' ' : '').$pending;
                $pending = '';
            }
        }
        if ($pending !== '') {
            $result[] = str_repeat('>', $pendingDepth).($pendingDepth > 0 ? ' ' : '').$pending;
        }

        return implode("\n", $result);
    }

    /** @return array{?string, ?string} */
    private function firstAddress(string $value): array
    {
        return $this->addresses($value)[0] ?? [null, null];
    }

    /** @return list<array{?string, string}> */
    private function addresses(string $value): array
    {
        $tokens = [];
        $token = '';
        $quoted = false;
        $escaped = false;
        $comments = 0;
        $angleDepth = 0;
        foreach (str_split($value) as $character) {
            if ($escaped) {
                $token .= $character;
                $escaped = false;

                continue;
            }
            if ($character === '\\' && ($quoted || $comments > 0)) {
                $token .= $character;
                $escaped = true;

                continue;
            }
            if ($character === '"' && $comments === 0) {
                $quoted = ! $quoted;
            }
            if (! $quoted) {
                if ($character === '(') {
                    $comments++;
                } elseif ($character === ')' && $comments > 0) {
                    $comments--;

                    continue;
                }
                if ($comments > 0) {
                    continue;
                }
                if ($character === '<') {
                    $angleDepth++;
                } elseif ($character === '>') {
                    $angleDepth = max(0, $angleDepth - 1);
                } elseif ($angleDepth === 0 && $character === ':') {
                    $token = '';

                    continue;
                } elseif ($angleDepth === 0 && in_array($character, [',', ';'], true)) {
                    $tokens[] = trim($token);
                    $token = '';

                    continue;
                }
            }
            $token .= $character;
        }
        $tokens[] = trim($token);
        $addresses = [];
        foreach ($tokens as $address) {
            $name = null;
            $email = $address;
            if (preg_match('/^(.*?)<([^<>]+)>$/s', $address, $match)) {
                $email = trim($match[2]);
                $name = trim($this->decodeHeader($match[1]), " \t\"'");
            }
            try {
                if ($email === '' || strlen($email) > 255 || preg_match('/[\x00-\x1F\x7F]/', $email)) {
                    continue;
                }
                new Address($email);
                $addresses[] = [$name ? mb_substr($name, 0, 255) : null, $email];
            } catch (Throwable) {
                continue;
            }
        }

        return $addresses;
    }
}
