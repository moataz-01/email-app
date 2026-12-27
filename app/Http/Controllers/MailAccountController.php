<?php

namespace App\Http\Controllers;

use App\Actions\Mail\ConfigureMailAccount;
use App\Actions\Mail\TestMailAccountConnection;
use App\Contracts\CredentialCipher;
use App\Exceptions\CredentialStorageUnavailable;
use App\Exceptions\MailAccessTokenUnavailable;
use App\Http\Requests\StoreMailAccountRequest;
use App\Http\Requests\UpdateMailAccountRequest;
use App\Models\MailAccount;
use App\Services\Mail\ConnectionTesting\MailAccountConnectionTestOutcome;
use App\Services\Mail\OAuth\OAuthProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class MailAccountController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('accounts/index', [
            'accounts' => MailAccount::query()->orderBy('id')->get([
                'id', 'name', 'email', 'provider', 'status', 'last_synced_at', 'sync_status', 'sync_error',
                'imap_host', 'imap_port', 'imap_encryption', 'imap_status',
                'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_status',
                'pop3_host', 'pop3_port', 'pop3_encryption', 'pop3_status', 'pop3_delete_after_days',
                'last_connection_tested_at',
            ]),
            'signInProviders' => $this->signInProviders(),
        ]);
    }

    public function create(CredentialCipher $cipher): Response
    {
        return Inertia::render('accounts/create', [
            'hasAccounts' => MailAccount::query()->exists(),
            'secureStorageAvailable' => $cipher->available(),
            'signInProviders' => $this->signInProviders(),
        ]);
    }

    public function store(StoreMailAccountRequest $request, ConfigureMailAccount $configure): RedirectResponse
    {
        try {
            $configure->create($request->validated());
        } catch (CredentialStorageUnavailable $exception) {
            throw ValidationException::withMessages(['credentials' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Account settings saved. Test the connection to make sure it works.']);

        return to_route('accounts.index');
    }

    public function edit(MailAccount $account, CredentialCipher $cipher): Response
    {
        abort_unless($account->hasEditableServerSettings(), 404);

        return Inertia::render('accounts/edit', [
            'account' => $account->only([
                'id', 'name', 'email', 'provider',
                'imap_host', 'imap_port', 'imap_encryption', 'imap_username',
                'pop3_host', 'pop3_port', 'pop3_encryption', 'pop3_username', 'pop3_delete_after_days',
                'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username',
            ]),
            'secureStorageAvailable' => $cipher->available(),
        ]);
    }

    public function update(UpdateMailAccountRequest $request, MailAccount $account, ConfigureMailAccount $configure): RedirectResponse
    {
        try {
            $configure->update($account, $request->validated());
        } catch (CredentialStorageUnavailable $exception) {
            throw ValidationException::withMessages(['credentials' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Account settings updated.']);

        return to_route('accounts.index');
    }

    public function destroy(MailAccount $account): RedirectResponse
    {
        $account->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed {$account->email} and its downloaded mail from this device."]);

        return to_route('accounts.index');
    }

    public function test(MailAccount $account, TestMailAccountConnection $action): RedirectResponse
    {
        try {
            $outcome = $action->handle($account);
        } catch (CredentialStorageUnavailable|MailAccessTokenUnavailable $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);

            return to_route('accounts.index');
        }

        Inertia::flash('toast', [
            'type' => $outcome->successful ? 'success' : 'error',
            'message' => $this->connectionTestMessage($outcome),
        ]);

        return to_route('accounts.index');
    }

    /**
     * Which providers this build can sign in with: each needs its OAuth client ID.
     *
     * @return array<string, bool>
     */
    private function signInProviders(): array
    {
        return collect(OAuthProvider::cases())
            ->mapWithKeys(fn (OAuthProvider $provider): array => [$provider->value => $provider->isConfigured()])
            ->all();
    }

    private function connectionTestMessage(MailAccountConnectionTestOutcome $outcome): string
    {
        if ($outcome->successful) {
            return "Connection test succeeded for {$outcome->incomingProtocol} and SMTP.";
        }

        $failures = [];
        if (! $outcome->incoming->successful) {
            $failures[] = "{$outcome->incomingProtocol}: {$outcome->incoming->summary}";
        }
        if (! $outcome->smtp->successful) {
            $failures[] = "SMTP: {$outcome->smtp->summary}";
        }

        return 'Connection test failed. '.implode(' ', $failures);
    }
}
