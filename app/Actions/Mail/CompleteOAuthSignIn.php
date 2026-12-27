<?php

namespace App\Actions\Mail;

use App\Exceptions\CredentialStorageUnavailable;
use App\Exceptions\OAuthSignInFailed;
use App\Models\MailAccount;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\OAuth\OAuthProvider;
use App\Services\Mail\OAuth\OAuthSignInFlows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Native\Desktop\Facades\App;
use Throwable;

/**
 * Finishes sign-in when the provider sends the user's browser back: exchanges the code with the PKCE verifier,
 * reads the mailbox address from the ID token, and saves the account with its tokens.
 */
class CompleteOAuthSignIn
{
    /** Allowed clock difference when checking ID token expiry. */
    private const CLOCK_SKEW_SECONDS = 60;

    public function __construct(private OAuthSignInFlows $flows, private CredentialStore $credentials) {}

    /**
     * @throws OAuthSignInFailed
     */
    public function handle(?string $state, ?string $code, ?string $error): MailAccount
    {
        $pending = $state === null ? null : $this->flows->consume($state);
        if ($pending === null) {
            throw new OAuthSignInFailed('This sign-in link expired or was already used. Start again from Letter.');
        }

        $provider = $pending['provider'];
        try {
            $account = $this->signIn($provider, $pending['verifier'], $pending['redirect_uri'], $code, $error);
        } catch (OAuthSignInFailed $exception) {
            $this->flows->fail($pending['flow'], $provider, $exception->getMessage());

            throw $exception;
        }

        $this->flows->complete($pending['flow'], $provider, $account->email);
        $this->bringAppForward();

        return $account;
    }

    private function signIn(OAuthProvider $provider, string $verifier, string $redirectUri, ?string $code, ?string $error): MailAccount
    {
        if ($error !== null) {
            throw new OAuthSignInFailed($error === 'access_denied'
                ? 'Sign-in was cancelled. You can try again from Letter.'
                : $this->unfinished($provider));
        }
        if ($code === null || $code === '') {
            throw new OAuthSignInFailed($this->unfinished($provider));
        }

        $tokens = $this->exchange($provider, $code, $verifier, $redirectUri);
        $address = $this->mailboxAddress($provider, $tokens['id_token']);

        try {
            return DB::transaction(fn (): MailAccount => $this->saveAccount($provider, $address, $tokens));
        } catch (CredentialStorageUnavailable $exception) {
            throw new OAuthSignInFailed($exception->getMessage());
        }
    }

    /** @return array{access_token: string, refresh_token: string, expires_in: int, id_token: string} */
    private function exchange(OAuthProvider $provider, string $code, string $verifier, string $redirectUri): array
    {
        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(15)->post($provider->tokenUrl(), array_filter([
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'client_id' => $provider->clientId(),
                'client_secret' => $provider->clientSecret(),
                'code_verifier' => $verifier,
            ], fn (?string $value): bool => $value !== null));
        } catch (Throwable) {
            throw new OAuthSignInFailed($this->unfinished($provider));
        }

        $tokens = $response->successful() ? $response->json() : null;
        if (! is_array($tokens) || ! is_string($tokens['access_token'] ?? null) || ! is_string($tokens['id_token'] ?? null)
            || ! is_int($tokens['expires_in'] ?? null)) {
            throw new OAuthSignInFailed($this->unfinished($provider));
        }
        if (! is_string($tokens['refresh_token'] ?? null) || $tokens['refresh_token'] === '') {
            throw new OAuthSignInFailed("{$provider->label()} did not allow Letter to stay signed in. Try again and allow offline access.");
        }

        return [
            'access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token'],
            'expires_in' => $tokens['expires_in'], 'id_token' => $tokens['id_token'],
        ];
    }

    /**
     * The ID token came straight from the provider's token endpoint over TLS, so its issuer is the endpoint's
     * (OpenID Connect Core 3.1.3.7); the claims are still checked so a token minted for another app is refused.
     */
    private function mailboxAddress(OAuthProvider $provider, string $idToken): string
    {
        $parts = explode('.', $idToken);
        $payload = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), true) : false;
        $claims = is_string($payload) ? json_decode($payload, true) : null;

        $audience = $claims['aud'] ?? null;
        $valid = is_array($claims)
            && is_string($claims['iss'] ?? null) && $provider->acceptsIssuer($claims['iss'])
            && (is_array($audience) ? in_array($provider->clientId(), $audience, true) : $audience === $provider->clientId())
            && is_int($claims['exp'] ?? null) && $claims['exp'] >= now()->getTimestamp() - self::CLOCK_SKEW_SECONDS;
        $address = $valid ? $provider->mailboxAddress($claims) : null;

        return $address ?? throw new OAuthSignInFailed($this->unfinished($provider));
    }

    /** @param array{access_token: string, refresh_token: string, expires_in: int, id_token: string} $tokens */
    private function saveAccount(OAuthProvider $provider, string $address, #[\SensitiveParameter] array $tokens): MailAccount
    {
        $account = MailAccount::query()->where('provider', $provider->value)->where('email', $address)->first()
            ?? new MailAccount(['provider' => $provider->value, 'email' => $address, 'name' => $provider->label()]);
        $imap = $provider->imapServer();
        $smtp = $provider->smtpServer();
        $account->fill([
            'imap_host' => $imap['host'], 'imap_port' => $imap['port'], 'imap_encryption' => $imap['encryption'], 'imap_username' => $address,
            'smtp_host' => $smtp['host'], 'smtp_port' => $smtp['port'], 'smtp_encryption' => $smtp['encryption'], 'smtp_username' => $address,
            'status' => 'not_connected', 'imap_status' => null, 'smtp_status' => null, 'last_connection_tested_at' => null,
        ]);
        if ($account->sync_status === 'failed') {
            $account->fill(['sync_status' => 'idle', 'sync_error' => null]);
        }
        $account->save();

        $this->credentials->put($account, [
            'oauth_refresh_token' => $tokens['refresh_token'],
            'oauth_access_token' => $tokens['access_token'],
            'oauth_expires_at' => (string) (now()->getTimestamp() + $tokens['expires_in']),
        ]);

        return $account;
    }

    private function unfinished(OAuthProvider $provider): string
    {
        return "{$provider->label()} could not complete sign-in. Try again from Letter.";
    }

    private function bringAppForward(): void
    {
        if (! config('nativephp-internal.running')) {
            return;
        }
        try {
            App::focus();
        } catch (Throwable) {
            // The account is saved; the app window picks it up on its next check either way.
        }
    }
}
