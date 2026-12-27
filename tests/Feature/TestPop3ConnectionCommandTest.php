<?php

use App\Contracts\Pop3ConnectionTester;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\ConnectionTestResult;
use Tests\Fakes\FakePop3ConnectionTester;

test('the POP3 command tests settings with a hidden password and creates no account', function (array $options, int $port) {
    $fake = new FakePop3ConnectionTester;
    $this->instance(Pop3ConnectionTester::class, $fake);

    $this->artisan('mail:test-pop3', ['--host' => 'pop.example.test', '--username' => 'me@example.test', ...$options])
        ->expectsQuestion('POP3 password or app password', 'cli-test-secret')
        ->expectsOutputToContain('POP3 login succeeded')->assertSuccessful();

    expect($fake->calls)->toHaveCount(1)
        ->and($fake->calls[0]->port)->toBe($port)
        ->and($fake->calls[0]->password)->toBe('cli-test-secret');
    $this->assertDatabaseCount('mail_accounts', 0);
    $this->assertDatabaseCount('mail_credentials', 0);
})->with([
    'implicit TLS' => [[], 995],
    'STLS' => [['--encryption' => 'starttls'], 110],
]);

test('the POP3 command reports provider failure with a failing exit status', function () {
    $this->instance(Pop3ConnectionTester::class, new FakePop3ConnectionTester(
        ConnectionTestResult::failure(ConnectionFailureReason::ServerBusy),
    ));

    $this->artisan('mail:test-pop3', ['--host' => 'pop.example.test', '--username' => 'me'])
        ->expectsQuestion('POP3 password or app password', 'secret')
        ->expectsOutputToContain('Try again in a few minutes')->assertFailed();
});

test('invalid POP3 command settings are rejected before asking for a password', function (array $options) {
    $fake = new FakePop3ConnectionTester;
    $this->instance(Pop3ConnectionTester::class, $fake);

    $this->artisan('mail:test-pop3', $options)->assertFailed();

    expect($fake->calls)->toBeEmpty();
})->with([
    'not a hostname' => [['--host' => 'tcp://bad/path', '--username' => 'me']],
    'plaintext' => [['--host' => 'pop.example.test', '--username' => 'me', '--encryption' => 'none']],
    'noninteractive' => [['--no-interaction' => true, '--host' => 'pop.example.test', '--username' => 'me']],
]);
