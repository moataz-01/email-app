<?php

namespace App\Services\Mail\OAuth;

/**
 * Mail providers that require OAuth 2.0 sign-in instead of a password. Values match `mail_accounts.provider`.
 */
enum OAuthProvider: string
{
    case Google = 'gmail';
    case Microsoft = 'microsoft';

    public function label(): string
    {
        return match ($this) {
            self::Google => 'Google',
            self::Microsoft => 'Microsoft',
        };
    }

    public function clientId(): ?string
    {
        return $this->configured('client_id');
    }

    /**
     * Google gives desktop clients a secret it documents as non-confidential; Microsoft public clients have none.
     */
    public function clientSecret(): ?string
    {
        return $this === self::Google ? $this->configured('client_secret') : null;
    }

    public function isConfigured(): bool
    {
        return $this->clientId() !== null;
    }

    public function authorizationUrl(): string
    {
        return match ($this) {
            self::Google => 'https://accounts.google.com/o/oauth2/v2/auth',
            self::Microsoft => "https://login.microsoftonline.com/{$this->tenant()}/oauth2/v2.0/authorize",
        };
    }

    public function tokenUrl(): string
    {
        return match ($this) {
            self::Google => 'https://oauth2.googleapis.com/token',
            self::Microsoft => "https://login.microsoftonline.com/{$this->tenant()}/oauth2/v2.0/token",
        };
    }

    /**
     * Mail access plus the identity claims that name the mailbox; nothing else.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return match ($this) {
            self::Google => ['openid', 'email', 'https://mail.google.com/'],
            self::Microsoft => [
                'openid', 'email', 'offline_access',
                'https://outlook.office.com/IMAP.AccessAsUser.All', 'https://outlook.office.com/SMTP.Send',
            ],
        };
    }

    /**
     * Google only returns a refresh token with offline access and fresh consent.
     *
     * @return array<string, string>
     */
    public function authorizationParameters(): array
    {
        return match ($this) {
            self::Google => ['access_type' => 'offline', 'prompt' => 'consent'],
            self::Microsoft => ['prompt' => 'select_account'],
        };
    }

    /**
     * Microsoft requires the scopes again when refreshing; Google does not accept them.
     */
    public function refreshRequestsScopes(): bool
    {
        return $this === self::Microsoft;
    }

    public function acceptsIssuer(string $issuer): bool
    {
        return match ($this) {
            self::Google => in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true),
            self::Microsoft => preg_match('#\Ahttps://login\.microsoftonline\.com/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/v2\.0\z#', $issuer) === 1,
        };
    }

    /**
     * Google marks addresses it has verified; Microsoft names the mailbox in `email` or the sign-in name.
     *
     * @param  array<string, mixed>  $claims
     */
    public function mailboxAddress(array $claims): ?string
    {
        $address = match ($this) {
            self::Google => ($claims['email_verified'] ?? false) === true ? ($claims['email'] ?? null) : null,
            self::Microsoft => $claims['email'] ?? $claims['preferred_username'] ?? null,
        };

        return is_string($address) && strlen($address) <= 255 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false
            ? strtolower($address) : null;
    }

    /** @return array{host: string, port: int, encryption: string} */
    public function imapServer(): array
    {
        return match ($this) {
            self::Google => ['host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'tls'],
            self::Microsoft => ['host' => 'outlook.office365.com', 'port' => 993, 'encryption' => 'tls'],
        };
    }

    /** @return array{host: string, port: int, encryption: string} */
    public function smtpServer(): array
    {
        return match ($this) {
            self::Google => ['host' => 'smtp.gmail.com', 'port' => 465, 'encryption' => 'tls'],
            self::Microsoft => ['host' => 'smtp.office365.com', 'port' => 587, 'encryption' => 'starttls'],
        };
    }

    private function tenant(): string
    {
        $tenant = $this->configured('tenant') ?? 'common';

        return preg_match('/\A[A-Za-z0-9.-]{1,64}\z/', $tenant) === 1 ? $tenant : 'common';
    }

    private function configured(string $key): ?string
    {
        $value = config("services.{$this->configKey()}.{$key}");

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function configKey(): string
    {
        return match ($this) {
            self::Google => 'google',
            self::Microsoft => 'microsoft',
        };
    }
}
