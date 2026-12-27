<?php

use App\Services\Mail\Discovery\SocketMailServerProbe;
use App\Services\Mail\Imap\Exceptions\ImapTlsHandshakeException;
use Tests\Fakes\ScriptedImapSocket;

test('a mail server is recognized by its greeting over TLS, without sending anything', function (string $protocol, string $greeting) {
    $socket = new ScriptedImapSocket([$greeting]);

    $answers = (new SocketMailServerProbe($socket))->answers($protocol, 'mail.example.test', 993, 'tls');

    expect($answers)->toBeTrue()
        ->and($socket->tlsEnabled)->toBeTrue()
        ->and($socket->written)->toBe([])
        ->and($socket->closed)->toBeTrue();
})->with([
    'IMAP' => ['imap', "* OK IMAP4rev1 ready\r\n"],
    'POP3' => ['pop3', "+OK POP3 ready\r\n"],
    'SMTP' => ['smtp', "220 mail.example.test ESMTP\r\n"],
]);

test('anything other than the expected mail server is refused', function (string $protocol, array $responses) {
    $socket = new ScriptedImapSocket($responses);

    $answers = (new SocketMailServerProbe($socket))->answers($protocol, 'mail.example.test', 993, 'tls');

    expect($answers)->toBeFalse()->and($socket->closed)->toBeTrue();
})->with([
    'IMAP server that turns connections away' => ['imap', ["* BYE Too many connections\r\n"]],
    'POP3 error' => ['pop3', ["-ERR Unavailable\r\n"]],
    'SMTP server that is unavailable' => ['smtp', ["554 No service\r\n"]],
    'web server' => ['imap', ["HTTP/1.1 400 Bad Request\r\n"]],
    'server that stays silent' => ['imap', []],
]);

test('a server without a valid certificate is refused', function () {
    $socket = new class(["* OK ready\r\n"]) extends ScriptedImapSocket
    {
        public function enableTls(float $timeoutSeconds): void
        {
            throw new ImapTlsHandshakeException;
        }
    };

    $answers = (new SocketMailServerProbe($socket))->answers('imap', 'mail.example.test', 993, 'tls');

    expect($answers)->toBeFalse()->and($socket->closed)->toBeTrue();
});

test('an SMTP submission server must switch to TLS', function () {
    $socket = new ScriptedImapSocket([
        "220-mail.example.test ESMTP\r\n", "220 Welcome\r\n",
        "250-mail.example.test\r\n", "250-SIZE 1000\r\n", "250 STARTTLS\r\n",
        "220 Ready to start TLS\r\n",
    ]);

    $answers = (new SocketMailServerProbe($socket))->answers('smtp', 'mail.example.test', 587, 'starttls');

    expect($answers)->toBeTrue()
        ->and($socket->tlsEnabled)->toBeTrue()
        ->and($socket->written)->toBe(["EHLO [127.0.0.1]\r\n", "STARTTLS\r\n"]);
});

test('an SMTP submission server without working STARTTLS is refused', function (array $responses) {
    $socket = new ScriptedImapSocket($responses);

    $answers = (new SocketMailServerProbe($socket))->answers('smtp', 'mail.example.test', 587, 'starttls');

    expect($answers)->toBeFalse()->and($socket->tlsEnabled)->toBeFalse();
})->with([
    'STARTTLS is not offered' => [["220 ready\r\n", "250-mail.example.test\r\n", "250 AUTH PLAIN\r\n", "220 Ready anyway\r\n"]],
    'STARTTLS is refused' => [["220 ready\r\n", "250 STARTTLS\r\n", "454 Not available\r\n"]],
    'EHLO is refused' => [["220 ready\r\n", "502 STARTTLS\r\n"]],
]);
