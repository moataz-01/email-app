<?php

use App\Services\Mail\Imap\ImapMessageParser;

test('multipart mail yields escaped plain text and attachment metadata', function () {
    $raw = "From: =?UTF-8?B?QWxpY2U=?= <alice@example.test>\r\n"
        ."To: Bob <bob@example.test>\r\n"
        ."Subject: =?UTF-8?B?SGVsbG8=?=\r\n"
        ."Date: Sun, 27 Sep 2026 10:00:00 +0000\r\n"
        ."Content-Type: multipart/mixed; boundary=\"parts\"\r\n\r\n"
        ."--parts\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nHello <script>alert(1)</script>\r\n"
        ."--parts\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=\"note.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('pdf')."\r\n"
        ."--parts--\r\n";
    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['subject'])->toBe('Hello')
        ->and($parsed['from_email'])->toBe('alice@example.test')
        ->and($parsed['text'])->toContain('Hello <script>alert(1)</script>')
        ->and($parsed['recipients'])->toBe([['kind' => 'to', 'name' => 'Bob', 'email' => 'bob@example.test']])
        ->and($parsed['attachments'][0]['filename'])->toBe('note.pdf')
        ->and($parsed['attachments'][0]['size'])->toBe(3);
});

test('HTML-only messages produce readable UTF-8 text without active or remote content', function () {
    $html = '<html><head><style>hidden css</style></head><body><p>Bonjour café &amp; مرحبا</p><script>stealSecrets()</script><img src="https://tracker.test/pixel"><iframe src="file:///secret">hidden iframe</iframe><p>Second<br>line</p></body></html>';
    $raw = "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode($html);

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toContain('Bonjour café & مرحبا', 'Second', 'line')->not->toContain('stealSecrets', 'hidden css', 'hidden iframe', 'tracker.test', '<p>');
    expect(base64_decode($parsed['raw']))->toBe($raw);
});

test('nested alternatives prefer plain text and preserve unnamed inline and binary files', function () {
    $raw = "Content-Type: multipart/mixed; boundary=outer\r\n\r\n"
        ."--outer\r\nContent-Type: multipart/alternative; boundary=alt\r\n\r\n"
        ."--alt\r\nContent-Type: text/html\r\n\r\n<p>HTML alternative</p>\r\n"
        ."--alt\r\nContent-Type: text/plain\r\n\r\nPreferred plain text\r\n--alt--\r\n"
        ."--outer\r\nContent-Type: image/png\r\nContent-Disposition: inline\r\nContent-ID: <logo>\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode("\x00\xFFPNG")."\r\n"
        ."--outer\r\nContent-Type: application/x-custom\r\n\r\nBinary data\r\n--outer--\r\n";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBe('Preferred plain text');
    expect($parsed['attachments'])->toHaveCount(2);
    expect($parsed['attachments'][0]['content_id'])->toBe('<logo>');
    expect(base64_decode($parsed['attachments'][0]['content']))->toBe("\x00\xFFPNG");
    expect($parsed['attachments'][1]['mime_type'])->toBe('application/x-custom');
});

test('MIME boundaries must occupy complete lines and the last unclosed part is retained', function () {
    $raw = "Content-Type: multipart/mixed; boundary=part\r\n\r\nPreamble\r\n--part \t\r\nContent-Type: text/plain\r\n\r\nText with --part inside\r\n--part-suffix\r\nStill the body";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBe("Text with --part inside\r\n--part-suffix\r\nStill the body");
});

test('international text is decoded from its declared charset and transfer encoding', function (string $charset, string $encoding, string $body, string $expected) {
    $raw = "Content-Type: text/plain; charset={$charset}\r\nContent-Transfer-Encoding: {$encoding}\r\n\r\n{$body}";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBe($expected);
})->with([
    'Latin-1 quoted printable' => ['ISO-8859-1', 'quoted-printable', 'caf=E9', 'café'],
    'UTF-8 base64' => ['UTF-8', 'base64', '2YXYsdit2KjYpw==', 'مرحبا'],
    'unknown charset fallback' => ['made-up', '8bit', 'Hello', 'Hello'],
    'zero body survives base64 decoding' => ['UTF-8', 'base64', 'MA==', '0'],
]);

test('extended and continued MIME filenames decode and cannot contain directory paths', function (string $parameter, string $expected) {
    $raw = "Content-Type: application/octet-stream\r\nContent-Disposition: attachment; {$parameter}\r\n\r\ndata";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['attachments'][0]['filename'])->toBe($expected);
    expect(base64_decode($parsed['attachments'][0]['content']))->toBe('data');
})->with([
    'extended overrides fallback' => ["filename=legacy.txt; filename*=UTF-8''caf%C3%A9.txt", 'café.txt'],
    'continued and out of order' => ["filename*1*=report.pdf; filename*0*=UTF-8''caf%C3%A9%20", 'café report.pdf'],
    'mixed continuation' => ["filename*0*=UTF-8''caf%C3%A9; filename*1=.txt", 'café.txt'],
    'encoded word' => ['filename="=?UTF-8?B?Y2Fmw6kudHh0?="', 'café.txt'],
    'path traversal' => ['filename="../../secret.txt"', 'secret.txt'],
]);

test('quoted names address groups comments and Reply-To remain intact', function () {
    $raw = "From: \"Doe, Alice\" (team) <alice@example.test>\r\n"
        ."To: Team: \"Doe, Bob\" <bob@example.test>, carol@example.test;\r\n"
        ."Reply-To: Support <support@example.test>\r\nSubject: =?UTF-8?Q?caf=C3=A9?=\r\n\r\nHello";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['from_name'])->toBe('Doe, Alice');
    expect($parsed['subject'])->toBe('café');
    expect($parsed['recipients'])->toBe([
        ['kind' => 'to', 'name' => 'Doe, Bob', 'email' => 'bob@example.test'],
        ['kind' => 'to', 'name' => null, 'email' => 'carol@example.test'],
        ['kind' => 'reply_to', 'name' => 'Support', 'email' => 'support@example.test'],
    ]);
});

test('calendar messages attached emails reports and encrypted content are preserved as files', function (string $mimeType, string $filename) {
    $body = "Some content\r\n\x00\xFF";
    $raw = "Content-Type: {$mimeType}\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode($body);

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBeNull();
    expect($parsed['attachments'][0]['filename'])->toBe($filename);
    expect(base64_decode($parsed['attachments'][0]['content']))->toBe($body);
    expect(base64_decode($parsed['raw']))->toBe($raw);
})->with([
    'calendar invitation' => ['text/calendar', 'Invitation.ics'],
    'attached RFC822 email' => ['message/rfc822', 'Attached message.eml'],
    'international attached email' => ['message/global', 'Attached message.eml'],
    'delivery status' => ['message/delivery-status', 'Attachment'],
    'S/MIME' => ['application/pkcs7-mime', 'Encrypted message.p7m'],
]);

test('signed mail keeps its readable body and detached signature', function () {
    $raw = "Content-Type: multipart/signed; boundary=signature\r\n\r\n--signature\r\nContent-Type: text/plain\r\n\r\nSigned body\r\n--signature\r\nContent-Type: application/pgp-signature\r\n\r\nSIGNATURE\r\n--signature--\r\n";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBe('Signed body');
    expect($parsed['attachments'][0]['mime_type'])->toBe('application/pgp-signature');
});

test('flowed text joins wrapped lines without removing quote or signature boundaries', function () {
    $raw = "Content-Type: text/plain; format=flowed; delsp=yes\r\n\r\nLong wrap \r\nped line\r\n> Quoted  \r\n> text\r\n-- \r\nSignature";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBe("Long wrapped line\n> Quoted text\n-- \nSignature");
});

test('deeply nested mail is readable and excessive nesting retains the original source', function (int $depth, bool $readable) {
    $raw = "Content-Type: text/plain\r\n\r\nDeep body";
    for ($index = 0; $index < $depth; $index++) {
        $raw = "Content-Type: multipart/mixed; boundary=level{$index}\r\n\r\n--level{$index}\r\n{$raw}\r\n--level{$index}--\r\n";
    }

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBe($readable ? 'Deep body' : null);
    expect(base64_decode($parsed['raw']))->toBe($raw);
    expect($parsed['notice'] !== null)->toBe(! $readable);
})->with(['eight levels' => [8, true], 'beyond limit' => [32, false]]);

test('invalid dates encodings and MIME boundaries do not discard the original message', function () {
    $raw = "Date: invalid-date\r\nContent-Type: multipart/mixed; boundary=absent\r\nContent-Transfer-Encoding: base64\r\n\r\n%%%broken%%%";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['notice'])->toContain('invalid transfer encoding', 'invalid boundary');
    expect(base64_decode($parsed['raw']))->toBe($raw);
    expect(base64_decode($parsed['attachments'][0]['content']))->toBe('%%%broken%%%');
});

test('valid references are retained and malformed message identifiers are excluded', function () {
    $raw = "Message-ID: <current@example.test>\r\nReferences: <root@example.test>\r\n\t<parent@example.test> <invalid id>\r\n\r\nBody";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['message_id_header'])->toBe('<current@example.test>');
    expect($parsed['references'])->toBe(['root@example.test', 'parent@example.test']);
});

test('alternatives keep the HTML part next to the preferred plain text', function () {
    $raw = "Content-Type: multipart/mixed; boundary=outer\r\n\r\n"
        ."--outer\r\nContent-Type: multipart/alternative; boundary=alt\r\n\r\n"
        ."--alt\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nPlain version\r\n"
        ."--alt\r\nContent-Type: multipart/related; boundary=rel\r\n\r\n"
        ."--rel\r\nContent-Type: text/html; charset=ISO-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>Caf=E9 <img src=3D\"cid:logo\"></p>\r\n"
        ."--rel\r\nContent-Type: image/png\r\nContent-ID: <logo>\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('png')."\r\n--rel--\r\n"
        ."--alt--\r\n--outer--\r\n";

    $parsed = (new ImapMessageParser)->parse($raw);

    expect($parsed['text'])->toBe('Plain version')
        ->and($parsed['html'])->toBe('<p>Café <img src="cid:logo"></p>')
        ->and($parsed['attachments'][0]['content_id'])->toBe('<logo>');
});

test('plain-text messages have no HTML', function () {
    $parsed = (new ImapMessageParser)->parse("Content-Type: text/plain\r\n\r\nJust text\r\n");

    expect($parsed['html'])->toBeNull();
});
