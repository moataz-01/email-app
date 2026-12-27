<?php

use App\Services\Mail\Imap\Exceptions\ImapCommandRejectedException;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use App\Services\Mail\Imap\RawImapClient;
use Tests\Fakes\ScriptedImapSocket;

test('a folder opened for changes is selected read-write and flags change silently', function () {
    $socket = new ScriptedImapSocket([
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 9] next\r\n", "a1 OK [READ-WRITE] select\r\n",
        "a2 OK store\r\n",
        "a3 OK store\r\n",
    ]);
    $client = new RawImapClient($socket);

    expect($client->select('Projects/2026', 5))->toBe(['uid_validity' => '7', 'uid_next' => '9']);
    $client->storeFlags('5', true, ['\\Seen'], 5);
    $client->storeFlags('6', false, ['\\Flagged'], 5);

    expect($socket->written)->toBe([
        "a1 SELECT \"Projects/2026\"\r\n",
        "a2 UID STORE 5 +FLAGS.SILENT (\\Seen)\r\n",
        "a3 UID STORE 6 -FLAGS.SILENT (\\Flagged)\r\n",
    ]);
});

test('a move uses MOVE when the server offers it and reports the new UID', function () {
    $socket = new ScriptedImapSocket([
        "* CAPABILITY IMAP4rev1 MOVE UIDPLUS\r\n", "a1 OK capability\r\n",
        "* OK [COPYUID 9 5 42] moved\r\n", "* 3 EXPUNGE\r\n", "a2 OK move\r\n",
    ]);

    $moved = (new RawImapClient($socket))->moveMessage('5', 'Archive', 5);

    expect($moved)->toBe(['uid_validity' => '9', 'uid' => '42'])
        ->and($socket->written[1])->toBe("a2 UID MOVE 5 \"Archive\"\r\n");
});

test('without MOVE a move copies, flags the original deleted and expunges only that message', function () {
    $socket = new ScriptedImapSocket([
        "* CAPABILITY IMAP4rev1 UIDPLUS\r\n", "a1 OK capability\r\n",
        "a2 OK [COPYUID 9 5 42] copied\r\n",
        "a3 OK store\r\n",
        "* 3 EXPUNGE\r\n", "a4 OK expunge\r\n",
    ]);

    $moved = (new RawImapClient($socket))->moveMessage('5', 'Trash', 5);

    expect($moved)->toBe(['uid_validity' => '9', 'uid' => '42'])
        ->and(array_slice($socket->written, 1))->toBe([
            "a2 UID COPY 5 \"Trash\"\r\n",
            "a3 UID STORE 5 +FLAGS.SILENT (\\Deleted)\r\n",
            "a4 UID EXPUNGE 5\r\n",
        ]);
});

test('without UIDPLUS a deleted message is only flagged, so other deleted messages are never expunged', function () {
    $socket = new ScriptedImapSocket([
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "a2 OK store\r\n",
    ]);

    (new RawImapClient($socket))->deleteMessage('5', 5);

    expect(array_slice($socket->written, 1))->toBe(["a2 UID STORE 5 +FLAGS.SILENT (\\Deleted)\r\n"]);
});

test('a refused command is told apart from a broken connection', function () {
    $socket = new ScriptedImapSocket(["a1 NO [TRYCREATE] no such folder\r\n"]);

    expect(fn () => (new RawImapClient($socket))->storeFlags('5', true, ['\\Seen'], 5))
        ->toThrow(ImapCommandRejectedException::class);
});

test('a sent message is appended to a folder as a literal, marked read', function () {
    $raw = "Subject: Hello\r\n\r\nBody";
    $socket = new ScriptedImapSocket(["+ Ready\r\n", "a1 OK [APPENDUID 9 50] append\r\n"]);

    (new RawImapClient($socket))->append('Sent Items', $raw, ['\\Seen'], 5);

    expect($socket->written)->toBe([
        'a1 APPEND "Sent Items" (\\Seen) {'.strlen($raw)."}\r\n",
        $raw,
        "\r\n",
    ]);
});

test('an append refused before the message is sent sends nothing more', function () {
    $socket = new ScriptedImapSocket(["a1 NO [TRYCREATE] missing folder\r\n"]);

    expect(fn () => (new RawImapClient($socket))->append('Sent', 'Subject: x', ['\\Seen'], 5))
        ->toThrow(ImapCommandRejectedException::class);
    expect($socket->written)->toHaveCount(1);
});

test('changes reject malformed UIDs and unknown flags before writing', function (Closure $change) {
    $socket = new ScriptedImapSocket([]);

    expect(fn () => $change(new RawImapClient($socket)))->toThrow(ImapProtocolException::class);
    expect($socket->written)->toBe([]);
})->with([
    'UID range' => [fn (RawImapClient $client) => $client->storeFlags('1:*', true, ['\\Seen'], 5)],
    'unknown flag' => [fn (RawImapClient $client) => $client->storeFlags('1', true, ['\\Seen) (x'], 5)],
]);

test('common folder names give roles when the server marks none', function () {
    $socket = new ScriptedImapSocket([
        "* LIST (\\HasNoChildren) \".\" \"INBOX\"\r\n",
        "* LIST (\\HasNoChildren) \".\" \"INBOX.Sent Items\"\r\n",
        "* LIST (\\HasNoChildren) \".\" \"INBOX.Deleted Messages\"\r\n",
        "* LIST (\\HasNoChildren) \".\" \"INBOX.Junk\"\r\n",
        "* LIST (\\HasNoChildren) \".\" \"Drafts\"\r\n",
        "* LIST (\\HasNoChildren) \".\" \"Archive\"\r\n",
        "* LIST (\\HasNoChildren) \".\" \"Sent stuff\"\r\n",
        "a1 OK list\r\n",
    ]);

    expect(array_column((new RawImapClient($socket))->listMailboxes(5), 'kind', 'name'))->toBe([
        'INBOX' => 'inbox',
        'INBOX.Sent Items' => 'sent',
        'INBOX.Deleted Messages' => 'trash',
        'INBOX.Junk' => 'spam',
        'Drafts' => 'drafts',
        'Archive' => 'archive',
        'Sent stuff' => 'custom',
    ]);
});

test('a folder the server marks for a role wins over a folder that only has the common name', function () {
    $socket = new ScriptedImapSocket([
        "* LIST (\\HasNoChildren \\Sent) \"/\" \"Sent Mail\"\r\n",
        "* LIST (\\HasNoChildren) \"/\" \"Sent\"\r\n",
        "* LIST (\\HasNoChildren) \"/\" \"Trash\"\r\n",
        "a1 OK list\r\n",
    ]);

    expect(array_column((new RawImapClient($socket))->listMailboxes(5), 'kind', 'name'))->toBe([
        'Sent Mail' => 'sent',
        'Sent' => 'custom',
        'Trash' => 'trash',
    ]);
});
