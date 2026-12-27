<?php

namespace App\Contracts;

use App\Services\Mail\ConnectionTesting\ConnectionTestResult;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;

interface Pop3ConnectionTester
{
    public function test(Pop3ConnectionSettings $settings): ConnectionTestResult;
}
