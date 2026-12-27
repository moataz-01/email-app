<?php

namespace App\Actions\Mail;

use App\Models\MailAccount;
use App\Services\Credentials\CredentialStore;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ConfigureMailAccount
{
    /** Settings whose change makes the last connection test meaningless. */
    private const CONNECTION_SETTINGS = [
        'imap_host', 'imap_port', 'imap_encryption', 'imap_username',
        'pop3_host', 'pop3_port', 'pop3_encryption', 'pop3_username',
        'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username',
    ];

    private const PASSWORDS = ['imap_password', 'pop3_password', 'smtp_password'];

    public function __construct(private CredentialStore $credentials) {}

    /**
     * Create an IMAP or POP3 account, as `incoming_protocol` says, and store its two passwords.
     *
     * @param  array<string, mixed>  $settings
     */
    public function create(#[\SensitiveParameter] array $settings): MailAccount
    {
        $incoming = ($settings['incoming_protocol'] ?? 'imap') === 'pop3' ? 'pop3' : 'imap';

        return DB::transaction(function () use ($settings, $incoming): MailAccount {
            $account = MailAccount::query()->create([
                ...Arr::except($settings, [...self::PASSWORDS, 'incoming_protocol']),
                'provider' => $incoming === 'pop3' ? 'pop3_smtp' : 'imap_smtp', 'status' => 'not_connected',
            ]);
            $this->credentials->put($account, [
                "{$incoming}_password" => $settings["{$incoming}_password"], 'smtp_password' => $settings['smtp_password'],
            ]);

            return $account;
        });
    }

    /**
     * Save edited settings. Blank passwords keep the saved ones; a new password replaces only its own.
     *
     * @param  array<string, mixed>  $settings
     */
    public function update(MailAccount $account, #[\SensitiveParameter] array $settings): MailAccount
    {
        $newPasswords = array_filter(
            Arr::only($settings, self::PASSWORDS),
            fn (mixed $password): bool => is_string($password) && $password !== '',
        );

        return DB::transaction(function () use ($account, $settings, $newPasswords): MailAccount {
            $account->fill(Arr::except($settings, [...self::PASSWORDS, 'incoming_protocol']));
            if ($newPasswords !== [] || $account->isDirty(self::CONNECTION_SETTINGS)) {
                $account->fill([
                    'status' => 'not_connected', 'imap_status' => null, 'pop3_status' => null, 'smtp_status' => null,
                    'last_connection_tested_at' => null,
                ]);
            }
            $account->save();

            if ($newPasswords !== []) {
                $savedPasswords = count($newPasswords) === 2 ? [] : $this->credentials->get($account);
                $this->credentials->put($account, [...$savedPasswords, ...$newPasswords]);
            }

            return $account;
        });
    }
}
