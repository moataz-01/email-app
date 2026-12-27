<?php

namespace App\Services\Mail\Smtp;

use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use Symfony\Component\Mailer\Transport\Smtp\Auth\CramMd5Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Builds the SMTP transport for sending and connection tests. TLS is always required, and each account uses
 * only its own sign-in method: an access token never falls back to a password, and a password is never sent
 * as a token.
 */
final class EsmtpTransportFactory
{
    /**
     * @param  AbstractStream|null  $stream  A replacement for the network socket, such as a scripted stream in tests.
     */
    public static function make(#[\SensitiveParameter] SmtpConnectionSettings $settings, ?AbstractStream $stream = null): EsmtpTransport
    {
        $signedIn = $settings->accessToken !== null;
        $transport = new EsmtpTransport(
            host: $settings->host,
            port: $settings->port,
            tls: $settings->encryption === 'tls',
            stream: $stream,
            authenticators: $signedIn
                ? [new XOAuth2Authenticator]
                : [new CramMd5Authenticator, new PlainAuthenticator, new LoginAuthenticator],
        );
        $transport->setUsername($settings->username);
        $transport->setPassword($signedIn ? $settings->accessToken : $settings->password);
        // Required even for implicit TLS (harmless there): for 'starttls' this is what stops
        // a silent fallback to plaintext when the server doesn't advertise STARTTLS support.
        $transport->setRequireTls(true);

        $socket = $transport->getStream();
        if ($socket instanceof SocketStream) {
            $socket->setTimeout($settings->timeoutSeconds);
        }

        return $transport;
    }
}
