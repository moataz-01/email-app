<?php

namespace App\Contracts;

use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use Symfony\Component\Mime\Email;

interface SmtpMessageSender
{
    public function send(SmtpConnectionSettings $settings, Email $message): ?ConnectionFailureReason;
}
