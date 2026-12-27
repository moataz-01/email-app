<?php

namespace App\Services\Mail\OAuth;

use App\Exceptions\MailAccessTokenUnavailable;
use App\Exceptions\MailSignInRequired;
use App\Models\MailAccount;
use App\Services\Credentials\CredentialStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Hands out a current access token for a signed-in account, refreshing it shortly before it expires.
 */
class MailAccessTokens
{
    /** Refresh this long before expiry, so a token never lapses mid-connection. */
    private const EXPIRY_MARGIN_SECONDS = 60;

    public function __construct(private CredentialStore $credentials) {}

    /**
     * @throws MailSignInRequired when the provider revoked the sign-in
     * @throws MailAccessTokenUnavailable when the provider could not be reached
     */
    public function for(MailAccount $account): string
    {
        $provider = OAuthProvider::from($account->provider);
        $secrets = $this->credentials->get($account);
        if ($this->isCurrent($secrets)) {
            return $secrets['oauth_access_token'];
        }

        try {
            // Sync, send and connection tests can ask at once; one refresh serves them all.
            return Cache::lock("oauth-refresh:{$account->id}", 30)->block(10, function () use ($account, $provider): string {
                $secrets = $this->credentials->get($account);

                return $this->isCurrent($secrets) ? $secrets['oauth_access_token'] : $this->refresh($account, $provider, $secrets);
            });
        } catch (LockTimeoutException) {
            throw $this->unreachable($provider);
        }
    }

    /** @param array<string, string> $secrets */
    private function isCurrent(array $secrets): bool
    {
        return ($secrets['oauth_access_token'] ?? '') !== ''
            && (int) ($secrets['oauth_expires_at'] ?? 0) > now()->getTimestamp() + self::EXPIRY_MARGIN_SECONDS;
    }

    /** @param array<string, string> $secrets */
    private function refresh(MailAccount $account, OAuthProvider $provider, #[\SensitiveParameter] array $secrets): string
    {
        $refreshToken = $secrets['oauth_refresh_token'] ?? '';
        if ($refreshToken === '') {
            throw $this->signInRequired($account, $provider);
        }

        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(15)->post($provider->tokenUrl(), array_filter([
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => $provider->clientId(),
                'client_secret' => $provider->clientSecret(),
                'scope' => $provider->refreshRequestsScopes() ? implode(' ', $provider->scopes()) : null,
            ], fn (?string $value): bool => $value !== null));
        } catch (Throwable) {
            throw $this->unreachable($provider);
        }

        if ($this->grantWasRevoked($response)) {
            throw $this->signInRequired($account, $provider);
        }
        $tokens = $response->successful() ? $response->json() : null;
        if (! is_array($tokens) || ! is_string($tokens['access_token'] ?? null) || ! is_int($tokens['expires_in'] ?? null)) {
            throw $this->unreachable($provider);
        }

        $this->credentials->put($account, [
            ...$secrets,
            'oauth_access_token' => $tokens['access_token'],
            'oauth_expires_at' => (string) (now()->getTimestamp() + $tokens['expires_in']),
            // Microsoft rotates refresh tokens; Google keeps the original.
            'oauth_refresh_token' => is_string($tokens['refresh_token'] ?? null) && $tokens['refresh_token'] !== ''
                ? $tokens['refresh_token'] : $refreshToken,
        ]);

        return $tokens['access_token'];
    }

    private function grantWasRevoked(Response $response): bool
    {
        return in_array($response->status(), [400, 401], true) && $response->json('error') === 'invalid_grant';
    }

    private function signInRequired(MailAccount $account, OAuthProvider $provider): MailSignInRequired
    {
        $account->update(['status' => 'needs_sign_in']);

        return new MailSignInRequired("Sign in to {$provider->label()} again to keep using {$account->email}.");
    }

    private function unreachable(OAuthProvider $provider): MailAccessTokenUnavailable
    {
        return new MailAccessTokenUnavailable("Could not reach {$provider->label()} to renew sign-in. Check your internet connection and try again.");
    }
}
