<?php

use App\Actions\Mail\PushMailChanges;
use App\Actions\Mail\SyncImapMailbox;
use App\Contracts\CredentialCipher;
use App\Jobs\PushMailChangesJob;
use App\Jobs\SyncPop3AccountJob;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Models\MailPendingChange;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;
use App\Services\Mail\Imap\ImapMessageParser;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCredentialCipher;
use Tests\Fakes\ScriptedImapSocket;

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
    Queue::fake([PushMailChangesJob::class, SyncPop3AccountJob::class]);
});

function imapChangesAccount(): MailAccount
{
    $account = MailAccount::factory()->create([
        'imap_host' => 'imap.example.test', 'imap_port' => 993,
        'imap_encryption' => 'tls', 'imap_username' => 'alice',
    ]);
    app(CredentialStore::class)->put($account, ['imap_password' => 'secret']);

    return $account;
}

function accountFolder(MailAccount $account, string $name, string $kind = 'custom'): Mailbox
{
    return Mailbox::factory()->for($account, 'account')->create(['provider_id' => $name, 'name' => $name, 'kind' => $kind]);
}

/** @param array<string, mixed> $attributes */
function folderMessage(Mailbox $mailbox, ?string $uid, array $attributes = []): MailMessage
{
    $message = MailMessage::factory()->for($mailbox->account, 'account')->create([
        'provider_id' => $uid === null ? 'local:'.fake()->uuid() : "imap:{$mailbox->id}:7:{$uid}",
        'is_read' => false, 'is_starred' => false, ...$attributes,
    ]);
    $mailbox->messages()->attach($message, ['mail_account_id' => $mailbox->mail_account_id, 'uid' => $uid, 'uid_validity' => $uid === null ? null : '7']);

    return $message;
}

/** @return list<array{mailbox_id: int, uid: ?string}> */
function memberships(MailMessage $message): array
{
    return DB::table('mailbox_messages')->where('mail_message_id', $message->id)
        ->get(['mailbox_id', 'uid'])->map(fn ($row): array => ['mailbox_id' => $row->mailbox_id, 'uid' => $row->uid])->all();
}

/** @param list<string> $responses */
function pushSocket(array $responses): ScriptedImapSocket
{
    return new ScriptedImapSocket([
        "* OK ready\r\n",
        "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n",
        "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        ...$responses,
    ]);
}

test('read and star changes apply here at once and wait to be pushed to the IMAP server', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $unread = folderMessage($inbox, '5');
    $alreadyRead = folderMessage($inbox, '6', ['is_read' => true]);

    $this->post(route('mail.changes'), ['messages' => [$unread->id, $alreadyRead->id], 'action' => 'mark_read'])->assertRedirect();
    $this->post(route('mail.changes'), ['messages' => [$unread->id], 'action' => 'star'])->assertRedirect();

    expect($unread->fresh())->is_read->toBeTrue()->is_starred->toBeTrue();
    expect(MailPendingChange::query()->orderBy('id')->get(['mailbox_id', 'uid', 'uid_validity', 'action'])->toArray())->toBe([
        ['mailbox_id' => $inbox->id, 'uid' => '5', 'uid_validity' => '7', 'action' => 'mark_read'],
        ['mailbox_id' => $inbox->id, 'uid' => '5', 'uid_validity' => '7', 'action' => 'star'],
    ]);
    Queue::assertPushed(PushMailChangesJob::class, fn (PushMailChangesJob $job): bool => $job->accountId === $account->id);
});

test('a moved message shows in its new folder at once while the move waits for the server', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $archive = accountFolder($account, 'Archive', 'archive');
    $message = folderMessage($inbox, '5');

    $this->post(route('mail.changes'), ['messages' => [$message->id], 'action' => 'move', 'mailbox' => $archive->id])
        ->assertRedirect()->assertInertiaFlash('toast.message', 'Moved to Archive.');

    expect(memberships($message))->toBe([['mailbox_id' => $archive->id, 'uid' => null]]);
    expect(MailPendingChange::query()->sole())
        ->mailbox_id->toBe($inbox->id)->uid->toBe('5')->action->toBe('move')->target_mailbox_id->toBe($archive->id);
});

test('delete moves to Trash, and deleting from Trash asks for confirmation before deleting for good', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $trash = accountFolder($account, 'Trash', 'trash');
    $fresh = folderMessage($inbox, '5');
    $trashed = folderMessage($trash, '9');

    $this->post(route('mail.changes'), ['messages' => [$fresh->id], 'action' => 'delete'])
        ->assertRedirect()->assertInertiaFlash('toast.message', 'Moved to Trash.');
    expect(memberships($fresh))->toBe([['mailbox_id' => $trash->id, 'uid' => null]]);

    $this->post(route('mail.changes'), ['messages' => [$trashed->id], 'action' => 'delete'])
        ->assertSessionHasErrors(['permanent' => 'These messages will be deleted for good. Confirm to continue.']);
    expect($trashed->fresh())->not->toBeNull();

    $this->post(route('mail.changes'), ['messages' => [$trashed->id], 'action' => 'delete', 'permanent' => true])
        ->assertRedirect()->assertInertiaFlash('toast.message', 'Deleted for good.');
    expect($trashed->fresh())->toBeNull();
    expect(MailPendingChange::query()->orderBy('id')->pluck('action', 'uid')->all())->toBe(['5' => 'move', '9' => 'delete']);
});

test('POP3 accounts change only on this device, and mail deleted for good is not downloaded again', function () {
    $account = MailAccount::factory()->pop3()->create();
    $inbox = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'INBOX', 'name' => 'Inbox', 'kind' => 'inbox']);
    $message = MailMessage::factory()->for($account, 'account')->create(['provider_id' => 'pop3:uid-Abc', 'is_read' => false]);
    $inbox->messages()->attach($message, ['mail_account_id' => $account->id]);

    $this->post(route('mail.changes'), ['messages' => [$message->id], 'action' => 'mark_read'])->assertRedirect();
    $this->post(route('mail.changes'), ['messages' => [$message->id], 'action' => 'delete'])->assertRedirect();
    $trash = $account->mailboxes()->where('kind', 'trash')->sole();
    expect($trash->only(['provider_id', 'name']))->toBe(['provider_id' => 'Trash', 'name' => 'Trash'])
        ->and(memberships($message))->toBe([['mailbox_id' => $trash->id, 'uid' => null]]);

    $this->post(route('mail.changes'), ['messages' => [$message->id], 'action' => 'delete', 'permanent' => true])->assertRedirect();

    expect($message->fresh())->toBeNull()
        ->and(DB::table('mail_deleted_messages')->where('mail_account_id', $account->id)->pluck('provider_id')->all())->toBe(['pop3:uid-Abc'])
        ->and(MailPendingChange::query()->count())->toBe(0);
    Queue::assertNotPushed(PushMailChangesJob::class);
});

test('changes are refused when they cross accounts, name another account folder or touch a message still moving', function (Closure $request, string $field) {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $other = imapChangesAccount();
    $otherFolder = accountFolder($other, 'Archive');

    $this->post(route('mail.changes'), $request($inbox, folderMessage($inbox, '5'), folderMessage(accountFolder($other, 'INBOX', 'inbox'), '6'), $otherFolder))
        ->assertSessionHasErrors($field);

    expect(MailPendingChange::query()->count())->toBe(0);
})->with([
    'move across accounts' => [fn ($inbox, $mine, $theirs, $folder) => ['messages' => [$mine->id, $theirs->id], 'action' => 'move', 'mailbox' => $folder->id], 'mailbox'],
    'another account folder' => [fn ($inbox, $mine, $theirs, $folder) => ['messages' => [$mine->id], 'action' => 'move', 'mailbox' => $folder->id], 'mailbox'],
    'message still moving' => [fn ($inbox, $mine, $theirs, $folder) => ['messages' => [folderMessage($inbox, null)->id], 'action' => 'mark_read'], 'messages'],
    'unknown action' => [fn ($inbox, $mine) => ['messages' => [$mine->id], 'action' => 'forward'], 'action'],
    'too many messages' => [fn ($inbox, $mine) => ['messages' => range(1, 101), 'action' => 'mark_read'], 'messages'],
]);

test('waiting changes reach the server in order and a moved message takes its new UID', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $archive = accountFolder($account, 'Archive', 'archive');
    $read = folderMessage($inbox, '5');
    $moved = folderMessage($inbox, '6');
    $this->post(route('mail.changes'), ['messages' => [$read->id], 'action' => 'mark_read']);
    $this->post(route('mail.changes'), ['messages' => [$moved->id], 'action' => 'move', 'mailbox' => $archive->id]);
    $socket = pushSocket([
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 9] next\r\n", "a3 OK select\r\n",
        "a4 OK store\r\n",
        "* CAPABILITY IMAP4rev1 MOVE UIDPLUS\r\n", "a5 OK capability\r\n",
        "* OK [COPYUID 12 6 42] moved\r\n", "a6 OK move\r\n",
    ]);

    $more = (new PushMailChanges(app(MailServerConnections::class), new RawImapClient($socket)))->handle($account);

    expect($more)->toBeFalse()
        ->and(array_slice($socket->written, -4))->toBe([
            "a3 SELECT \"INBOX\"\r\n",
            "a4 UID STORE 5 +FLAGS.SILENT (\\Seen)\r\n",
            "a5 CAPABILITY\r\n",
            "a6 UID MOVE 6 \"Archive\"\r\n",
        ])
        ->and(MailPendingChange::query()->count())->toBe(0)
        ->and($moved->fresh()->provider_id)->toBe("imap:{$archive->id}:12:42")
        ->and(memberships($moved))->toBe([['mailbox_id' => $archive->id, 'uid' => '42']]);
});

test('a change the server refuses is dropped, and a refused move puts the message back', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $archive = accountFolder($account, 'Archive', 'archive');
    $message = folderMessage($inbox, '6');
    $this->post(route('mail.changes'), ['messages' => [$message->id], 'action' => 'move', 'mailbox' => $archive->id]);
    $socket = pushSocket([
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 9] next\r\n", "a3 OK select\r\n",
        "* CAPABILITY IMAP4rev1 MOVE\r\n", "a4 OK capability\r\n",
        "a5 NO no such message\r\n",
    ]);

    (new PushMailChanges(app(MailServerConnections::class), new RawImapClient($socket)))->handle($account);

    expect(MailPendingChange::query()->count())->toBe(0)
        ->and(memberships($message))->toBe([['mailbox_id' => $inbox->id, 'uid' => '6']]);
});

test('waiting changes stay when the server cannot be reached, and are dropped when the folder was recreated', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $message = folderMessage($inbox, '5');
    $this->post(route('mail.changes'), ['messages' => [$message->id], 'action' => 'mark_read']);
    $push = fn (array $responses) => (new PushMailChanges(app(MailServerConnections::class), new RawImapClient(new ScriptedImapSocket($responses))))->handle($account);

    expect(fn () => $push([]))->toThrow(ImapConnectionException::class);
    expect(MailPendingChange::query()->sole()->attempts)->toBe(0);

    $push(["* OK ready\r\n", "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n", "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY 8] valid\r\n", "* OK [UIDNEXT 9] next\r\n", "a3 OK select\r\n"]);
    expect(MailPendingChange::query()->count())->toBe(0);
});

test('sync does not undo a read or star change that is still waiting for the server', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $message = folderMessage($inbox, '1');
    $account->syncStates()->create(['mailbox_id' => $inbox->id, 'scope' => 'mailbox:'.$inbox->id, 'uid_validity' => '7', 'cursor' => '{"high":1,"backfill":0,"scan":1,"mime_version":1}']);
    $this->post(route('mail.changes'), ['messages' => [$message->id], 'action' => 'star']);
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n", "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n", "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "* OK [UIDVALIDITY 7] valid\r\n", "* OK [UIDNEXT 2] next\r\n", "a3 OK examine\r\n",
        "* 1 FETCH (UID 1 FLAGS (\\Seen))\r\n", "a4 OK fetch\r\n",
    ]);

    (new SyncImapMailbox(app(MailServerConnections::class), new RawImapClient($socket), new ImapMessageParser))->handle($inbox);

    expect($message->fresh())->is_read->toBeTrue()->is_starred->toBeTrue();
});

test('moving or deleting the open message returns to its folder with the message closed', function () {
    $account = imapChangesAccount();
    $inbox = accountFolder($account, 'INBOX', 'inbox');
    $trash = accountFolder($account, 'Trash', 'trash');
    $open = folderMessage($inbox, '5');
    $other = folderMessage($inbox, '6');
    $from = route('dashboard', ['mailbox' => $inbox->id, 'message' => $open->id]);

    $this->from($from)->post(route('mail.changes'), ['messages' => [$other->id], 'action' => 'mark_read'])->assertRedirect($from);
    $this->from($from)->post(route('mail.changes'), ['messages' => [$open->id], 'action' => 'delete'])
        ->assertRedirect(route('dashboard', ['mailbox' => $inbox->id]));
    expect($trash->messages()->pluck('mail_messages.id')->all())->toBe([$open->id]);
});
