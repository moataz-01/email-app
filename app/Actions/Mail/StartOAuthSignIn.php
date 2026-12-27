<?php

namespace App\Actions\Mail;

use App\Services\Mail\OAuth\OAuthProvider;
use App\Services\Mail\OAuth\OAuthSignInFlows;
use Native\Desktop\Facades\Shell;

/**
 * Opens the provider's consent page in the user's own browser (RFC 8252), never inside the app window.
 */
class StartOAuthSignIn
{
    public function __construct(private OAuthSignInFlows $flows) {}

    /**
     * @return string The flow id the app window polls while the user signs in.
     */
    public function handle(OAuthProvider $provider, string $redirectUri, ?string $loginHint = null): string
    {
        $flow = $this->flows->begin($provider, $redirectUri);

        $query = array_filter([
            'response_type' => 'code',
            'client_id' => $provider->clientId(),
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $provider->scopes()),
            'state' => $flow['state'],
            'code_challenge' => OAuthSignInFlows::challenge($flow['verifier']),
            'code_challenge_method' => 'S256',
            ...$provider->authorizationParameters(),
            'login_hint' => $loginHint,
        ], fn (?string $value): bool => $value !== null && $value !== '');

        Shell::openExternal($provider->authorizationUrl().'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        return $flow['flow'];
    }
}
