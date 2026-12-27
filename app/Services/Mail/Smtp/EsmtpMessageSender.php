<?php

namespace App\Services\Mail\Smtp;

use App\Contracts\SmtpMessageSender;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use Throwable;

class EsmtpMessageSender implements SmtpMessageSender
{
    public function send(SmtpConnectionSettings $settings, Email $message): ?ConnectionFailureReason
    {
        $transport = $this->makeTransport($settings);

        try {
            return $transport->send($message) === null ? ConnectionFailureReason::Unknown : null;
        } catch (TransportExceptionInterface $exception) {
            return SmtpFailureClassifier::classify($exception);
        } catch (Throwable) {
            return ConnectionFailureReason::Unknown;
        } finally {
            try {
                $transport->stop();
            } catch (Throwable) {
                // A disconnect failure cannot undo a message the SMTP server already accepted.
            }
        }
    }

    protected function makeTransport(SmtpConnectionSettings $settings): EsmtpTransport
    {
        return EsmtpTransportFactory::make($settings);
    }
}
