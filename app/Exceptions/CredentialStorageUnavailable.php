<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class CredentialStorageUnavailable extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('Secure credential storage is unavailable. Open the Letter desktop app on Windows or macOS and try again.');
    }
}
