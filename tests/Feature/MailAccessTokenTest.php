<?php

use App\Contracts\CredentialCipher;
use App\Contracts\ImapConnectionTester;
use App\Contracts\SmtpConnectionTester;
use App\Contracts\SmtpMessageSender;
use App\Exceptions\MailAccessTokenUnavailable;
use App\Exceptions\MailSignInRequired;
use App\Jobs\SyncImapAccountJob;
use App\Models\MailAccount;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use App\Services\Mail\OAuth\MailAccessTokens;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;
use Tests\Fakes\FakeCredentialCipher;
use Tests\Fakes\FakeImapConnectionTester;
use Tests\Fakes\FakeSmtpConnectionTester;
use Tests\Fakes\ScriptedImapSocket;

function signedInAccount(string $provider = 'gmail', array $tokens = []): MailAccount
{
    $servers = $provider === 'gmail'
        ? ['imap_host' => 'imap.gmail.com', 'imap_port' => 993, 'imap_encryption' => 'tls', 'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 465, 'smtp_encryption' => 'tls']
        : ['imap_host' => 'outlook.office365.com', 'imap_port' => 993, 'imap_encryption' => 'tls', 'smtp_host' => 'smtp.office365.com', 'smtp_port' => 587, 'smtp_encryption' => 'starttls'];
    $account = MailAccount::factory()->create([
        'provider' => $provider, 'name' => 'Personal', 'email' => 'casey@example.test', 'status' => 'connected',
        'imap_username' => 'casey@example.test', 'smtp_username' => 'casey@example.test', ...$servers,
    ]);
    app(CredentialStore::class)->put($account, array_replace([
        'oauth_refresh_token' => 'refresh-1', 'oauth_access_token' => 'access-1',
        'oauth_expires_at' => (string) now()->addHour()->timestamp,
    ], $tokens));

    return $account;
}

function expiredTokens(): array
{
    return ['oauth_expires_at' => (string) now()->addSeconds(30)->timestamp];
}

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
    config([
        'services.google.client_id' => 'google-client.apps.googleusercontent.com',
        'services.google.client_secret' => 'google-desktop-client-secret',
        'services.microsoft.client_id' => 'microsoft-client-id',
        'services.microsoft.tenant' => 'common',
    ]);
    Http::preventStrayRequests();
});

test('a current access token is used without contacting the provider', function () {
    $account = signedInAccount();

    expect(app(MailAccessTokens::class)->for($account))->toBe('access-1');
    Http::assertNothingSent();
});

test('a token about to expire is refreshed and the new tokens are saved', function (string $provider, string $tokenUrl, array $refreshed, array $expectedRequest, string $savedRefreshToken) {
    $account = signedInAccount($provider, expiredTokens());
    Http::fake([$tokenUrl => Http::response(['access_token' => 'access-2', 'expires_in' => 3600, 'token_type' => 'Bearer', ...$refreshed])]);

    expect(app(MailAccessTokens::class)->for($account))->toBe('access-2');

    Http::assertSent(fn (Request $request): bool => $request->url() === $tokenUrl
        && $request->data() == ['grant_type' => 'refresh_token', 'refresh_token' => 'refresh-1', ...$expectedRequest]);
    expect(app(CredentialStore::class)->get($account->fresh()))->toMatchArray([
        'oauth_access_token' => 'access-2', 'oauth_refresh_token' => $savedRefreshToken,
    ]);
})->with([
    'Google keeps its refresh token' => ['gmail', 'https://oauth2.googleapis.com/token', [], [
        'client_id' => 'google-client.apps.googleusercontent.com', 'client_secret' => 'google-desktop-client-secret',
    ], 'refresh-1'],
    'Microsoft rotates its refresh token' => ['microsoft', 'https://login.microsoftonline.com/common/oauth2/v2.0/token', ['refresh_token' => 'refresh-2'], [
        'client_id' => 'microsoft-client-id',
        'scope' => 'openid email offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send',
    ], 'refresh-2'],
]);

test('a revoked sign-in asks the user to sign in again', function () {
    $account = signedInAccount(tokens: expiredTokens());
    Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

    expect(fn () => app(MailAccessTokens::class)->for($account))
        ->toThrow(MailSignInRequired::class, 'Sign in to Google again to keep using casey@example.test.');
    expect($account->fresh()->status)->toBe('needs_sign_in');
});

test('an unreachable provider is a temporary failure that keeps the account signed in', function () {
    $account = signedInAccount(tokens: expiredTokens());
    Http::fake(['https://oauth2.googleapis.com/token' => Http::failedConnection()]);

    $refresh = fn () => app(MailAccessTokens::class)->for($account);

    expect($refresh)->toThrow(MailAccessTokenUnavailable::class);
    expect($refresh)->not->toThrow(MailSignInRequired::class);
    expect($account->fresh()->status)->toBe('connected');
});

test('sync signs in with XOAUTH2 and skips Gmail’s duplicate folders', function () {
    Queue::fake();
    $account = signedInAccount();
    $socket = new ScriptedImapSocket([
        "* OK Gimap ready\r\n",
        "* CAPABILITY IMAP4rev1 SASL-IR AUTH=XOAUTH2 AUTH=PLAIN\r\n", "a1 OK capability\r\n",
        "a2 OK casey@example.test authenticated (Success)\r\n",
        "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n",
        "* LIST (\\All \\HasNoChildren) \"/\" \"[Gmail]/All Mail\"\r\n",
        "* LIST (\\Flagged \\HasNoChildren) \"/\" \"[Gmail]/Starred\"\r\n",
        "* LIST (\\HasNoChildren \\Important) \"/\" \"[Gmail]/Important\"\r\n",
        "* LIST (\\HasNoChildren \\Sent) \"/\" \"[Gmail]/Sent Mail\"\r\n",
        "a3 OK list\r\n",
    ]);

    (new SyncImapAccountJob($account->id))->handle(app(MailServerConnections::class), new RawImapClient($socket));

    expect($socket->written[1])->toBe('a2 AUTHENTICATE XOAUTH2 '.base64_encode("user=casey@example.test\x01auth=Bearer access-1\x01\x01")."\r\n")
        ->and($account->mailboxes()->pluck('name')->sort()->values()->all())->toBe(['INBOX', '[Gmail]/Sent Mail']);
});

test('a revoked sign-in stops sync with a clear message and leaves scheduled sync idle', function () {
    Queue::fake();
    $account = signedInAccount(tokens: expiredTokens());
    Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    $socket = new ScriptedImapSocket([]);

    (new SyncImapAccountJob($account->id))->handle(app(MailServerConnections::class), new RawImapClient($socket));

    $account->refresh();
    expect($account->sync_status)->toBe('failed')
        ->and($account->sync_error)->toBe('Sign in to Google again to keep using casey@example.test.')
        ->and($socket->written)->toBe([]);
    $this->artisan('mail:sync-due')->assertSuccessful();
    Queue::assertNothingPushed();
});

test('sending from a signed-in account uses its access token, never a password', function () {
    $account = signedInAccount('microsoft');
    $sender = new class implements SmtpMessageSender
    {
        public ?SmtpConnectionSettings $settings = null;

        public function send(SmtpConnectionSettings $settings, Email $message): ?ConnectionFailureReason
        {
            $this->settings = $settings;

            return null;
        }
    };
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [
        'account' => $account->id, 'to' => 'recipient@example.test', 'subject' => 'Hello', 'body' => 'Body',
    ])->assertSessionHasNoErrors();

    expect($sender->settings?->host)->toBe('smtp.office365.com')
        ->and($sender->settings?->accessToken)->toBe('access-1')
        ->and($sender->settings?->password)->toBe('');
});

test('testing a signed-in account uses access tokens for IMAP and SMTP', function () {
    $account = signedInAccount();
    $imap = new FakeImapConnectionTester;
    $smtp = new FakeSmtpConnectionTester;
    $this->instance(ImapConnectionTester::class, $imap);
    $this->instance(SmtpConnectionTester::class, $smtp);

    $this->post("/accounts/{$account->id}/test-connection")->assertInertiaFlash('toast.type', 'success');

    expect($imap->calls[0]->accessToken)->toBe('access-1')
        ->and($smtp->calls[0]->accessToken)->toBe('access-1')
        ->and($account->fresh()->status)->toBe('connected');
});

test('testing an account whose sign-in was revoked says to sign in again', function () {
    $account = signedInAccount(tokens: expiredTokens());
    Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    $imap = new FakeImapConnectionTester;
    $this->instance(ImapConnectionTester::class, $imap);

    $this->post("/accounts/{$account->id}/test-connection")
        ->assertInertiaFlash('toast.message', 'Sign in to Google again to keep using casey@example.test.');

    expect($imap->calls)->toBe([])
        ->and($account->fresh()->status)->toBe('needs_sign_in');
});
