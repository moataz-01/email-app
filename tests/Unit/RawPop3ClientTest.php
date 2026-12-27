<?php

use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationFailedException;
use App\Services\Mail\Imap\Exceptions\ImapAuthenticationUnsupportedException;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use App\Services\Mail\Imap\Exceptions\ImapTlsHandshakeException;
use App\Services\Mail\Pop3\Exceptions\Pop3MailboxBusyException;
use App\Services\Mail\Pop3\RawPop3Client;
use Tests\Fakes\ScriptedImapSocket;

function pop3Settings(string $encryption = 'tls'): Pop3ConnectionSettings
{
    return new Pop3ConnectionSettings(
        host: 'pop.example.test', port: $encryption === 'tls' ? 995 : 110,
        encryption: $encryption, username: 'alice', password: 'secret12',
    );
}

/**
 * A logged-in implicit-TLS session that answers USER and PASS, followed by the given lines.
 *
 * @param  list<string>  $lines
 */
function loggedInPop3Socket(array $lines): ScriptedImapSocket
{
    return new ScriptedImapSocket([
        "+OK POP3 ready\r\n",
        "+OK capabilities\r\n", "USER\r\n", "UIDL\r\n", ".\r\n",
        "+OK\r\n", "+OK logged in\r\n",
        ...$lines,
    ]);
}

test('implicit TLS logs in with AUTH PLAIN when the server offers it', function () {
    $socket = new ScriptedImapSocket([
        "+OK POP3 ready\r\n",
        "+OK capabilities\r\n", "SASL PLAIN LOGIN\r\n", "USER\r\n", ".\r\n",
        "+OK logged in\r\n",
        "+OK bye\r\n",
    ]);

    (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings());

    expect($socket->tlsEnabled)->toBeTrue()
        ->and($socket->closed)->toBeTrue()
        ->and($socket->written)->toBe([
            "CAPA\r\n",
            'AUTH PLAIN '.base64_encode("\0alice\0secret12")."\r\n",
            "QUIT\r\n",
        ]);
});

test('STLS secures the connection and reads capabilities again before logging in', function () {
    $socket = new ScriptedImapSocket([
        "+OK POP3 ready\r\n",
        "+OK\r\n", "STLS\r\n", ".\r\n",
        "+OK begin TLS\r\n",
        "+OK\r\n", "USER\r\n", ".\r\n",
        "+OK\r\n", "+OK logged in\r\n",
        "+OK bye\r\n",
    ]);

    (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings('starttls'));

    expect($socket->tlsEnabled)->toBeTrue()
        ->and($socket->written)->toBe(["CAPA\r\n", "STLS\r\n", "CAPA\r\n", "USER alice\r\n", "PASS secret12\r\n", "QUIT\r\n"]);
});

test('a server that refuses STLS is never sent the username or password', function () {
    $socket = new ScriptedImapSocket([
        "+OK POP3 ready\r\n",
        "+OK\r\n", "USER\r\n", ".\r\n",
        "-ERR command not available\r\n",
    ]);

    expect(fn () => (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings('starttls')))
        ->toThrow(ImapTlsHandshakeException::class);
    expect($socket->tlsEnabled)->toBeFalse()
        ->and($socket->closed)->toBeTrue()
        ->and(implode('', $socket->written))->not->toContain('alice')->not->toContain('secret12');
});

test('a server without CAPA is logged in to with USER and PASS', function () {
    $socket = new ScriptedImapSocket([
        "+OK POP3 ready\r\n",
        "-ERR unknown command\r\n",
        "+OK\r\n", "+OK logged in\r\n",
        "+OK bye\r\n",
    ]);

    (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings());

    expect($socket->written)->toBe(["CAPA\r\n", "USER alice\r\n", "PASS secret12\r\n", "QUIT\r\n"]);
});

test('rejected credentials are an authentication failure', function (array $replies) {
    $socket = new ScriptedImapSocket(["+OK POP3 ready\r\n", "+OK\r\n", "USER\r\n", ".\r\n", ...$replies]);

    expect(fn () => (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings()))
        ->toThrow(ImapAuthenticationFailedException::class);
    expect($socket->closed)->toBeTrue();
})->with([
    'wrong password' => [["+OK\r\n", "-ERR [AUTH] invalid password\r\n"]],
    'unknown user' => [["-ERR no such user\r\n"]],
]);

test('a locked mailbox or temporary server problem is reported as busy, not as a wrong password', function (string $reply) {
    $socket = new ScriptedImapSocket(["+OK POP3 ready\r\n", "+OK\r\n", "USER\r\n", ".\r\n", "+OK\r\n", $reply]);

    try {
        (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings());
        $this->fail('The login should not succeed.');
    } catch (Pop3MailboxBusyException $exception) {
        expect($exception->reason())->toBe(ConnectionFailureReason::ServerBusy);
    }
})->with([
    'mailbox in use' => ["-ERR [IN-USE] mailbox locked by another session\r\n"],
    'login too soon' => ["-ERR [LOGIN-DELAY] wait before logging in again\r\n"],
    'temporary failure' => ["-ERR [SYS/TEMP] try again later\r\n"],
]);

test('a server that offers no password login is refused without sending the password', function () {
    $socket = new ScriptedImapSocket(["+OK POP3 ready\r\n", "+OK\r\n", "SASL GSSAPI\r\n", ".\r\n"]);

    expect(fn () => (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings()))
        ->toThrow(ImapAuthenticationUnsupportedException::class);
    expect(implode('', $socket->written))->not->toContain('secret12');
});

test('a greeting that is not +OK is a protocol error', function () {
    $socket = new ScriptedImapSocket(["* OK this is an IMAP server\r\n"]);

    expect(fn () => (new RawPop3Client($socket))->connectAndAuthenticate(pop3Settings()))
        ->toThrow(ImapProtocolException::class);
    expect($socket->written)->toBe([]);
});

test('UIDL and LIST describe the messages on the server', function () {
    $socket = loggedInPop3Socket([
        "+OK unique-id listing\r\n", "1 whqtswO00WBw418f9t5JxYwZ\r\n", "2 QhdPYR:00WBw1Ph7x7\r\n", ".\r\n",
        "+OK scan listing\r\n", "1 120\r\n", "2 4000\r\n", ".\r\n",
    ]);
    $client = new RawPop3Client($socket);
    $client->open(pop3Settings());

    expect($client->uniqueIds(5.0))->toBe([1 => 'whqtswO00WBw418f9t5JxYwZ', 2 => 'QhdPYR:00WBw1Ph7x7'])
        ->and($client->sizes(5.0))->toBe([1 => 120, 2 => 4000])
        ->and(array_slice($socket->written, -2))->toBe(["UIDL\r\n", "LIST\r\n"]);
});

test('malformed listings are protocol errors', function (string $line) {
    $client = new RawPop3Client(loggedInPop3Socket(["+OK\r\n", $line, ".\r\n"]));
    $client->open(pop3Settings());

    expect(fn () => $client->uniqueIds(5.0))->toThrow(ImapProtocolException::class);
})->with([
    'missing number' => ["abc\r\n"],
    'unique ID with a space' => ["1 two words\r\n"],
    'unique ID over 70 characters' => ['1 '.str_repeat('a', 71)."\r\n"],
]);

test('a server without UIDL cannot be synced safely', function () {
    $client = new RawPop3Client(loggedInPop3Socket(["-ERR command not supported\r\n"]));
    $client->open(pop3Settings());

    expect(fn () => $client->uniqueIds(5.0))->toThrow(ImapProtocolException::class);
});

test('RETR returns the message with byte-stuffed dots removed', function () {
    $socket = loggedInPop3Socket([
        "+OK 52 octets\r\n",
        "Subject: Dots\r\n", "\r\n", "..leading dot\r\n", "...\r\n", "last line\r\n", ".\r\n",
    ]);
    $client = new RawPop3Client($socket);
    $client->open(pop3Settings());

    expect($client->retrieve(3, 5.0))->toBe("Subject: Dots\r\n\r\n.leading dot\r\n..\r\nlast line\r\n")
        ->and(end($socket->written))->toBe("RETR 3\r\n");
});

test('a message larger than the download limit is refused', function () {
    $client = new RawPop3Client(loggedInPop3Socket([
        "+OK\r\n", str_repeat('x', 60)."\r\n", str_repeat('y', 60)."\r\n", ".\r\n",
    ]), maxMessageBytes: 100);
    $client->open(pop3Settings());

    expect(fn () => $client->retrieve(1, 5.0))->toThrow(ImapProtocolException::class);
});

test('deletions are marked with DELE and committed only by a successful QUIT', function () {
    $socket = loggedInPop3Socket(["+OK marked\r\n", "+OK marked\r\n", "+OK bye\r\n"]);
    $client = new RawPop3Client($socket);
    $client->open(pop3Settings());

    $client->delete(1, 5.0);
    $client->delete(4, 5.0);
    $client->quit(5.0);

    expect(array_slice($socket->written, -3))->toBe(["DELE 1\r\n", "DELE 4\r\n", "QUIT\r\n"]);
});

test('a refused DELE or QUIT is a protocol error', function (array $replies, Closure $act) {
    $client = new RawPop3Client(loggedInPop3Socket($replies));
    $client->open(pop3Settings());

    expect(fn () => $act($client))->toThrow(ImapProtocolException::class);
})->with([
    'DELE refused' => [["-ERR message 9 does not exist\r\n"], fn (RawPop3Client $client) => $client->delete(9, 5.0)],
    'QUIT could not remove messages' => [["-ERR some messages not deleted\r\n"], fn (RawPop3Client $client) => $client->quit(5.0)],
]);

test('a password too long for one AUTH PLAIN line is sent after the server asks for it', function () {
    $password = str_repeat('p', 300);
    $socket = new ScriptedImapSocket([
        "+OK POP3 ready\r\n", "+OK\r\n", "SASL PLAIN\r\n", ".\r\n",
        "+ \r\n", "+OK logged in\r\n", "+OK bye\r\n",
    ]);

    (new RawPop3Client($socket))->connectAndAuthenticate(new Pop3ConnectionSettings('pop.example.test', 995, 'tls', 'alice', $password));

    expect($socket->written)->toBe(["CAPA\r\n", "AUTH PLAIN\r\n", base64_encode("\0alice\0{$password}")."\r\n", "QUIT\r\n"]);
});
