<?php

/** A disposable local POP3 server for opt-in socket tests; all credentials are synthetic. */
$context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'local_pk' => $argv[2]]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    exit(2);
}
fwrite(STDOUT, stream_socket_get_name($server, false)."\n");
fflush(STDOUT);
$client = stream_socket_accept($server, 5);
if ($client === false) {
    exit(3);
}
stream_set_timeout($client, 2);
$mode = $argv[3];

if ($mode === 'starttls') {
    fwrite($client, "+OK Test server\r\n");
    fgets($client);
    fwrite($client, "+OK\r\nSTLS\r\nUSER\r\n.\r\n");
    fgets($client);
    fwrite($client, "+OK begin TLS\r\n");
}
if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
    fclose($client);
    fclose($server);
    exit(0);
}
if ($mode !== 'starttls') {
    fwrite($client, "+OK Test server\r\n");
}
fgets($client);
fwrite($client, "+OK\r\nSASL PLAIN\r\nUIDL\r\n.\r\n");
if (trim(fgets($client) ?: '') !== 'AUTH PLAIN '.base64_encode("\0test-user\0test-password")) {
    fwrite($client, "-ERR [AUTH] rejected\r\n");
} else {
    fwrite($client, "+OK logged in\r\n");
    if ($mode === 'long-line') {
        fgets($client);
        fwrite($client, "+OK message follows\r\nSubject: Long\r\n\r\n..".str_repeat('x', 20_000)."\r\n.\r\n");
    }
    fgets($client);
    @fwrite($client, "+OK bye\r\n");
}
fclose($client);
fclose($server);
