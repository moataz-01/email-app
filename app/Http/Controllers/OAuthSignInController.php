<?php

namespace App\Http\Controllers;

use App\Actions\Mail\CompleteOAuthSignIn;
use App\Actions\Mail\StartOAuthSignIn;
use App\Contracts\CredentialCipher;
use App\Exceptions\CredentialStorageUnavailable;
use App\Exceptions\OAuthSignInFailed;
use App\Http\Requests\StartOAuthSignInRequest;
use App\Services\Mail\OAuth\OAuthProvider;
use App\Services\Mail\OAuth\OAuthSignInFlows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OAuthSignInController extends Controller
{
    public function store(StartOAuthSignInRequest $request, OAuthProvider $provider, StartOAuthSignIn $start, CredentialCipher $cipher): RedirectResponse
    {
        abort_unless($provider->isConfigured(), 404);
        if (! $cipher->available()) {
            throw ValidationException::withMessages(['sign_in' => (new CredentialStorageUnavailable)->getMessage()]);
        }

        // A loopback IP literal, as RFC 8252 recommends; the provider accepts any port on it.
        $redirectUri = sprintf('http://127.0.0.1:%d/oauth/callback', $request->getPort());
        $flow = $start->handle($provider, $redirectUri, $request->validated('login_hint'));

        return to_route('accounts.sign-in.show', $flow);
    }

    public function show(string $flow, OAuthSignInFlows $flows): Response|RedirectResponse
    {
        $signIn = $flows->status($flow);
        if ($signIn !== null && $signIn['status'] === 'completed') {
            $flows->forget($flow);
            Inertia::flash('toast', ['type' => 'success', 'message' => "Signed in as {$signIn['email']}. Test the connection, then sync your mail."]);

            return to_route('accounts.index');
        }

        return Inertia::render('accounts/sign-in', [
            'signIn' => $signIn === null
                ? ['status' => 'failed', 'provider' => null, 'message' => 'This sign-in has expired. Start again from Add email account.']
                : ['status' => $signIn['status'], 'provider' => $signIn['provider']->label(), 'message' => $signIn['message']],
        ]);
    }

    /**
     * Shown in the user's own browser, not the app: it carries only a plain status message.
     */
    public function callback(Request $request, CompleteOAuthSignIn $complete): HttpResponse
    {
        $parameter = function (string $key) use ($request): ?string {
            $value = $request->query($key);

            return is_string($value) && strlen($value) <= 4096 ? $value : null;
        };

        try {
            $account = $complete->handle($parameter('state'), $parameter('code'), $parameter('error'));
            $response = response()->view('oauth-callback', [
                'title' => 'You’re signed in',
                'message' => "Letter can now use {$account->email}. You can close this tab and return to Letter.",
            ]);
        } catch (OAuthSignInFailed $exception) {
            $response = response()->view('oauth-callback', [
                'title' => 'Sign-in didn’t finish',
                'message' => $exception->getMessage(),
            ], 400);
        }

        return $response->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }
}
