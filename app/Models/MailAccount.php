<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\MailAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string|null $imap_host
 * @property int|null $imap_port
 * @property string|null $imap_encryption
 * @property string|null $imap_username
 * @property string|null $smtp_host
 * @property int|null $smtp_port
 * @property string|null $smtp_encryption
 * @property string|null $smtp_username
 * @property string|null $pop3_host
 * @property int|null $pop3_port
 * @property string|null $pop3_encryption
 * @property string|null $pop3_username
 * @property int|null $pop3_delete_after_days
 * @property CarbonImmutable|null $last_synced_at
 * @property CarbonImmutable|null $last_sync_requested_at
 */
#[Fillable(['provider', 'name', 'email', 'credential_reference', 'status', 'last_synced_at', 'imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_status', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_status', 'pop3_host', 'pop3_port', 'pop3_encryption', 'pop3_username', 'pop3_status', 'pop3_delete_after_days', 'last_connection_tested_at', 'sync_status', 'sync_error', 'last_sync_requested_at'])]
#[Hidden(['credential_reference', 'legacy_user_id'])]
class MailAccount extends Model
{
    /** @use HasFactory<MailAccountFactory> */
    use HasFactory;

    /** Providers whose incoming mail is read over IMAP. */
    private const IMAP_PROVIDERS = ['imap_smtp', 'gmail', 'microsoft'];

    /** Providers whose incoming mail is downloaded over POP3. */
    private const POP3_PROVIDERS = ['pop3_smtp'];

    /** Providers that authorize through OAuth sign-in instead of a stored password. */
    private const OAUTH_PROVIDERS = ['gmail', 'microsoft'];

    public function usesImap(): bool
    {
        return in_array($this->provider, self::IMAP_PROVIDERS, true);
    }

    public function usesPop3(): bool
    {
        return in_array($this->provider, self::POP3_PROVIDERS, true);
    }

    public function usesOAuth(): bool
    {
        return in_array($this->provider, self::OAUTH_PROVIDERS, true);
    }

    /** The protocol that brings in this account's mail: imap, pop3, or null for sample accounts. */
    public function incomingProtocol(): ?string
    {
        return match (true) {
            $this->status === 'demo' => null,
            $this->usesPop3() => 'pop3',
            $this->usesImap() => 'imap',
            default => null,
        };
    }

    /**
     * Only password-based IMAP and POP3 accounts have server settings to edit; samples and sign-in accounts do not.
     */
    public function hasEditableServerSettings(): bool
    {
        return $this->incomingProtocol() !== null && ! $this->usesOAuth();
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function usingImap(Builder $query): void
    {
        $query->whereIn('provider', self::IMAP_PROVIDERS);
    }

    /**
     * Accounts that download mail from a server, over IMAP or POP3.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function syncable(Builder $query): void
    {
        $query->whereIn('provider', [...self::IMAP_PROVIDERS, ...self::POP3_PROVIDERS])->where('status', '!=', 'demo');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'last_synced_at' => 'immutable_datetime',
            'last_connection_tested_at' => 'immutable_datetime',
            'last_sync_requested_at' => 'immutable_datetime',
            'imap_port' => 'integer',
            'smtp_port' => 'integer',
            'pop3_port' => 'integer',
            'pop3_delete_after_days' => 'integer',
        ];
    }

    /** @return HasMany<Mailbox, $this> */
    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class, 'mail_account_id');
    }

    /** @return HasMany<MailMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class, 'mail_account_id');
    }

    /** @return HasMany<MailThread, $this> */
    public function threads(): HasMany
    {
        return $this->hasMany(MailThread::class, 'mail_account_id');
    }

    /** @return HasMany<MailSyncState, $this> */
    public function syncStates(): HasMany
    {
        return $this->hasMany(MailSyncState::class, 'mail_account_id');
    }

    /** @return HasMany<MailPendingChange, $this> */
    public function pendingChanges(): HasMany
    {
        return $this->hasMany(MailPendingChange::class, 'mail_account_id');
    }
}
