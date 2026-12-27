<?php

namespace App\Services\Mail;

use App\Exceptions\CredentialStorageUnavailable;
use App\Exceptions\MailAccessTokenUnavailable;
use App\Models\MailAccount;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\ConnectionTesting\ImapConnectionSettings;
use App\Services\Mail\ConnectionTesting\Pop3ConnectionSettings;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use App\Services\Mail\OAuth\MailAccessTokens;

/**
 * Connection settings for an account's own servers, signed in with its saved password or a current access token.
 */
class MailServerConnections
{
    public function __construct(private CredentialStore $credentials, private MailAccessTokens $tokens) {}

    /**
     * @throws CredentialStorageUnavailable
     * @throws MailAccessTokenUnavailable
     */
    public function imap(MailAccount $account): ImapConnectionSettings
    {
        if ($account->usesOAuth()) {
            return new ImapConnectionSettings(
                (string) $account->imap_host, (int) $account->imap_port, (string) $account->imap_encryption,
                (string) $account->imap_username, '', accessToken: $this->tokens->for($account),
            );
        }

        return new ImapConnectionSettings(
            (string) $account->imap_host, (int) $account->imap_port, (string) $account->imap_encryption,
            (string) $account->imap_username, $this->credentials->get($account)['imap_password'] ?? throw new CredentialStorageUnavailable,
        );
    }

    /**
     * @throws CredentialStorageUnavailable
     */
    public function pop3(MailAccount $account): Pop3ConnectionSettings
    {
        return new Pop3ConnectionSettings(
            (string) $account->pop3_host, (int) $account->pop3_port, (string) $account->pop3_encryption,
            (string) $account->pop3_username, $this->credentials->get($account)['pop3_password'] ?? throw new CredentialStorageUnavailable,
        );
    }

    /**
     * @throws CredentialStorageUnavailable
     * @throws MailAccessTokenUnavailable
     */
    public function smtp(MailAccount $account): SmtpConnectionSettings
    {
        if ($account->usesOAuth()) {
            return new SmtpConnectionSettings(
                (string) $account->smtp_host, (int) $account->smtp_port, (string) $account->smtp_encryption,
                (string) $account->smtp_username, '', accessToken: $this->tokens->for($account),
            );
        }

        return new SmtpConnectionSettings(
            (string) $account->smtp_host, (int) $account->smtp_port, (string) $account->smtp_encryption,
            (string) $account->smtp_username, $this->credentials->get($account)['smtp_password'] ?? throw new CredentialStorageUnavailable,
        );
    }
}
