<?php

namespace App\Contracts;

interface MailServerProbe
{
    /**
     * Whether a mail server for this protocol answers there over verified TLS. Nothing about the user is sent.
     *
     * @param  'imap'|'pop3'|'smtp'  $protocol
     * @param  'tls'|'starttls'  $encryption  STARTTLS is only supported for SMTP.
     */
    public function answers(string $protocol, string $host, int $port, string $encryption): bool;
}
