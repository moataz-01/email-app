<?php

namespace App\Services\Mail\OAuth;

use Illuminate\Support\Facades\Cache;

/**
 * Short-lived, single-use sign-in state. It lives in the cache because the provider returns the user's own
 * browser to the app, and that browser shares no session with the app window.
 */
class OAuthSignInFlows
{
    private const STATE_MINUTES = 10;

    private const STATUS_MINUTES = 15;

    /** @return array{state: string, verifier: string, flow: string} */
    public function begin(OAuthProvider $provider, string $redirectUri): array
    {
        $state = bin2hex(random_bytes(32));
        $verifier = self::base64Url(random_bytes(48));
        $flow = bin2hex(random_bytes(16));

        Cache::put($this->stateKey($state), [
            'provider' => $provider->value, 'verifier' => $verifier, 'redirect_uri' => $redirectUri, 'flow' => $flow,
        ], now()->addMinutes(self::STATE_MINUTES));
        Cache::put($this->flowKey($flow), ['provider' => $provider->value, 'status' => 'pending'], now()->addMinutes(self::STATUS_MINUTES));

        return ['state' => $state, 'verifier' => $verifier, 'flow' => $flow];
    }

    /**
     * Return the pending sign-in for a state at most once.
     *
     * @return array{provider: OAuthProvider, verifier: string, redirect_uri: string, flow: string}|null
     */
    public function consume(string $state): ?array
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $state) !== 1) {
            return null;
        }

        $lock = Cache::lock($this->stateKey($state).':lock', 30);
        if (! $lock->get()) {
            return null;
        }
        try {
            $pending = Cache::pull($this->stateKey($state));
        } finally {
            $lock->release();
        }

        if (! is_array($pending) || ! is_string($pending['verifier'] ?? null) || ! is_string($pending['redirect_uri'] ?? null)
            || ! is_string($pending['flow'] ?? null) || ($provider = OAuthProvider::tryFrom((string) ($pending['provider'] ?? ''))) === null) {
            return null;
        }

        return ['provider' => $provider, 'verifier' => $pending['verifier'], 'redirect_uri' => $pending['redirect_uri'], 'flow' => $pending['flow']];
    }

    /** @return array{provider: OAuthProvider, status: string, message: ?string, email: ?string}|null */
    public function status(string $flow): ?array
    {
        $status = Cache::get($this->flowKey($flow));
        if (! is_array($status) || ($provider = OAuthProvider::tryFrom((string) ($status['provider'] ?? ''))) === null) {
            return null;
        }

        return [
            'provider' => $provider,
            'status' => (string) ($status['status'] ?? 'failed'),
            'message' => is_string($status['message'] ?? null) ? $status['message'] : null,
            'email' => is_string($status['email'] ?? null) ? $status['email'] : null,
        ];
    }

    public function complete(string $flow, OAuthProvider $provider, string $email): void
    {
        Cache::put($this->flowKey($flow), ['provider' => $provider->value, 'status' => 'completed', 'email' => $email], now()->addMinutes(self::STATUS_MINUTES));
    }

    public function fail(string $flow, OAuthProvider $provider, string $message): void
    {
        Cache::put($this->flowKey($flow), ['provider' => $provider->value, 'status' => 'failed', 'message' => $message], now()->addMinutes(self::STATUS_MINUTES));
    }

    public function forget(string $flow): void
    {
        Cache::forget($this->flowKey($flow));
    }

    public static function challenge(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function stateKey(string $state): string
    {
        return "oauth-sign-in:state:{$state}";
    }

    private function flowKey(string $flow): string
    {
        return "oauth-sign-in:flow:{$flow}";
    }
}
