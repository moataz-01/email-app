<?php

namespace App\Services\Mail\Smtp;

use App\Contracts\SmtpConnectionTester;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\ConnectionTestResult;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class EsmtpConnectionTester implements SmtpConnectionTester
{
    public function test(SmtpConnectionSettings $settings): ConnectionTestResult
    {
        $transport = EsmtpTransportFactory::make($settings);

        try {
            $transport->start();
            $transport->stop();

            return ConnectionTestResult::success();
        } catch (TransportExceptionInterface $exception) {
            return ConnectionTestResult::failure(SmtpFailureClassifier::classify($exception));
        } catch (Throwable) {
            return ConnectionTestResult::failure(ConnectionFailureReason::Unknown);
        }
    }
}
