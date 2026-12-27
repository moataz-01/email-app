<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

function migrateProviderUpgradeDatabase(): object
{
    config(['database.connections.provider_upgrade' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
    ]]);
    DB::setDefaultConnection('provider_upgrade');
    Artisan::call('migrate', ['--force' => true]);

    return require database_path('migrations/2026_12_13_101212_widen_mail_account_providers.php');
}

test('widening account providers keeps cached mail and accepts POP3 and sign-in providers', function () {
    $originalConnection = DB::getDefaultConnection();

    try {
        $migration = migrateProviderUpgradeDatabase();
        $migration->down();
        $accountId = DB::table('mail_accounts')->insertGetId(['provider' => 'imap_smtp', 'name' => 'Work', 'email' => 'work@example.test']);
        $messageId = DB::table('mail_messages')->insertGetId([
            'mail_account_id' => $accountId, 'provider_id' => 'cached-message', 'received_at' => '2026-09-01 12:00:00',
        ]);
        DB::table('mail_message_bodies')->insert(['mail_message_id' => $messageId, 'text' => 'Keep this cached message.']);

        $migration->up();

        expect(DB::table('mail_messages')->where('id', $messageId)->value('mail_account_id'))->toBe($accountId);
        expect(DB::table('mail_message_bodies')->value('text'))->toBe('Keep this cached message.');
        foreach (['pop3_smtp', 'gmail', 'microsoft'] as $provider) {
            DB::table('mail_accounts')->insert(['provider' => $provider, 'name' => $provider, 'email' => 'new@example.test']);
        }
        expect(DB::table('mail_accounts')->count())->toBe(4);
        expect(fn () => DB::table('mail_accounts')->insert(['provider' => 'exchange', 'name' => 'Unknown', 'email' => 'x@example.test']))
            ->toThrow(QueryException::class);
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('provider_upgrade');
    }
});

test('rolling back provider types refuses while accounts use the new types', function () {
    $originalConnection = DB::getDefaultConnection();

    try {
        $migration = migrateProviderUpgradeDatabase();
        DB::table('mail_accounts')->insert(['provider' => 'pop3_smtp', 'name' => 'Home', 'email' => 'home@example.test']);

        expect(fn () => $migration->down())->toThrow(RuntimeException::class);

        expect(DB::table('mail_accounts')->value('provider'))->toBe('pop3_smtp');
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('provider_upgrade');
    }
});
