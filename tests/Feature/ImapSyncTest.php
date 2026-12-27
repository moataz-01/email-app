<?php

use App\Actions\Mail\SyncImapMailbox;
use App\Contracts\CredentialCipher;
use App\Jobs\PushMailChangesJob;
use App\Jobs\SyncImapAccountJob;
use App\Jobs\SyncImapMailboxJob;
use App\Jobs\SyncPop3AccountJob;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Models\MailPendingChange;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use App\Services\Mail\Imap\Exceptions\ImapTimeoutException;
use App\Services\Mail\Imap\ImapMessageParser;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCredentialCipher;
use Tests\Fakes\ScriptedImapSocket;

function configuredImapAccount(): MailAccount
{
    $account = MailAccount::factory()->create([
        'imap_host' => 'imap.example.test', 'imap_port' => 993,
        'imap_encryption' => 'tls', 'imap_username' => 'alice',
    ]);
    app(CredentialStore::class)->put($account, ['imap_password' => 'secret']);

    return $account;
}

function syncSocket(string $epoch, string $raw): ScriptedImapSocket
{
    return new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY {$epoch}] valid\r\n", "* OK [UIDNEXT 2] next\r\n", "a3 OK examine\r\n",
        "* SEARCH 1\r\n", "a4 OK search\r\n",
        '* 1 FETCH (UID 1 FLAGS (\\Seen) RFC822.SIZE '.strlen($raw).' BODY[] {'.strlen($raw)."}\r\n",
        $raw, ")\r\n", "a5 OK fetch\r\n",
    ]);
}

function scanSocket(string $epoch, ?string $flagsResponse): ScriptedImapSocket
{
    $responses = [
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY {$epoch}] valid\r\n", "* OK [UIDNEXT 2] next\r\n", "a3 OK examine\r\n",
    ];
    if ($flagsResponse !== null) {
        $responses[] = $flagsResponse;
    }
    $responses[] = "a4 OK fetch\r\n";

    return new ScriptedImapSocket($responses);
}

/** @param list<int> $searchUids @param list<int> $fetchUids */
function batchSocket(array $searchUids, array $fetchUids, string $body = 'Body'): ScriptedImapSocket
{
    $responses = [
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 7] next\r\n", "a3 OK examine\r\n",
        '* SEARCH '.implode(' ', $searchUids)."\r\n", "a4 OK search\r\n",
    ];
    foreach ($fetchUids as $index => $uid) {
        $raw = "From: Alice <alice@example.test>\r\nSubject: Message {$uid}\r\n\r\n{$body}";
        $responses[] = "* 1 FETCH (UID {$uid} FLAGS () RFC822.SIZE ".strlen($raw).' BODY[] {'.strlen($raw)."}\r\n";
        $responses[] = $raw;
        $responses[] = ")\r\n";
        $responses[] = 'a'.($index + 5)." OK fetch\r\n";
    }

    return new ScriptedImapSocket($responses);
}

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
});

test('sync request queues work without contacting the IMAP server or exposing credentials', function () {
    Queue::fake();
    $account = configuredImapAccount();

    $response = $this->post('/mail/sync', ['account' => $account->id]);

    $response->assertRedirect()->assertSessionHasNoErrors();
    Queue::assertPushed(SyncImapAccountJob::class, 1);
    expect($account->fresh()->sync_status)->toBe('queued');
    expect($response->getContent())->not->toContain('secret');
});

test('periodic sync only queues accounts due for refresh', function () {
    Queue::fake();
    $fresh = configuredImapAccount();
    $fresh->update(['last_sync_requested_at' => now(), 'sync_status' => 'synced']);
    $stale = configuredImapAccount();
    $stale->update(['last_sync_requested_at' => now()->subMinutes(6), 'sync_status' => 'synced']);

    $this->artisan('mail:sync-due')->assertSuccessful();

    Queue::assertPushed(SyncImapAccountJob::class, fn (SyncImapAccountJob $job): bool => $job->accountId === $stale->id);
    Queue::assertPushed(SyncImapAccountJob::class, 1);
    expect($fresh->fresh()->sync_status)->toBe('synced')
        ->and($stale->fresh()->sync_status)->toBe('queued');
});

test('manual and periodic sync queue POP3 work, not IMAP work, for POP3 accounts', function (bool $manual) {
    Queue::fake();
    $account = MailAccount::factory()->pop3()->create();

    if ($manual) {
        $this->post('/mail/sync', ['account' => $account->id])->assertRedirect();
    } else {
        $this->artisan('mail:sync-due')->assertSuccessful();
    }

    Queue::assertPushed(SyncPop3AccountJob::class, fn (SyncPop3AccountJob $job): bool => $job->accountId === $account->id);
    Queue::assertNotPushed(SyncImapAccountJob::class);
    expect($account->fresh()->sync_status)->toBe('queued');
})->with([
    'manual' => [true],
    'periodic' => [false],
]);

test('account discovery creates selectable folders and queues mailbox work', function () {
    Queue::fake();
    $account = configuredImapAccount();
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n",
        "* LIST (\\Sent) \"/\" \"Sent\"\r\n",
        "* LIST (\\Noselect) \"/\" \"Parent\"\r\n",
        "a3 OK list\r\n",
    ]);

    (new SyncImapAccountJob($account->id))->handle(
        app(MailServerConnections::class), new RawImapClient($socket),
    );

    expect($account->mailboxes()->count())->toBe(2)
        ->and($account->mailboxes()->where('kind', 'inbox')->exists())->toBeTrue()
        ->and($account->mailboxes()->where('kind', 'sent')->exists())->toBeTrue()
        ->and($account->fresh()->sync_status)->toBe('syncing');
    Queue::assertPushed(SyncImapMailboxJob::class, 2);
});

test('an empty folder listing cannot erase an existing cached mailbox', function () {
    Queue::fake();
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create();
    $message = MailMessage::factory()->for($account, 'account')->create();
    $mailbox->messages()->attach($message, ['mail_account_id' => $account->id]);
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "a3 OK list\r\n",
    ]);

    expect(fn () => (new SyncImapAccountJob($account->id))->handle(
        app(MailServerConnections::class), new RawImapClient($socket),
    ))->toThrow(ImapProtocolException::class);
    $this->assertModelExists($mailbox);
    $this->assertModelExists($message);
});

test('initial mailbox import persists a UID-scoped message and plain-text body', function () {
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create([
        'provider_id' => 'INBOX', 'name' => 'INBOX', 'kind' => 'inbox',
    ]);
    $raw = "From: Alice <alice@example.test>\r\nSubject: Hello\r\nDate: Sun, 27 Sep 2026 10:00:00 +0000\r\n\r\nHello world";
    $sync = new SyncImapMailbox(
        app(MailServerConnections::class),
        new RawImapClient(syncSocket('7', $raw)),
        new ImapMessageParser,
    );

    expect($sync->handle($mailbox))->toBeTrue();
    $message = $account->messages()->firstOrFail();
    expect($message->subject)->toBe('Hello')
        ->and($message->body->text)->toBe('Hello world')
        ->and($message->is_read)->toBeTrue()
        ->and($mailbox->messages()->firstOrFail()->pivot->uid)->toBe('1')
        ->and($account->syncStates()->firstOrFail()->uid_validity)->toBe('7');
});

test('bounded imports resume across jobs without repeating the first batch', function () {
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create([
        'provider_id' => 'INBOX', 'name' => 'INBOX', 'kind' => 'inbox',
    ]);
    $sync = fn (ScriptedImapSocket $socket): bool => (new SyncImapMailbox(
        app(MailServerConnections::class), new RawImapClient($socket), new ImapMessageParser,
    ))->handle($mailbox);

    expect($sync(batchSocket([1, 2, 3, 4, 5, 6], [6, 5, 4, 3, 2])))->toBeTrue();
    expect($account->messages()->count())->toBe(5)
        ->and(json_decode($account->syncStates()->firstOrFail()->cursor, true)['backfill'])->toBe(1);

    expect($sync(batchSocket([1], [1])))->toBeTrue();
    expect($account->messages()->count())->toBe(6)
        ->and($account->messages()->pluck('provider_id')->unique()->count())->toBe(6)
        ->and(json_decode($account->syncStates()->firstOrFail()->cursor, true)['backfill'])->toBe(0);
});

test('flag scan updates cached flags and a later scan removes expunged mail', function () {
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create([
        'provider_id' => 'INBOX', 'name' => 'INBOX', 'kind' => 'inbox',
    ]);
    $raw = "From: Alice <alice@example.test>\r\nSubject: Hello\r\n\r\nBody";
    $sync = fn (ScriptedImapSocket $socket): bool => (new SyncImapMailbox(
        app(MailServerConnections::class), new RawImapClient($socket), new ImapMessageParser,
    ))->handle($mailbox);

    expect($sync(syncSocket('7', $raw)))->toBeTrue();
    expect($sync(scanSocket('7', "* 1 FETCH (FLAGS (\\Flagged) UID 1)\r\n")))->toBeFalse();
    expect($account->messages()->firstOrFail()->is_read)->toBeFalse()
        ->and($account->messages()->firstOrFail()->is_starred)->toBeTrue()
        ->and($account->fresh()->sync_status)->toBe('synced');

    $state = $account->syncStates()->firstOrFail();
    $state->update(['cursor' => json_encode(['high' => 1, 'backfill' => 0, 'scan' => 1]), 'last_synced_at' => null]);
    expect($sync(scanSocket('7', null)))->toBeFalse();
    expect($account->messages()->count())->toBe(0);
});

test('UIDVALIDITY rollover removes the previous mailbox epoch before importing reused UIDs', function () {
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create([
        'provider_id' => 'INBOX', 'name' => 'INBOX', 'kind' => 'inbox',
    ]);
    $sync = fn (string $epoch, string $subject): bool => (new SyncImapMailbox(
        app(MailServerConnections::class),
        new RawImapClient(syncSocket($epoch, "From: Alice <alice@example.test>\r\nSubject: {$subject}\r\n\r\nBody")),
        new ImapMessageParser,
    ))->handle($mailbox);

    expect($sync('7', 'Old'))->toBeTrue();
    expect($sync('8', 'New'))->toBeTrue();
    expect($account->messages()->count())->toBe(1)
        ->and($account->messages()->firstOrFail()->subject)->toBe('New')
        ->and($account->syncStates()->firstOrFail()->uid_validity)->toBe('8');
});

test('a failed fetch during UIDVALIDITY rollover keeps the previous cached mail and cursor', function () {
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create([
        'provider_id' => 'INBOX', 'name' => 'INBOX', 'kind' => 'inbox',
    ]);
    $raw = "From: Alice <alice@example.test>\r\nSubject: Old\r\n\r\nBody";
    (new SyncImapMailbox(
        app(MailServerConnections::class), new RawImapClient(syncSocket('7', $raw)), new ImapMessageParser,
    ))->handle($mailbox);
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY 8] valid\r\n", "* OK [UIDNEXT 2] next\r\n", "a3 OK examine\r\n",
        "* SEARCH 1\r\n", "a4 OK search\r\n",
    ]);

    expect(fn () => (new SyncImapMailbox(
        app(MailServerConnections::class), new RawImapClient($socket), new ImapMessageParser,
    ))->handle($mailbox))->toThrow(ImapTimeoutException::class);
    expect($account->messages()->firstOrFail()->subject)->toBe('Old')
        ->and($account->syncStates()->firstOrFail()->uid_validity)->toBe('7');
});

test('sync preserves HTML-only mail source and binary attachments for offline reading and forwarding', function () {
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'INBOX', 'kind' => 'inbox']);
    $raw = "From: Alice <alice@example.test>\r\nMessage-ID: <parent@example.test>\r\nReferences: <root@example.test>\r\nContent-Type: multipart/mixed; boundary=parts\r\n\r\n"
        ."--parts\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<p>Hello café</p>\r\n"
        ."--parts\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=file.bin\r\nContent-Transfer-Encoding: base64\r\n\r\nAP8=\r\n--parts--\r\n";
    $sync = new SyncImapMailbox(app(MailServerConnections::class), new RawImapClient(syncSocket('7', $raw)), new ImapMessageParser);

    $sync->handle($mailbox);

    $message = $account->messages()->firstOrFail();
    expect($message->body->text)->toBe('Hello café');
    expect(base64_decode($message->body->raw))->toBe($raw);
    expect($message->body->references)->toBe(['root@example.test']);
    expect(base64_decode($message->attachments()->firstOrFail()->content))->toBe("\x00\xFF");
    expect($message->body->html)->toBe('<p>Hello café</p>');
});

test('the next sync upgrades older cached mail without duplicating messages or replacing attachment IDs', function () {
    Queue::fake([SyncImapMailboxJob::class]);
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'INBOX', 'name' => 'INBOX', 'kind' => 'inbox']);
    $message = MailMessage::factory()->for($account, 'account')->create(['provider_id' => "imap:{$mailbox->id}:7:1"]);
    $mailbox->messages()->attach($message, ['mail_account_id' => $account->id, 'uid' => '1', 'uid_validity' => '7']);
    $message->body()->create(['text' => null]);
    $attachment = $message->attachments()->create(['provider_id' => '3', 'filename' => 'file.bin', 'mime_type' => 'application/octet-stream', 'size' => 2]);
    $account->syncStates()->create(['mailbox_id' => $mailbox->id, 'scope' => 'mailbox:'.$mailbox->id, 'uid_validity' => '7', 'cursor' => '{"high":1,"backfill":0,"scan":0}']);
    $discovery = new ScriptedImapSocket([
        "* OK ready\r\n", "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n", "a3 OK list\r\n",
    ]);
    $raw = "Content-Type: multipart/mixed; boundary=parts\r\n\r\n--parts\r\nContent-Type: text/html\r\n\r\n<p>Recovered body</p>\r\n--parts\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=file.bin\r\nContent-Transfer-Encoding: base64\r\n\r\nAP8=\r\n--parts--\r\n";

    (new SyncImapAccountJob($account->id))->handle(app(MailServerConnections::class), new RawImapClient($discovery));
    (new SyncImapMailbox(app(MailServerConnections::class), new RawImapClient(syncSocket('7', $raw)), new ImapMessageParser))->handle($mailbox);

    expect($account->messages()->count())->toBe(1);
    expect($message->fresh()->body->text)->toBe('Recovered body');
    expect($message->attachments()->count())->toBe(1);
    expect(base64_decode($attachment->fresh()->content))->toBe("\x00\xFF");
    Queue::assertPushed(SyncImapMailboxJob::class, 1);
});

test('large messages stop the batch without skipping pending UIDs', function (array $cursor, int $firstUid, int $secondUid, string $cursorField, int $expectedCursor) {
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'INBOX', 'kind' => 'inbox']);
    $account->syncStates()->create(['mailbox_id' => $mailbox->id, 'scope' => 'mailbox:'.$mailbox->id, 'uid_validity' => '7', 'cursor' => json_encode($cursor)]);
    $sync = new SyncImapMailbox(app(MailServerConnections::class), new RawImapClient(batchSocket([1, 2], [$firstUid], str_repeat('x', 21 * 1024 * 1024))), new ImapMessageParser);

    $sync->handle($mailbox);

    expect($account->messages()->count())->toBe(1);
    $storedCursor = json_decode($account->syncStates()->firstOrFail()->cursor, true);
    expect($storedCursor[$cursorField])->toBe($expectedCursor);

    (new SyncImapMailbox(app(MailServerConnections::class), new RawImapClient(batchSocket([$secondUid], [$secondUid])), new ImapMessageParser))->handle($mailbox);

    expect($account->messages()->count())->toBe(2);
    expect($account->messages()->pluck('subject')->sort()->values()->all())->toBe(['Message 1', 'Message 2']);
})->with([
    'new mail' => [['high' => 0, 'backfill' => 0, 'scan' => 0], 1, 2, 'high', 1],
    'older mail' => [['high' => 6, 'backfill' => 6, 'scan' => 0], 2, 1, 'backfill', 1],
]);

test('the first sync downloads only the last 90 days and stops after three ranges of older mail', function () {
    $this->travelTo('2026-12-14 12:00:00');
    $account = configuredImapAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'INBOX', 'name' => 'INBOX', 'kind' => 'inbox']);
    $session = fn (array $responses): ScriptedImapSocket => new ScriptedImapSocket([
        "* OK ready\r\n", "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n", "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 1401] next\r\n", "a3 OK examine\r\n",
        ...$responses,
    ]);
    $fetched = function (int $uid, string $tag): array {
        $raw = "From: Alice <alice@example.test>\r\nSubject: Message {$uid}\r\n\r\nBody";

        return ["* 1 FETCH (UID {$uid} FLAGS () RFC822.SIZE ".strlen($raw).' BODY[] {'.strlen($raw)."}\r\n", $raw, ")\r\n", "{$tag} OK fetch\r\n"];
    };
    $sync = fn (ScriptedImapSocket $socket): bool => (new SyncImapMailbox(
        app(MailServerConnections::class), new RawImapClient($socket), new ImapMessageParser,
    ))->handle($mailbox);
    $searches = fn (ScriptedImapSocket $socket): array => array_values(array_filter(
        $socket->written, fn (string $command): bool => str_contains($command, 'UID SEARCH'),
    ));

    $first = $session(["* SEARCH 1300 1400\r\n", "a4 OK search\r\n", ...$fetched(1400, 'a5'), ...$fetched(1300, 'a6')]);
    expect($sync($first))->toBeTrue();
    expect($searches($first))->toBe(["a4 UID SEARCH UID 1201:1400 SINCE 15-Sep-2026\r\n"]);

    $older = $session([
        "* SEARCH\r\n", "a4 OK search\r\n", "* SEARCH 1100\r\n", "a5 OK search\r\n",
        "* SEARCH\r\n", "a6 OK search\r\n", "* SEARCH\r\n", "a7 OK search\r\n",
        "* SEARCH\r\n", "a8 OK search\r\n", "* SEARCH 700\r\n", "a9 OK search\r\n",
        "* SEARCH\r\n", "a10 OK search\r\n", "* SEARCH 500\r\n", "a11 OK search\r\n",
    ]);
    expect($sync($older))->toBeTrue();
    expect($searches($older))->toBe([
        "a4 UID SEARCH UID 1001:1200 SINCE 15-Sep-2026\r\n", "a5 UID SEARCH UID 1001:1200\r\n",
        "a6 UID SEARCH UID 801:1000 SINCE 15-Sep-2026\r\n", "a7 UID SEARCH UID 801:1000\r\n",
        "a8 UID SEARCH UID 601:800 SINCE 15-Sep-2026\r\n", "a9 UID SEARCH UID 601:800\r\n",
        "a10 UID SEARCH UID 401:600 SINCE 15-Sep-2026\r\n", "a11 UID SEARCH UID 401:600\r\n",
    ]);
    expect($account->messages()->pluck('subject')->sort()->values()->all())->toBe(['Message 1300', 'Message 1400'])
        ->and(json_decode($account->syncStates()->sole()->cursor, true)['backfill'])->toBe(0);

    $scan = $session(["a4 OK fetch\r\n"]);
    $sync($scan);
    expect($scan->written)->toContain("a4 UID FETCH 1300:1349 (UID FLAGS)\r\n");
});

test('the scheduler checks for due mail every minute and sends changes still waiting for the server', function () {
    Queue::fake();
    $account = configuredImapAccount();
    $account->update(['last_sync_requested_at' => now(), 'sync_status' => 'synced']);
    MailPendingChange::factory()->create(['mail_account_id' => $account->id]);
    $quiet = configuredImapAccount();

    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command, 'mail:sync-due'));
    $this->artisan('mail:sync-due')->assertSuccessful();

    expect($event?->expression)->toBe('* * * * *');
    Queue::assertPushed(PushMailChangesJob::class, fn (PushMailChangesJob $job): bool => $job->accountId === $account->id);
    Queue::assertPushed(PushMailChangesJob::class, 1);
    Queue::assertPushed(SyncImapAccountJob::class, fn (SyncImapAccountJob $job): bool => $job->accountId === $quiet->id);
});
