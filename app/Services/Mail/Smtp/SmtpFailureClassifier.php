<?php

namespace App\Services\Mail\Smtp;

use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class SmtpFailureClassifier
{
    /** @var list<int> */
    private const AUTH_FAILURE_CODES = [432, 454, 504, 530, 534, 535, 538];

    public static function classify(TransportExceptionInterface $exception): ConnectionFailureReason
    {
        $code = $exception->getCode();

        if ($code !== 0) {
            return in_array($code, self::AUTH_FAILURE_CODES, true)
                ? ConnectionFailureReason::AuthenticationFailed
                : ConnectionFailureReason::ProtocolError;
        }

        $message = strtolower($exception->getMessage());

        return match (true) {
            str_contains($message, 'starttls'), str_contains($message, 'tls required') => ConnectionFailureReason::TlsHandshakeFailed,
            str_contains($message, 'timed out'), str_contains($message, 'timeout'), str_contains($message, 'period of time') => ConnectionFailureReason::Timeout,
            str_contains($message, 'refused') => ConnectionFailureReason::ConnectionRefused,
            str_contains($message, 'getaddrinfo'), str_contains($message, 'name or service not known') => ConnectionFailureReason::HostUnreachable,
            default => ConnectionFailureReason::Unknown,
        };
    }
}
