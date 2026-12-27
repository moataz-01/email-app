<?php

use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;
use App\Services\Mail\Imap\StreamImapSocket;
use App\Services\Mail\Pop3\RawPop3Client;

beforeEach(function () {
    if (getenv('RUN_IMAP_SOCKET_TESTS') !== '1') {
        $this->markTestSkipped('Opt-in local TLS sockets: set RUN_IMAP_SOCKET_TESTS=1. No external hosts are contacted.');
    }
});

/** @param Closure(int, string): void $test */
function withLocalPop3Server(string $mode, Closure $test): void
{
    $keyPath = tempnam(sys_get_temp_dir(), 'pop3-test-key-');
    $certPath = tempnam(sys_get_temp_dir(), 'pop3-test-cert-');
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']), null, $key, 1, ['digest_alg' => 'sha256']);
    openssl_pkey_export_to_file($key, $keyPath);
    openssl_x509_export_to_file($cert, $certPath);
    $process = proc_open([PHP_BINARY, __DIR__.'/../Fakes/pop3-tls-server.php', $certPath, $keyPath, $mode],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    try {
        stream_set_timeout($pipes[1], 5);
        $address = trim(fgets($pipes[1]) ?: '');
        expect($address)->toStartWith('127.0.0.1:');
        $test((int) substr(strrchr($address, ':'), 1), $certPath);
    } finally {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_terminate($process);
        proc_close($process);
        unlink($keyPath);
        unlink($certPath);
    }
}

test('real POP3 sockets negotiate verified TLS and log in', function (string $mode) {
    withLocalPop3Server($mode, function (int $port, string $certPath) use ($mode): void {
        $client = new RawPop3Client(new StreamImapSocket(caFile: $certPath));

        expect(fn () => $client->connectAndAuthenticate(new Pop3ConnectionSettings('localhost', $port, $mode, 'test-user', 'test-password')))
            ->not->toThrow(Throwable::class);
    });
})->with(['tls', 'starttls'])->group('imap-sockets');

test('real POP3 sockets read message lines longer than IMAP responses may be', function () {
    withLocalPop3Server('long-line', function (int $port, string $certPath): void {
        $client = new RawPop3Client(new StreamImapSocket(caFile: $certPath, maxLineBytes: 1_048_576));
        $client->open(new Pop3ConnectionSettings('localhost', $port, 'tls', 'test-user', 'test-password'));
        try {
            expect($client->retrieve(1, 5.0))->toBe("Subject: Long\r\n\r\n.".str_repeat('x', 20_000)."\r\n");
            $client->quit(5.0);
        } finally {
            $client->close();
        }
    });
})->group('imap-sockets');
