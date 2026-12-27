<?php

namespace App\Services\Mail\Pop3;

use App\Contracts\Pop3ConnectionTester;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\ConnectionTestResult;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;
use App\Services\Mail\Imap\StreamImapSocket;
use Throwable;

class Pop3ProtocolConnectionTester implements Pop3ConnectionTester
{
    public function test(Pop3ConnectionSettings $settings): ConnectionTestResult
    {
        $client = new RawPop3Client(new StreamImapSocket);

        try {
            $client->connectAndAuthenticate($settings);

            return ConnectionTestResult::success();
        } catch (ImapConnectionException $exception) {
            return ConnectionTestResult::failure($exception->reason());
        } catch (Throwable) {
            return ConnectionTestResult::failure(ConnectionFailureReason::Unknown);
        }
    }
}
