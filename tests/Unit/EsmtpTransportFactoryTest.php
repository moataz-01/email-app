<?php

use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use App\Services\Mail\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Fakes\ScriptedSmtpStream;

function smtpGreeting(string $authMechanisms): array
{
    return ["220 smtp.example.test ready\r\n", "250-smtp.example.test\r\n", "250 AUTH {$authMechanisms}\r\n"];
}

test('signed-in accounts authenticate to SMTP with their access token', function () {
    $stream = new ScriptedSmtpStream([...smtpGreeting('LOGIN PLAIN XOAUTH2 OAUTHBEARER'), "235 2.7.0 Accepted\r\n"]);
    $settings = new SmtpConnectionSettings('smtp.gmail.com', 465, 'tls', 'casey@gmail.com', '', accessToken: 'access-token');

    EsmtpTransportFactory::make($settings, $stream)->start();

    expect($stream->commands[1])->toBe('AUTH XOAUTH2 '.base64_encode("user=casey@gmail.com\x01auth=Bearer access-token\x01\x01")."\r\n");
});

test('a rejected access token is not retried with password mechanisms', function () {
    $stream = new ScriptedSmtpStream([...smtpGreeting('LOGIN PLAIN XOAUTH2'), "535 5.7.8 Username and Password not accepted\r\n"]);
    $settings = new SmtpConnectionSettings('smtp.gmail.com', 465, 'tls', 'casey@gmail.com', '', accessToken: 'access-token');

    expect(fn () => EsmtpTransportFactory::make($settings, $stream)->start())->toThrow(TransportException::class);
    expect(array_filter($stream->commands, fn (string $command): bool => str_starts_with($command, 'AUTH')))->toHaveCount(1);
});

test('password accounts never send their password as an access token', function () {
    $stream = new ScriptedSmtpStream(smtpGreeting('XOAUTH2'));
    $settings = new SmtpConnectionSettings('smtp.example.test', 465, 'tls', 'casey', 'app-password');

    expect(fn () => EsmtpTransportFactory::make($settings, $stream)->start())->toThrow(TransportException::class);
    expect(implode('', $stream->commands))->not->toContain('AUTH XOAUTH2');
});
