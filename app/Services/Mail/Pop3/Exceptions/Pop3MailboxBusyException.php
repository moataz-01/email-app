<?php

namespace App\Services\Mail\Pop3\Exceptions;

use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;

/**
 * The POP3 server refused the login for now: another app has the mailbox open, or the server has a temporary problem.
 */
class Pop3MailboxBusyException extends ImapConnectionException
{
    public function __construct()
    {
        parent::__construct(ConnectionFailureReason::ServerBusy);
    }
}
