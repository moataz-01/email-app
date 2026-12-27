<?php

use App\Contracts\DnsResolver;
use App\Contracts\MailServerProbe;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDnsResolver;
use Tests\Fakes\FakeMailServerProbe;

function autoconfigDocument(string $servers): string
{
    return <<<XML
    <?xml version="1.0" encoding="UTF-8"?>
    <clientConfig version="1.1">
      <emailProvider id="example.test">
        <domain>example.test</domain>
        {$servers}
      </emailProvider>
    </clientConfig>
    XML;
}

function standardAutoconfigServers(): string
{
    return <<<'XML'
    <incomingServer type="imap">
      <hostname>imap.%EMAILDOMAIN%</hostname>
      <port>993</port>
      <socketType>SSL</socketType>
      <username>%EMAILADDRESS%</username>
      <authentication>password-cleartext</authentication>
    </incomingServer>
    <outgoingServer type="smtp">
      <hostname>smtp.%EMAILDOMAIN%</hostname>
      <port>587</port>
      <socketType>STARTTLS</socketType>
      <username>%EMAILLOCALPART%</username>
      <authentication>password-cleartext</authentication>
    </outgoingServer>
    XML;
}

/** @return array{settings: array<string, mixed>} */
function standardDiscoveredSettings(string $source): array
{
    return ['settings' => [
        'source' => $source,
        'sign_in' => null,
        'imap' => ['host' => 'imap.example.test', 'port' => 993, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'],
        'smtp' => ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'starttls', 'username' => 'casey.lee'],
        'pop3' => null,
    ]];
}

/** @return array<string, mixed> */
function domainWithoutPublishedSettings(): array
{
    return [
        'https://autoconfig.example.test/*' => Http::failedConnection(),
        'https://example.test/.well-known/autoconfig/mail/config-v1.1.xml' => Http::response('', 404),
        'https://autoconfig.thunderbird.net/v1.1/example.test' => Http::response('', 404),
    ];
}

test('well-known Google and Microsoft addresses are told to sign in without any lookup', function (string $email, string $provider) {
    Http::preventStrayRequests();
    Http::fake([]);
    $dns = new FakeDnsResolver;
    $this->instance(DnsResolver::class, $dns);

    $response = $this->postJson('/accounts/discover', ['email' => $email]);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'known', 'sign_in' => $provider, 'imap' => null, 'smtp' => null, 'pop3' => null,
    ]]);
    Http::assertNothingSent();
    expect($dns->lookups)->toBe([]);
})->with([
    'Gmail' => ['person@gmail.com', 'gmail'],
    'Outlook.com' => ['person@Outlook.com', 'microsoft'],
]);

test('the domain’s own autoconfig fills IMAP and SMTP before the shared database is asked', function () {
    Http::preventStrayRequests();
    Http::fake(['https://autoconfig.example.test/mail/config-v1.1.xml' => Http::response(autoconfigDocument(standardAutoconfigServers()))]);
    $this->instance(DnsResolver::class, new FakeDnsResolver);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(standardDiscoveredSettings('autoconfig'))
        ->assertHeaderContains('Cache-Control', 'no-store');
    Http::assertSentCount(1);
});

test('the shared ISPDB is asked for the domain only, never the full address', function () {
    Http::preventStrayRequests();
    Http::fake([
        ...domainWithoutPublishedSettings(),
        'https://autoconfig.thunderbird.net/v1.1/example.test' => Http::response(autoconfigDocument(standardAutoconfigServers())),
    ]);
    $this->instance(DnsResolver::class, new FakeDnsResolver);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(standardDiscoveredSettings('ispdb'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://autoconfig.thunderbird.net/v1.1/example.test');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'casey.lee'));
});

test('servers without TLS, password sign-in or a valid hostname are never offered', function () {
    Http::preventStrayRequests();
    Http::fake(['https://autoconfig.example.test/mail/config-v1.1.xml' => Http::response(autoconfigDocument(<<<'XML'
    <incomingServer type="imap">
      <hostname>plain.example.test</hostname><port>143</port><socketType>plain</socketType>
      <authentication>password-cleartext</authentication>
    </incomingServer>
    <incomingServer type="imap">
      <hostname>oauth.example.test</hostname><port>993</port><socketType>SSL</socketType>
      <authentication>OAuth2</authentication>
    </incomingServer>
    <incomingServer type="imap">
      <hostname>https://imap.example.test/path</hostname><port>993</port><socketType>SSL</socketType>
    </incomingServer>
    <incomingServer type="imap">
      <hostname>imap.example.test</hostname><port>143</port><socketType>STARTTLS</socketType>
      <username>%EMAILADDRESS%</username>
      <authentication>OAuth2</authentication><authentication>password-cleartext</authentication>
    </incomingServer>
    <outgoingServer type="smtp">
      <hostname>smtp.example.test</hostname><port>25</port><socketType>plain</socketType>
    </outgoingServer>
    XML))]);
    $this->instance(DnsResolver::class, new FakeDnsResolver);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'autoconfig', 'sign_in' => null,
        'imap' => ['host' => 'imap.example.test', 'port' => 143, 'encryption' => 'starttls', 'username' => 'casey.lee@example.test'],
        'smtp' => null,
        'pop3' => null,
    ]]);
});

test('unsafe or malformed configuration documents are ignored', function (string $document) {
    Http::preventStrayRequests();
    Http::fake([
        'https://autoconfig.example.test/mail/config-v1.1.xml' => Http::response($document),
        'https://example.test/.well-known/autoconfig/mail/config-v1.1.xml' => Http::response('', 404),
        'https://autoconfig.thunderbird.net/v1.1/example.test' => Http::response(autoconfigDocument(standardAutoconfigServers())),
    ]);
    $this->instance(DnsResolver::class, new FakeDnsResolver);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(standardDiscoveredSettings('ispdb'));
})->with([
    'entity declaration' => ['<?xml version="1.0"?><!DOCTYPE clientConfig [<!ENTITY host "imap.example.test">]><clientConfig/>'],
    'malformed XML' => ['<clientConfig><emailProvider>'],
    'unexpected root element' => ['<html><body>Not a mail configuration</body></html>'],
    'oversized document' => [autoconfigDocument(standardAutoconfigServers().str_repeat('<!-- padding -->', 5000))],
]);

test('mail hosted by Google Workspace or Microsoft 365 is told to sign in', function (string $mailExchanger, string $provider) {
    Http::preventStrayRequests();
    Http::fake(domainWithoutPublishedSettings());
    $this->instance(DnsResolver::class, new FakeDnsResolver(['example.test' => [$mailExchanger]]));

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'mx', 'sign_in' => $provider, 'imap' => null, 'smtp' => null, 'pop3' => null,
    ]]);
})->with([
    'Google Workspace' => ['aspmx.l.google.com', 'gmail'],
    'Microsoft 365' => ['example-test.mail.protection.outlook.com', 'microsoft'],
]);

test('a hosting provider’s published settings are found through the domain’s MX record', function () {
    Http::preventStrayRequests();
    Http::fake([
        ...domainWithoutPublishedSettings(),
        'https://autoconfig.thunderbird.net/v1.1/hosting.co.test' => Http::response(autoconfigDocument(<<<'XML'
        <incomingServer type="imap">
          <hostname>imap.hosting.co.test</hostname><port>993</port><socketType>SSL</socketType>
          <username>%EMAILADDRESS%</username><authentication>password-cleartext</authentication>
        </incomingServer>
        XML)),
    ]);
    $this->instance(DnsResolver::class, new FakeDnsResolver(['example.test' => ['mx2.mail.hosting.co.test']]));

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'mx', 'sign_in' => null,
        'imap' => ['host' => 'imap.hosting.co.test', 'port' => 993, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'],
        'smtp' => null,
        'pop3' => null,
    ]]);
});

test('DNS service records are used when nothing else publishes settings', function () {
    Http::preventStrayRequests();
    Http::fake(domainWithoutPublishedSettings());
    $this->instance(DnsResolver::class, new FakeDnsResolver(serviceRecords: [
        '_imaps._tcp.example.test' => [['target' => '.', 'port' => 0, 'priority' => 0, 'weight' => 0]],
        '_imap._tcp.example.test' => [
            ['target' => 'backup.example.test', 'port' => 143, 'priority' => 20, 'weight' => 0],
            ['target' => 'imap.example.test', 'port' => 143, 'priority' => 10, 'weight' => 0],
        ],
        '_submission._tcp.example.test' => [['target' => 'smtp.example.test.', 'port' => 587, 'priority' => 0, 'weight' => 0]],
    ]));

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'srv', 'sign_in' => null,
        'imap' => ['host' => 'imap.example.test', 'port' => 143, 'encryption' => 'starttls', 'username' => 'casey.lee@example.test'],
        'smtp' => ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'starttls', 'username' => 'casey.lee@example.test'],
        'pop3' => null,
    ]]);
});

test('an address with no published settings returns nothing to prefill', function () {
    Http::preventStrayRequests();
    Http::fake(domainWithoutPublishedSettings());
    $this->instance(DnsResolver::class, new FakeDnsResolver);
    $this->instance(MailServerProbe::class, new FakeMailServerProbe);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => null]);
});

test('discovery rejects an invalid email address before any lookup', function () {
    Http::preventStrayRequests();
    Http::fake([]);
    $dns = new FakeDnsResolver;
    $this->instance(DnsResolver::class, $dns);

    $response = $this->postJson('/accounts/discover', ['email' => 'not-an-address']);

    $response->assertUnprocessable()->assertJsonValidationErrors('email');
    Http::assertNothingSent();
    expect($dns->lookups)->toBe([]);
});

test('POP3 settings are offered alongside IMAP when a provider publishes them', function () {
    Http::preventStrayRequests();
    Http::fake(['https://autoconfig.example.test/mail/config-v1.1.xml' => Http::response(autoconfigDocument(<<<'XML'
    <incomingServer type="pop3">
      <hostname>pop.%EMAILDOMAIN%</hostname><port>110</port><socketType>plain</socketType>
      <username>%EMAILADDRESS%</username><authentication>password-cleartext</authentication>
    </incomingServer>
    <incomingServer type="pop3">
      <hostname>pop.%EMAILDOMAIN%</hostname><port>995</port><socketType>SSL</socketType>
      <username>%EMAILADDRESS%</username><authentication>password-cleartext</authentication>
    </incomingServer>
    XML.standardAutoconfigServers()))]);
    $this->instance(DnsResolver::class, new FakeDnsResolver);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $expected = standardDiscoveredSettings('autoconfig');
    $expected['settings']['pop3'] = ['host' => 'pop.example.test', 'port' => 995, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'];
    $response->assertOk()->assertExactJson($expected);
});

test('a provider that publishes only POP3 still has its settings filled', function () {
    Http::preventStrayRequests();
    Http::fake(['https://autoconfig.example.test/mail/config-v1.1.xml' => Http::response(autoconfigDocument(<<<'XML'
    <incomingServer type="pop3">
      <hostname>pop.%EMAILDOMAIN%</hostname><port>995</port><socketType>SSL</socketType>
      <username>%EMAILADDRESS%</username><authentication>password-cleartext</authentication>
    </incomingServer>
    XML))]);
    $this->instance(DnsResolver::class, new FakeDnsResolver);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'autoconfig', 'sign_in' => null, 'imap' => null, 'smtp' => null,
        'pop3' => ['host' => 'pop.example.test', 'port' => 995, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'],
    ]]);
});

test('POP3 DNS service records are used when a domain publishes no IMAP record', function () {
    Http::preventStrayRequests();
    Http::fake(domainWithoutPublishedSettings());
    $this->instance(DnsResolver::class, new FakeDnsResolver(serviceRecords: [
        '_pop3s._tcp.example.test' => [['target' => 'pop.example.test.', 'port' => 995, 'priority' => 0, 'weight' => 0]],
        '_submissions._tcp.example.test' => [['target' => 'smtp.example.test', 'port' => 465, 'priority' => 0, 'weight' => 0]],
    ]));

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'srv', 'sign_in' => null, 'imap' => null,
        'smtp' => ['host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'],
        'pop3' => ['host' => 'pop.example.test', 'port' => 995, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'],
    ]]);
});

test('common server names are tried when a domain publishes nothing', function () {
    Http::preventStrayRequests();
    Http::fake(domainWithoutPublishedSettings());
    $this->instance(DnsResolver::class, new FakeDnsResolver);
    $probe = new FakeMailServerProbe(['imap imap.example.test:993 tls', 'smtp smtp.example.test:587 starttls']);
    $this->instance(MailServerProbe::class, $probe);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'probe', 'sign_in' => null,
        'imap' => ['host' => 'imap.example.test', 'port' => 993, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'],
        'smtp' => ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'starttls', 'username' => 'casey.lee@example.test'],
        'pop3' => null,
    ]]);
    expect($probe->tried)->toBe([
        'imap mail.example.test:993 tls',
        'imap imap.example.test:993 tls',
        'smtp imap.example.test:465 tls',
        'smtp imap.example.test:587 starttls',
        'smtp smtp.example.test:465 tls',
        'smtp smtp.example.test:587 starttls',
    ]);
});

test('POP3 server names are tried when no IMAP server answers', function () {
    Http::preventStrayRequests();
    Http::fake(domainWithoutPublishedSettings());
    $this->instance(DnsResolver::class, new FakeDnsResolver);
    $this->instance(MailServerProbe::class, new FakeMailServerProbe(['pop3 pop.example.test:995 tls']));

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => [
        'source' => 'probe', 'sign_in' => null, 'imap' => null, 'smtp' => null,
        'pop3' => ['host' => 'pop.example.test', 'port' => 995, 'encryption' => 'tls', 'username' => 'casey.lee@example.test'],
    ]]);
});

test('a mail exchanger is tried only when it belongs to the address’s own domain', function (string $mailExchanger, bool $tried) {
    Http::preventStrayRequests();
    Http::fake([
        ...domainWithoutPublishedSettings(),
        'https://autoconfig.thunderbird.net/v1.1/*' => Http::response('', 404),
    ]);
    $this->instance(DnsResolver::class, new FakeDnsResolver(['example.test' => [$mailExchanger]]));
    $probe = new FakeMailServerProbe;
    $this->instance(MailServerProbe::class, $probe);

    $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test'])->assertOk();

    expect(in_array('imap '.strtolower($mailExchanger).':993 tls', $probe->tried, true))->toBe($tried);
})->with([
    'the domain itself' => ['example.test', true],
    'a server in the domain' => ['MX1.example.test', true],
    'another company' => ['mx.elsewhere.test', false],
    'a lookalike domain' => ['mx.notexample.test', false],
    'an invalid hostname' => ['bad_name.example.test', false],
]);

test('server names are never tried when settings are published', function () {
    Http::preventStrayRequests();
    Http::fake([
        ...domainWithoutPublishedSettings(),
        'https://autoconfig.thunderbird.net/v1.1/example.test' => Http::response(autoconfigDocument(standardAutoconfigServers())),
    ]);
    $this->instance(DnsResolver::class, new FakeDnsResolver);
    $probe = new FakeMailServerProbe;
    $this->instance(MailServerProbe::class, $probe);

    $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test'])->assertOk();

    expect($probe->tried)->toBe([]);
});

test('trying server names stops at the time limit', function () {
    Http::preventStrayRequests();
    Http::fake(domainWithoutPublishedSettings());
    $this->freezeTime();
    $this->instance(DnsResolver::class, new FakeDnsResolver);
    $probe = new FakeMailServerProbe(['pop3 pop.example.test:995 tls'], fn () => $this->travel(10)->seconds());
    $this->instance(MailServerProbe::class, $probe);

    $response = $this->postJson('/accounts/discover', ['email' => 'casey.lee@example.test']);

    $response->assertOk()->assertExactJson(['settings' => null]);
    expect($probe->tried)->toHaveCount(2);
});
