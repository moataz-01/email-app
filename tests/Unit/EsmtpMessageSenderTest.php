<?php

use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use App\Services\Mail\Smtp\EsmtpMessageSender;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

function fakeSmtpTransport(): EsmtpTransport
{
    return new class extends EsmtpTransport
    {
        public ?RawMessage $sent = null;

        public ?TransportException $failure = null;

        public bool $stopped = false;

        public bool $disconnectFails = false;

        public function __construct()
        {
            parent::__construct('localhost', 25, false);
        }

        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            $this->sent = $message;

            return new SentMessage($message, $envelope ?? Envelope::create($message));
        }

        public function stop(): void
        {
            $this->stopped = true;
            if ($this->disconnectFails) {
                $this->disconnectFails = false;
                throw new TransportException('Disconnect failed');
            }
        }
    };
}

function senderWithTransport(EsmtpTransport $transport): EsmtpMessageSender
{
    return new class($transport) extends EsmtpMessageSender
    {
        public function __construct(private EsmtpTransport $transport) {}

        protected function makeTransport(SmtpConnectionSettings $settings): EsmtpTransport
        {
            return $this->transport;
        }
    };
}

test('sending succeeds only after the SMTP transport accepts the message', function () {
    $transport = fakeSmtpTransport();
    $settings = new SmtpConnectionSettings('smtp.example.test', 587, 'starttls', 'sender', 'secret');
    $message = (new Email)->from('sender@example.test')->to('recipient@example.test')
        ->subject('Hello')->text('Body');

    $failure = senderWithTransport($transport)->send($settings, $message);

    expect($failure)->toBeNull();
    expect($transport->sent)->toBe($message);
    expect($transport->stopped)->toBeTrue();
});

test('SMTP transport failures are classified without exposing the server response', function () {
    $transport = fakeSmtpTransport();
    $transport->failure = new TransportException('Connection actively refused by SMTP host');
    $settings = new SmtpConnectionSettings('smtp.example.test', 587, 'starttls', 'sender', 'secret');
    $message = (new Email)->from('sender@example.test')->to('recipient@example.test')
        ->subject('Hello')->text('Body');

    $failure = senderWithTransport($transport)->send($settings, $message);

    expect($failure)->toBe(ConnectionFailureReason::ConnectionRefused);
    expect($transport->stopped)->toBeTrue();
});

test('a disconnect error after acceptance does not report the message as unsent', function () {
    $transport = fakeSmtpTransport();
    $transport->disconnectFails = true;
    $settings = new SmtpConnectionSettings('smtp.example.test', 587, 'starttls', 'sender', 'secret');
    $message = (new Email)->from('sender@example.test')->to('recipient@example.test')
        ->subject('Hello')->text('Body');

    $failure = senderWithTransport($transport)->send($settings, $message);

    expect($failure)->toBeNull();
    expect($transport->stopped)->toBeTrue();
});

test('the SMTP transport requires TLS and uses the selected account settings', function () {
    $sender = new class extends EsmtpMessageSender
    {
        public function configuredTransport(SmtpConnectionSettings $settings): EsmtpTransport
        {
            return $this->makeTransport($settings);
        }
    };
    $settings = new SmtpConnectionSettings('smtp.example.test', 587, 'starttls', 'smtp-user', 'secret', 4.0);

    $transport = $sender->configuredTransport($settings);

    expect($transport->isTlsRequired())->toBeTrue();
    expect($transport->getUsername())->toBe('smtp-user');
    expect($transport->getPassword())->toBe('secret');
    expect($transport->getStream()->getHost())->toBe('smtp.example.test');
    expect($transport->getStream()->getPort())->toBe(587);
    expect($transport->getStream()->getTimeout())->toBe(4.0);
});
