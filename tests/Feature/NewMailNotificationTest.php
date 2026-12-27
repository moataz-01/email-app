<?php

use App\Contracts\CredentialCipher;
use App\Contracts\NewMailNotifier;
use App\Jobs\SyncImapMailboxJob;
use App\Jobs\SyncPop3AccountJob;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Models\MailSyncState;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\DesktopNewMailNotifier;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\Pop3\RawPop3Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCredentialCipher;
use Tests\Fakes\FakeNewMailNotifier;
use Tests\Fakes\ScriptedImapSocket;

beforeEach(function () {
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
    $this->notifier = new FakeNewMailNotifier;
    $this->instance(NewMailNotifier::class, $this->notifier);
    Queue::fake([SyncImapMailboxJob::class, SyncPop3AccountJob::class]);
});

/**
 * An IMAP folder whose earlier sync finished, and a session that brings in one new message (UID 2).
 *
 * @return array{0: Mailbox, 1: ScriptedImapSocket}
 */
function folderWithNewMail(?string $previousSync, string $kind = 'inbox', string $flags = ''): array
{
    $account = MailAccount::factory()->create([
        'imap_host' => 'imap.example.test', 'imap_port' => 993, 'imap_encryption' => 'tls', 'imap_username' => 'alice',
        'last_synced_at' => $previousSync,
    ]);
    app(CredentialStore::class)->put($account, ['imap_password' => 'secret']);
    $mailbox = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'INBOX', 'kind' => $kind]);
    MailSyncState::query()->create([
        'mail_account_id' => $account->id, 'mailbox_id' => $mailbox->id, 'scope' => 'mailbox:'.$mailbox->id,
        'uid_validity' => '7', 'cursor' => json_encode(['high' => 1, 'backfill' => 0, 'scan' => 0, 'mime_version' => 1]),
    ]);
    $raw = "From: Bob <bob@example.test>\r\nSubject: Lunch?\r\n\r\nAt noon";

    return [$mailbox, new ScriptedImapSocket([
        "* OK ready\r\n", "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n", "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 3] next\r\n", "a3 OK examine\r\n",
        "* SEARCH 2\r\n", "a4 OK search\r\n",
        "* 1 FETCH (UID 2 FLAGS ({$flags}) RFC822.SIZE ".strlen($raw).' BODY[] {'.strlen($raw)."}\r\n", $raw, ")\r\n", "a5 OK fetch\r\n",
    ])];
}

test('unread Inbox mail that arrives after a finished sync is announced once for its account', function () {
    [$mailbox, $socket] = folderWithNewMail(now()->subMinutes(5)->toDateTimeString());
    $this->instance(RawImapClient::class, new RawImapClient($socket));

    app()->call([new SyncImapMailboxJob($mailbox->id), 'handle']);

    $message = MailMessage::query()->sole();
    expect($message->subject)->toBe('Lunch?')
        ->and($this->notifier->notifications)->toBe([['account' => $mailbox->mail_account_id, 'count' => 1, 'latest' => $message->id]]);
});

test('nothing is announced for a first sync, mail already read, or mail outside the Inbox', function (?string $previousSync, string $kind, string $flags) {
    [$mailbox, $socket] = folderWithNewMail($previousSync, $kind, $flags);
    $this->instance(RawImapClient::class, new RawImapClient($socket));

    app()->call([new SyncImapMailboxJob($mailbox->id), 'handle']);

    expect(MailMessage::query()->count())->toBe(1)
        ->and($this->notifier->notifications)->toBe([]);
})->with([
    'first sync' => [null, 'inbox', ''],
    'already read elsewhere' => ['2026-12-14 08:00:00', 'inbox', '\\Seen'],
    'another folder' => ['2026-12-14 08:00:00', 'archive', ''],
]);

test('POP3 accounts announce the new mail of a finished download', function () {
    $account = MailAccount::factory()->pop3()->create(['pop3_username' => 'alice', 'last_synced_at' => now()->subMinutes(5)]);
    app(CredentialStore::class)->put($account, ['pop3_password' => 'pop3-secret', 'smtp_password' => 'smtp-secret']);
    $message = fn (string $subject): array => [
        "+OK message follows\r\n", "From: Bob <bob@example.test>\r\n", "Subject: {$subject}\r\n", "\r\n", "Body\r\n", ".\r\n",
    ];
    $this->instance(RawPop3Client::class, new RawPop3Client(new ScriptedImapSocket([
        "+OK ready\r\n", "+OK\r\n", "USER\r\n", "UIDL\r\n", ".\r\n", "+OK\r\n", "+OK logged in\r\n",
        "+OK\r\n", "1 uid-a\r\n", "2 uid-b\r\n", ".\r\n", "+OK\r\n", "1 200\r\n", "2 200\r\n", ".\r\n",
        ...$message('Second'), ...$message('First'), "+OK bye\r\n",
    ])));

    app()->call([new SyncPop3AccountJob($account->id), 'handle']);

    expect($this->notifier->notifications)->toHaveCount(1)
        ->and($this->notifier->notifications[0]['count'])->toBe(2)
        ->and($this->notifier->notifications[0]['account'])->toBe($account->id);
});

test('the desktop app shows a system notification with the sender and subject', function () {
    Http::fake();
    config(['nativephp-internal.running' => true, 'nativephp-internal.api_url' => 'http://127.0.0.1:4000/api/']);
    $account = MailAccount::factory()->create(['name' => 'Work']);
    $latest = MailMessage::factory()->for($account, 'account')->create(['from_name' => 'Bob', 'subject' => 'Lunch?']);

    app(DesktopNewMailNotifier::class)->notify($account, 1, $latest);
    app(DesktopNewMailNotifier::class)->notify($account, 3, $latest);

    Http::assertSentInOrder([
        fn ($request): bool => $request->url() === 'http://127.0.0.1:4000/api/notification' && $request['title'] === 'Bob' && $request['body'] === 'Lunch?',
        fn ($request): bool => $request['title'] === 'Work' && $request['body'] === '3 new messages',
    ]);
});

test('the browser workspace shows no system notifications', function () {
    Http::fake();
    $account = MailAccount::factory()->create();

    app(DesktopNewMailNotifier::class)->notify($account, 1, MailMessage::factory()->for($account, 'account')->create());

    Http::assertNothingSent();
});
