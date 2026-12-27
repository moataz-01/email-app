<?php

use App\Services\Mail\ConnectionTesting\ImapConnectionSettings;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationFailedException;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationUnsupportedException;
use App\Services\Mail\Imap\RawImapClient;
use Tests\Fakes\ScriptedImapSocket;

function signedInImapSettings(): ImapConnectionSettings
{
    return new ImapConnectionSettings('imap.gmail.com', 993, 'tls', 'casey@gmail.com', '', accessToken: 'access-token');
}

function xoauth2InitialResponse(): string
{
    return base64_encode("user=casey@gmail.com\x01auth=Bearer access-token\x01\x01");
}

test('XOAUTH2 sends the access token inline when the server supports SASL-IR', function () {
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1 SASL-IR AUTH=XOAUTH2 AUTH=PLAIN\r\n", "a1 OK capability\r\n",
        "* CAPABILITY IMAP4rev1 UIDPLUS\r\n", "a2 OK authenticated\r\n",
    ]);

    (new RawImapClient($socket))->open(signedInImapSettings());

    expect($socket->written)->toBe(["a1 CAPABILITY\r\n", 'a2 AUTHENTICATE XOAUTH2 '.xoauth2InitialResponse()."\r\n"]);
});

test('XOAUTH2 waits for a continuation when the server lacks SASL-IR', function () {
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1 AUTH=XOAUTH2\r\n", "a1 OK capability\r\n",
        "+ \r\n", "a2 OK authenticated\r\n",
    ]);

    (new RawImapClient($socket))->open(signedInImapSettings());

    expect(array_slice($socket->written, 1))->toBe(["a2 AUTHENTICATE XOAUTH2\r\n", xoauth2InitialResponse()."\r\n"]);
});

test('a rejected access token is answered and reported as an authentication failure', function () {
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1 SASL-IR AUTH=XOAUTH2\r\n", "a1 OK capability\r\n",
        '+ '.base64_encode('{"status":"400","schemes":"Bearer","scope":"https://mail.google.com/"}')."\r\n",
        "a2 NO [AUTHENTICATIONFAILED] Invalid credentials (Failure)\r\n",
    ]);

    expect(fn () => (new RawImapClient($socket))->open(signedInImapSettings()))
        ->toThrow(ImapAuthenticationFailedException::class);
    expect($socket->written[2])->toBe("\r\n")
        ->and($socket->closed)->toBeTrue();
});

test('a server without XOAUTH2 never receives the access token', function () {
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1 AUTH=PLAIN\r\n", "a1 OK capability\r\n",
    ]);

    expect(fn () => (new RawImapClient($socket))->open(signedInImapSettings()))
        ->toThrow(ImapAuthenticationUnsupportedException::class);
    expect($socket->written)->toBe(["a1 CAPABILITY\r\n"]);
});

test('password accounts still use PLAIN even when XOAUTH2 is offered', function () {
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1 SASL-IR AUTH=XOAUTH2 AUTH=PLAIN\r\n", "a1 OK capability\r\n",
        "+ \r\n", "a2 OK authenticated\r\n",
    ]);

    (new RawImapClient($socket))->open(new ImapConnectionSettings('imap.example.test', 993, 'tls', 'casey', 'password'));

    expect($socket->written[1])->toBe("a2 AUTHENTICATE PLAIN\r\n");
});
