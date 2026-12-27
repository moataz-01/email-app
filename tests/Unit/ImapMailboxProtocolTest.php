<?php

use App\Services\Mail\ConnectionTesting\ImapConnectionSettings;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use App\Services\Mail\Imap\RawImapClient;
use Tests\Fakes\ScriptedImapSocket;

test('authenticated IMAP session discovers folders and fetches a literal message', function () {
    $raw = "From: Alice <alice@example.test>\r\nSubject: Hello\r\n\r\nBody";
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n",
        "* LIST (\\Noselect) \"/\" \"Parent\"\r\n",
        "a3 OK list\r\n",
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 2] next\r\n", "a4 OK examine\r\n",
        "* SEARCH 1\r\n", "a5 OK search\r\n",
        '* 1 FETCH (UID 1 FLAGS (\\Seen) RFC822.SIZE '.strlen($raw).' BODY[] {'.strlen($raw)."}\r\n",
        $raw, ")\r\n", "a6 OK fetch\r\n",
    ]);
    $client = new RawImapClient($socket);
    $client->open(new ImapConnectionSettings('imap.example.test', 993, 'tls', 'alice', 'secret'));
    expect($client->listMailboxes(5))->toBe([['name' => 'INBOX', 'kind' => 'inbox']]);
    expect($client->examine('INBOX', 5))->toBe(['uid_validity' => '7', 'uid_next' => '2']);
    expect($client->searchUids(1, 1, 5))->toBe(['1']);
    expect($client->fetchMessage('1', 5))->toBe(['raw' => $raw, 'flags' => ['\\Seen'], 'size' => strlen($raw)]);
    $client->close();
    expect($socket->closed)->toBeTrue();
});

test('folder discovery accepts unquoted IMAP mailbox names', function () {
    $socket = new ScriptedImapSocket([
        "* LIST (\\HasNoChildren) \"/\" INBOX\r\n",
        "* LIST (\\HasNoChildren) \"/\" Projects]2026\r\n",
        "a1 OK list\r\n",
    ]);

    $mailboxes = (new RawImapClient($socket))->listMailboxes(5);

    expect($mailboxes)->toBe([
        ['name' => 'INBOX', 'kind' => 'inbox'],
        ['name' => 'Projects]2026', 'kind' => 'custom'],
    ]);
});

test('IMAP fetch accepts messages above the previous two MB limit', function () {
    $raw = "Subject: Large\r\n\r\n".str_repeat('x', 3 * 1024 * 1024);
    $socket = new ScriptedImapSocket([
        '* 1 FETCH (UID 1 FLAGS () RFC822.SIZE '.strlen($raw).' BODY[] {'.strlen($raw)."}\r\n",
        $raw, ")\r\n", "a1 OK fetch\r\n",
    ]);

    $message = (new RawImapClient($socket))->fetchMessage('1', 5);

    expect($message['raw'])->toBe($raw);
});

test('IMAP fetch rejects a literal above the fifty MB bound before reading it', function () {
    $socket = new ScriptedImapSocket(["* 1 FETCH (UID 1 FLAGS () RFC822.SIZE 52428801 BODY[] {52428801}\r\n"]);

    expect(fn () => (new RawImapClient($socket))->fetchMessage('1', 5))->toThrow(ImapProtocolException::class);
});
