<?php

use App\Actions\Mail\SyncPop3Mailbox;
use App\Contracts\CredentialCipher;
use App\Jobs\SyncPop3AccountJob;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\Imap\Exceptions\ImapTimeoutException;
use App\Services\Mail\Pop3\Exceptions\Pop3MailboxBusyException;
use App\Services\Mail\Pop3\RawPop3Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeCredentialCipher;
use Tests\Fakes\ScriptedImapSocket;

function configuredPop3Account(array $attributes = []): MailAccount
{
    $account = MailAccount::factory()->pop3()->create(['pop3_username' => 'alice', ...$attributes]);
    app(CredentialStore::class)->put($account, ['pop3_password' => 'pop3-secret', 'smtp_password' => 'smtp-secret']);

    return $account;
}

/**
 * A logged-in POP3 session that lists the server's messages, then answers with the given replies.
 *
 * @param  array<int, string|array{uid: string, size: int}>  $server  unique IDs (and sizes) by message number
 * @param  list<string>  $replies
 */
function pop3SyncSocket(array $server, array $replies): ScriptedImapSocket
{
    $uniqueIds = [];
    $sizes = [];
    foreach ($server as $number => $message) {
        $uniqueIds[] = "{$number} ".(is_array($message) ? $message['uid'] : $message)."\r\n";
        $sizes[] = "{$number} ".(is_array($message) ? $message['size'] : 200)."\r\n";
    }

    return new ScriptedImapSocket([
        "+OK ready\r\n", "+OK\r\n", "USER\r\n", "UIDL\r\n", ".\r\n", "+OK\r\n", "+OK logged in\r\n",
        "+OK\r\n", ...$uniqueIds, ".\r\n",
        "+OK\r\n", ...$sizes, ".\r\n",
        ...$replies,
    ]);
}

/** @return list<string> */
function retrReply(string $subject): array
{
    return [
        "+OK message follows\r\n",
        "From: Alice <alice@example.test>\r\n", "Subject: {$subject}\r\n", "Date: Mon, 07 Dec 2026 10:00:00 +0000\r\n",
        "\r\n", "Body of {$subject}\r\n", ".\r\n",
    ];
}

function syncPop3(MailAccount $account, ScriptedImapSocket $socket): bool
{
    app()->instance(RawPop3Client::class, new RawPop3Client($socket));

    return app(SyncPop3Mailbox::class)->handle($account->fresh());
}

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
});

test('the first sync downloads every message, newest first, into a local inbox and keeps the server copies', function () {
    $account = configuredPop3Account();
    $socket = pop3SyncSocket([1 => 'uid-a', 2 => 'uid-b', 3 => 'uid-c'], [
        ...retrReply('Newest'), ...retrReply('Middle'), ...retrReply('Oldest'), "+OK bye\r\n",
    ]);

    expect(syncPop3($account, $socket))->toBeFalse();

    expect(array_slice($socket->written, 3))->toBe(["UIDL\r\n", "LIST\r\n", "RETR 3\r\n", "RETR 2\r\n", "RETR 1\r\n", "QUIT\r\n"])
        ->and($socket->written[2])->toBe("PASS pop3-secret\r\n");
    $inbox = $account->mailboxes()->sole();
    expect($inbox->only(['provider_id', 'name', 'kind']))->toBe(['provider_id' => 'INBOX', 'name' => 'Inbox', 'kind' => 'inbox']);
    $message = MailMessage::query()->where('provider_id', 'pop3:uid-c')->sole();
    expect($message->subject)->toBe('Newest')
        ->and($message->is_read)->toBeFalse()
        ->and($message->body->text)->toContain('Body of Newest')
        ->and(DB::table('mailbox_messages')->where('mail_message_id', $message->id)->first())
        ->mailbox_id->toBe($inbox->id)->uid->toBeNull()->uid_validity->toBeNull();
    expect($account->messages()->pluck('provider_id')->sort()->values()->all())->toBe(['pop3:uid-a', 'pop3:uid-b', 'pop3:uid-c']);
    $account->refresh();
    expect($account->sync_status)->toBe('synced')
        ->and($account->last_synced_at)->not->toBeNull()
        ->and($account->sync_error)->toBeNull();
});

test('later syncs download only new mail and keep mail that has left the server', function () {
    $account = configuredPop3Account();
    syncPop3($account, pop3SyncSocket([1 => 'uid-a', 2 => 'uid-b'], [...retrReply('B'), ...retrReply('A'), "+OK bye\r\n"]));
    $socket = pop3SyncSocket([1 => 'uid-b', 2 => 'uid-c'], [...retrReply('C'), "+OK bye\r\n"]);

    syncPop3($account, $socket);

    expect(array_values(array_filter($socket->written, fn (string $command): bool => str_starts_with($command, 'RETR'))))->toBe(["RETR 2\r\n"]);
    expect($account->messages()->pluck('provider_id')->sort()->values()->all())->toBe(['pop3:uid-a', 'pop3:uid-b', 'pop3:uid-c']);
});

test('large mailboxes download in bounded batches that continue in the background', function () {
    Queue::fake();
    $account = configuredPop3Account();
    $server = array_combine(range(1, 25), array_map(fn (int $number): string => "uid-{$number}", range(1, 25)));
    $firstBatch = array_merge(...array_map(fn (int $number): array => retrReply("Message {$number}"), range(25, 6)));
    app()->instance(RawPop3Client::class, new RawPop3Client(pop3SyncSocket($server, [...$firstBatch, "+OK bye\r\n"])));

    app()->call([new SyncPop3AccountJob($account->id), 'handle']);

    Queue::assertPushed(SyncPop3AccountJob::class, fn (SyncPop3AccountJob $job): bool => $job->accountId === $account->id);
    expect($account->messages()->count())->toBe(20)
        ->and($account->fresh()->sync_status)->toBe('syncing');

    $secondBatch = array_merge(...array_map(fn (int $number): array => retrReply("Message {$number}"), range(5, 1)));
    app()->instance(RawPop3Client::class, new RawPop3Client(pop3SyncSocket($server, [...$secondBatch, "+OK bye\r\n"])));
    app()->call([new SyncPop3AccountJob($account->id), 'handle']);

    Queue::assertPushed(SyncPop3AccountJob::class, 1);
    expect($account->messages()->count())->toBe(25)
        ->and($account->fresh()->sync_status)->toBe('synced');
});

test('messages over the download limit are skipped without stopping sync', function () {
    $account = configuredPop3Account();
    $socket = pop3SyncSocket([1 => 'uid-small', 2 => ['uid' => 'uid-huge', 'size' => RawPop3Client::MAX_MESSAGE_BYTES + 1]], [
        ...retrReply('Small'), "+OK bye\r\n",
    ]);

    expect(syncPop3($account, $socket))->toBeFalse();

    expect($socket->written)->not->toContain("RETR 2\r\n")
        ->and($account->messages()->pluck('provider_id')->all())->toBe(['pop3:uid-small'])
        ->and($account->fresh()->sync_status)->toBe('synced');
});

test('server copies are removed only after Letter has kept them for the chosen number of days', function () {
    $account = configuredPop3Account(['pop3_delete_after_days' => 14]);
    syncPop3($account, pop3SyncSocket([1 => 'uid-old', 2 => 'uid-recent'], [...retrReply('Recent'), ...retrReply('Old'), "+OK bye\r\n"]));
    MailMessage::query()->where('provider_id', 'pop3:uid-old')->update(['created_at' => now()->subDays(15)]);
    MailMessage::query()->where('provider_id', 'pop3:uid-recent')->update(['created_at' => now()->subDays(13)]);
    $socket = pop3SyncSocket([1 => 'uid-old', 2 => 'uid-recent', 3 => 'uid-new'], [
        ...retrReply('New'), "+OK marked\r\n", "+OK bye\r\n",
    ]);

    syncPop3($account, $socket);

    expect(array_slice($socket->written, -3))->toBe(["RETR 3\r\n", "DELE 1\r\n", "QUIT\r\n"])
        ->and($socket->written)->not->toContain("DELE 2\r\n")->not->toContain("DELE 3\r\n");
    expect($account->messages()->count())->toBe(3);
});

test('messages already saved are kept when the connection drops partway through a batch', function () {
    $account = configuredPop3Account();
    $socket = pop3SyncSocket([1 => 'uid-a', 2 => 'uid-b'], retrReply('B'));

    expect(fn () => syncPop3($account, $socket))->toThrow(ImapTimeoutException::class);

    expect($account->messages()->pluck('provider_id')->all())->toBe(['pop3:uid-b'])
        ->and($socket->closed)->toBeTrue();
});

test('a failed POP3 sync tells the user why without provider text', function (Throwable $exception, string $message) {
    $account = configuredPop3Account(['sync_status' => 'syncing']);

    (new SyncPop3AccountJob($account->id))->failed($exception);

    expect($account->fresh())->sync_status->toBe('failed')->sync_error->toBe($message);
})->with([
    'mailbox in use' => [new Pop3MailboxBusyException, 'Could not download mail over POP3. The server is busy, or the mailbox is open in another app. Try again in a few minutes.'],
    'anything else' => [new RuntimeException('raw provider text'), 'Could not download mail over POP3. Check the account connection and try again.'],
]);

test('downloaded POP3 mail appears in the unified inbox', function () {
    $account = configuredPop3Account();
    syncPop3($account, pop3SyncSocket([1 => 'uid-a'], [...retrReply('Welcome'), "+OK bye\r\n"]));

    $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('messages.data', 1)->where('messages.data.0.subject', 'Welcome'));
});

test('mail deleted for good in Letter is not downloaded again and leaves the server only when Letter removes copies', function (?int $removeAfterDays, array $expectedDeletions) {
    $account = configuredPop3Account(['pop3_delete_after_days' => $removeAfterDays]);
    DB::table('mail_deleted_messages')->insert([
        ['mail_account_id' => $account->id, 'provider_id' => 'pop3:uid-gone', 'created_at' => now(), 'updated_at' => now()],
        ['mail_account_id' => $account->id, 'provider_id' => 'pop3:uid-left-server', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $socket = pop3SyncSocket([1 => 'uid-gone', 2 => 'uid-new'], [
        ...retrReply('New'), ...array_map(fn (): string => "+OK marked\r\n", $expectedDeletions), "+OK bye\r\n",
    ]);

    syncPop3($account, $socket);

    expect(array_values(array_filter($socket->written, fn (string $command): bool => str_starts_with($command, 'RETR') || str_starts_with($command, 'DELE'))))
        ->toBe(["RETR 2\r\n", ...$expectedDeletions]);
    expect($account->messages()->pluck('provider_id')->all())->toBe(['pop3:uid-new'])
        ->and(DB::table('mail_deleted_messages')->where('mail_account_id', $account->id)->pluck('provider_id')->all())->toBe(['pop3:uid-gone']);
})->with([
    'copies kept on the server' => [null, []],
    'copies removed after 30 days' => [30, ["DELE 1\r\n"]],
]);
