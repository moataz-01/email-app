<?php

namespace Tests\Fakes;

use App\Contracts\Pop3ConnectionTester;
use App\Services\Mail\ConnectionTesting\ConnectionTestResult;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;

class FakePop3ConnectionTester implements Pop3ConnectionTester
{
    /** @var list<Pop3ConnectionSettings> */
    public array $calls = [];

    public function __construct(private ?ConnectionTestResult $result = null) {}

    public function test(Pop3ConnectionSettings $settings): ConnectionTestResult
    {
        $this->calls[] = $settings;

        return $this->result ??= ConnectionTestResult::success();
    }
}
