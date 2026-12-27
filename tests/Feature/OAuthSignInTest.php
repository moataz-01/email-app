<?php

use App\Contracts\CredentialCipher;
use App\Models\MailAccount;
use App\Services\Credentials\CredentialStore;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Native\Desktop\Http\Middleware\PreventRegularBrowserAccess;
use Tests\Fakes\FakeCredentialCipher;

const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const MICROSOFT_TOKEN_URL = 'https://login.microsoftonline.com/common/oauth2/v2.0/token';

function unsignedIdToken(array $claims): string
{
    $encode = fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

    return $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode($claims).'.signature';
}

/** @return array<string, mixed> */
function googleIdTokenClaims(array $overrides = []): array
{
    return array_replace([
        'iss' => 'https://accounts.google.com', 'aud' => 'google-client.apps.googleusercontent.com',
        'exp' => now()->addHour()->timestamp, 'email' => 'casey@gmail.com', 'email_verified' => true,
    ], $overrides);
}

/** @return array<string, mixed> */
function tokenResponse(array $overrides = []): array
{
    return array_filter(array_replace([
        'access_token' => 'access-from-code', 'refresh_token' => 'refresh-from-code', 'expires_in' => 3599,
        'token_type' => 'Bearer', 'id_token' => unsignedIdToken(googleIdTokenClaims()),
    ], $overrides), fn (mixed $value): bool => $value !== null);
}

/**
 * Starts sign-in from the app, as the user's click does, and reads the page it opened in the system browser.
 *
 * @return array{flow: string, url: string, query: array<string, string>}
 */
function startSignIn(string $provider, array $input = []): array
{
    $response = test()->post("/accounts/sign-in/{$provider}", $input)->assertSessionHasNoErrors();
    $opened = collect(Http::recorded())->last(fn (array $pair): bool => $pair[0]->url() === 'http://native.test/shell/open-external');
    parse_str((string) parse_url($opened[0]['url'], PHP_URL_QUERY), $query);

    return ['flow' => basename((string) $response->headers->get('Location')), 'url' => strtok($opened[0]['url'], '?'), 'query' => $query];
}

function tokenRequests(): int
{
    return collect(Http::recorded())->filter(fn (array $pair): bool => in_array($pair[0]->url(), [GOOGLE_TOKEN_URL, MICROSOFT_TOKEN_URL], true))->count();
}

/** The app's own port on the loopback IP, as the test request sees it. */
function loopbackRedirectUri(): string
{
    return sprintf('http://127.0.0.1:%d/oauth/callback', parse_url((string) config('app.url'), PHP_URL_PORT) ?? 80);
}

function pkceChallenge(string $verifier): string
{
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
    config([
        'nativephp-internal.api_url' => 'http://native.test/',
        'services.google.client_id' => 'google-client.apps.googleusercontent.com',
        'services.google.client_secret' => 'google-desktop-client-secret',
        'services.microsoft.client_id' => 'microsoft-client-id',
        'services.microsoft.tenant' => 'common',
    ]);
    Http::preventStrayRequests();
    Http::fake(['http://native.test/*' => Http::response([])]);
});

test('Google sign-in opens the consent page in the system browser with PKCE', function () {
    ['flow' => $flow, 'url' => $url, 'query' => $query] = startSignIn('gmail', ['login_hint' => 'casey@gmail.com']);

    expect($url)->toBe('https://accounts.google.com/o/oauth2/v2/auth')
        ->and($query)->toMatchArray([
            'response_type' => 'code', 'client_id' => 'google-client.apps.googleusercontent.com',
            'redirect_uri' => loopbackRedirectUri(), 'scope' => 'openid email https://mail.google.com/',
            'code_challenge_method' => 'S256', 'access_type' => 'offline', 'prompt' => 'consent',
            'login_hint' => 'casey@gmail.com',
        ])
        ->and($query['state'])->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($query['code_challenge'])->toMatch('/\A[A-Za-z0-9_-]{43}\z/')
        ->and($query)->not->toHaveKey('client_secret');
    $this->get("/accounts/sign-in/{$flow}")->assertInertia(fn (Assert $page) => $page
        ->component('accounts/sign-in')->where('signIn.status', 'pending')->where('signIn.provider', 'Google'));
    $this->get('/accounts/sign-in/'.str_repeat('0', 32))->assertInertia(fn (Assert $page) => $page
        ->where('signIn.status', 'failed'));
    expect(MailAccount::query()->count())->toBe(0);
});

test('Microsoft sign-in asks only for mail access and offline use', function () {
    ['url' => $url, 'query' => $query] = startSignIn('microsoft');

    expect($url)->toBe('https://login.microsoftonline.com/common/oauth2/v2.0/authorize')
        ->and($query['scope'])->toBe('openid email offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send')
        ->and($query['prompt'])->toBe('select_account')
        ->and($query['client_id'])->toBe('microsoft-client-id')
        ->and($query)->not->toHaveKey('login_hint');
});

test('sign-in is unavailable without a client ID or secure storage', function (string $provider, Closure $arrange, int $status) {
    $arrange();

    $response = $this->post("/accounts/sign-in/{$provider}");

    $response->assertStatus($status);
    Http::assertNothingSent();
})->with([
    'unknown provider' => ['yahoo', fn () => null, 404],
    'no client ID in this build' => ['microsoft', fn () => config(['services.microsoft.client_id' => null]), 404],
    'no secure storage' => ['gmail', fn () => test()->mock(CredentialCipher::class)->shouldReceive('available')->andReturnFalse(), 302],
]);

test('a completed sign-in creates the account and keeps tokens only in protected storage', function (string $provider, string $tokenUrl, Closure $claims, array $servers, ?string $clientSecret) {
    Http::fake([$tokenUrl => Http::response(tokenResponse(['id_token' => unsignedIdToken($claims())]))]);
    ['query' => $query] = startSignIn($provider);

    $callback = $this->get('/oauth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'auth-code']));

    $callback->assertOk()->assertSee('You’re signed in', false)->assertDontSee('access-from-code')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect($callback->headers->get('Cache-Control'))->toContain('no-store');
    Http::assertSent(fn (Request $request): bool => $request->url() === $tokenUrl
        && $request['grant_type'] === 'authorization_code' && $request['code'] === 'auth-code'
        && $request['redirect_uri'] === loopbackRedirectUri()
        && pkceChallenge($request['code_verifier']) === $query['code_challenge']
        && ($request->data()['client_secret'] ?? null) === $clientSecret);
    $account = MailAccount::query()->sole();
    expect($account->only(array_keys($servers)))->toBe($servers)
        ->and($account->status)->toBe('not_connected');
    expect(app(CredentialStore::class)->get($account))->toMatchArray([
        'oauth_refresh_token' => 'refresh-from-code', 'oauth_access_token' => 'access-from-code',
    ]);
    expect(DB::table('mail_credentials')->value('ciphertext'))->not->toContain('refresh-from-code');
})->with([
    'Google' => ['gmail', GOOGLE_TOKEN_URL, fn () => googleIdTokenClaims(), [
        'provider' => 'gmail', 'email' => 'casey@gmail.com',
        'imap_host' => 'imap.gmail.com', 'imap_port' => 993, 'imap_encryption' => 'tls', 'imap_username' => 'casey@gmail.com',
        'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 465, 'smtp_encryption' => 'tls', 'smtp_username' => 'casey@gmail.com',
    ], 'google-desktop-client-secret'],
    'Microsoft personal account' => ['microsoft', MICROSOFT_TOKEN_URL, fn () => [
        'iss' => 'https://login.microsoftonline.com/9188040d-6c67-4c5b-b112-36a304b66dad/v2.0',
        'aud' => 'microsoft-client-id', 'exp' => now()->addHour()->timestamp, 'preferred_username' => 'casey@outlook.com',
    ], [
        'provider' => 'microsoft', 'email' => 'casey@outlook.com',
        'imap_host' => 'outlook.office365.com', 'imap_port' => 993, 'imap_encryption' => 'tls', 'imap_username' => 'casey@outlook.com',
        'smtp_host' => 'smtp.office365.com', 'smtp_port' => 587, 'smtp_encryption' => 'starttls', 'smtp_username' => 'casey@outlook.com',
    ], null],
]);

test('the app moves to the account list once the browser sign-in finishes', function () {
    Http::fake([GOOGLE_TOKEN_URL => Http::response(tokenResponse())]);
    ['flow' => $flow, 'query' => $query] = startSignIn('gmail');

    $this->get('/oauth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'auth-code']))->assertOk();

    $this->get("/accounts/sign-in/{$flow}")->assertRedirect('/accounts')
        ->assertInertiaFlash('toast.message', 'Signed in as casey@gmail.com. Test the connection, then sync your mail.');
});

test('rejected sign-in callbacks create no account', function (Closure $callbackQuery, ?Closure $tokenOverrides, string $message) {
    Http::fake([GOOGLE_TOKEN_URL => $tokenOverrides === null
        ? Http::response(['error' => 'invalid_grant'], 400)
        : Http::response(tokenResponse($tokenOverrides()))]);
    ['query' => $query] = startSignIn('gmail');

    $callback = $this->get('/oauth/callback?'.http_build_query($callbackQuery($query['state'])));

    $callback->assertStatus(400)->assertSee($message, false);
    expect(MailAccount::query()->count())->toBe(0);
    $this->assertDatabaseCount('mail_credentials', 0);
    if ($tokenOverrides === null || ! str_contains($message, 'could not complete')) {
        return;
    }
    expect(tokenRequests())->toBe(1);
})->with([
    'unknown state' => [fn (string $state) => ['state' => str_repeat('a', 64), 'code' => 'auth-code'], fn () => [], 'expired or was already used'],
    'cancelled at the provider' => [fn (string $state) => ['state' => $state, 'error' => 'access_denied'], fn () => [], 'Sign-in was cancelled'],
    'code rejected by the provider' => [fn (string $state) => ['state' => $state, 'code' => 'auth-code'], null, 'could not complete sign-in'],
    'ID token for another app' => [fn (string $state) => ['state' => $state, 'code' => 'auth-code'], fn () => ['id_token' => unsignedIdToken(googleIdTokenClaims(['aud' => 'another-app']))], 'could not complete sign-in'],
    'ID token from another issuer' => [fn (string $state) => ['state' => $state, 'code' => 'auth-code'], fn () => ['id_token' => unsignedIdToken(googleIdTokenClaims(['iss' => 'https://attacker.example.test']))], 'could not complete sign-in'],
    'expired ID token' => [fn (string $state) => ['state' => $state, 'code' => 'auth-code'], fn () => ['id_token' => unsignedIdToken(googleIdTokenClaims(['exp' => now()->subMinutes(10)->timestamp]))], 'could not complete sign-in'],
    'unverified address' => [fn (string $state) => ['state' => $state, 'code' => 'auth-code'], fn () => ['id_token' => unsignedIdToken(googleIdTokenClaims(['email_verified' => false]))], 'could not complete sign-in'],
    'no offline access granted' => [fn (string $state) => ['state' => $state, 'code' => 'auth-code'], fn () => ['refresh_token' => null], 'did not allow Letter to stay signed in'],
]);

test('a provider error is shown on the app’s waiting page', function () {
    ['flow' => $flow, 'query' => $query] = startSignIn('gmail');

    $this->get('/oauth/callback?'.http_build_query(['state' => $query['state'], 'error' => 'access_denied']))->assertStatus(400);

    $this->get("/accounts/sign-in/{$flow}")->assertInertia(fn (Assert $page) => $page
        ->where('signIn.status', 'failed')->where('signIn.message', 'Sign-in was cancelled. You can try again from Letter.'));
    expect(tokenRequests())->toBe(0);
});

test('a sign-in link works only once', function () {
    Http::fake([GOOGLE_TOKEN_URL => Http::response(tokenResponse())]);
    ['query' => $query] = startSignIn('gmail');
    $callbackUrl = '/oauth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'auth-code']);

    $this->get($callbackUrl)->assertOk();
    $this->get($callbackUrl)->assertStatus(400);

    expect(tokenRequests())->toBe(1)
        ->and(MailAccount::query()->count())->toBe(1);
});

test('signing in again refreshes the existing account instead of adding another', function () {
    $account = MailAccount::factory()->create(['provider' => 'gmail', 'email' => 'casey@gmail.com', 'name' => 'Personal', 'status' => 'needs_sign_in']);
    app(CredentialStore::class)->put($account, ['oauth_refresh_token' => 'revoked-refresh-token']);
    Http::fake([GOOGLE_TOKEN_URL => Http::response(tokenResponse())]);
    ['query' => $query] = startSignIn('gmail', ['login_hint' => 'casey@gmail.com']);

    $this->get('/oauth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'auth-code']))->assertOk();

    expect(MailAccount::query()->count())->toBe(1);
    $account->refresh();
    expect($account->name)->toBe('Personal')->and($account->status)->toBe('not_connected');
    expect(app(CredentialStore::class)->get($account)['oauth_refresh_token'])->toBe('refresh-from-code');
});

test('only the sign-in callback is reachable without the app’s browser secret', function () {
    config(['nativephp-internal.running' => true, 'nativephp-internal.secret' => 'desktop-app-secret']);
    app(Kernel::class)->pushMiddleware(PreventRegularBrowserAccess::class);

    $this->get('/accounts')->assertForbidden();
    $this->post('/oauth/callback')->assertForbidden();
    $this->get('/oauth/callback?'.http_build_query(['state' => str_repeat('a', 64), 'code' => 'auth-code']))->assertStatus(400);
    $this->withHeader('X-NativePHP-Secret', 'desktop-app-secret')->get('/accounts')->assertOk();
});
