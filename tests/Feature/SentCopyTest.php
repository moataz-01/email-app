<?php

use App\Contracts\CredentialCipher;
use App\Contracts\SmtpMessageSender;
use App\Jobs\AppendSentCopyJob;
use App\Jobs\SyncImapMailboxJob;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;
use Tests\Fakes\FakeCredentialCipher;
use Tests\Fakes\ScriptedImapSocket;

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
    Queue::fake([AppendSentCopyJob::class, SyncImapMailboxJob::class]);
    $this->sent = new class implements SmtpMessageSender
    {
        /** @var list<Email> */
        public array $messages = [];

        public ?ConnectionFailureReason $failure = null;

        public function send(SmtpConnectionSettings $settings, Email $message): ?ConnectionFailureReason
        {
            $this->messages[] = $message;

            return $this->failure;
        }
    };
    $this->instance(SmtpMessageSender::class, $this->sent);
});

/** @param array<string, mixed> $attributes */
function sendingAccount(array $attributes = []): MailAccount
{
    $account = MailAccount::factory()->create([
        'name' => 'Work', 'email' => 'sender@example.test',
        'imap_host' => 'imap.example.test', 'imap_port' => 993, 'imap_encryption' => 'tls', 'imap_username' => 'sender',
        'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'starttls', 'smtp_username' => 'sender',
        ...$attributes,
    ]);
    app(CredentialStore::class)->put($account, ['imap_password' => 'imap-secret', 'pop3_password' => 'pop3-secret', 'smtp_password' => 'smtp-secret']);

    return $account;
}

/** @return array<string, mixed> */
function sentMessageInput(MailAccount $account): array
{
    return [
        'account' => $account->id, 'to' => 'recipient@example.test', 'bcc' => 'hidden@example.test',
        'subject' => 'Project update', 'body' => 'The project is ready.',
    ];
}

test('IMAP accounts save the sent message, Bcc included, to their Sent folder in the background', function () {
    $account = sendingAccount();
    $sent = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'Sent Items', 'name' => 'Sent Items', 'kind' => 'sent']);

    $this->from('/dashboard')->post('/mail/send', sentMessageInput($account))
        ->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', 'Message sent. A copy is being saved to Sent Items.');

    $email = $this->sent->messages[0];
    Queue::assertPushed(AppendSentCopyJob::class, function (AppendSentCopyJob $job) use ($sent, $email): bool {
        return $job->mailboxId === $sent->id
            && str_starts_with($job->rawMessage, "Bcc: hidden@example.test\r\n")
            && str_contains($job->rawMessage, 'Message-ID: <'.$email->getHeaders()->get('Message-ID')->getId().'>')
            && str_contains($job->rawMessage, 'Subject: Project update');
    });
});

test('Google and Microsoft accounts leave the Sent copy to their servers', function (string $provider) {
    $account = sendingAccount(['provider' => $provider]);
    Mailbox::factory()->for($account, 'account')->create(['provider_id' => '[Gmail]/Sent Mail', 'kind' => 'sent']);
    $this->mock(MailServerConnections::class, function ($mock): void {
        $mock->shouldReceive('smtp')->andReturn(new SmtpConnectionSettings('smtp.example.test', 587, 'starttls', 'sender', '', accessToken: 'token'));
    });

    $this->from('/dashboard')->post('/mail/send', sentMessageInput($account))
        ->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', 'Message sent.');

    Queue::assertNotPushed(AppendSentCopyJob::class);
})->with(['gmail', 'microsoft']);

test('POP3 accounts keep the sent message in a local Sent folder', function () {
    $account = sendingAccount(['provider' => 'pop3_smtp', 'imap_host' => null, 'pop3_host' => 'pop.example.test', 'pop3_port' => 995, 'pop3_encryption' => 'tls', 'pop3_username' => 'sender']);

    $this->from('/dashboard')->post('/mail/send', sentMessageInput($account))
        ->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', 'Message sent and saved to Sent.');

    $sent = $account->mailboxes()->where('kind', 'sent')->sole();
    $message = $sent->messages()->sole();
    expect($sent->only(['provider_id', 'name']))->toBe(['provider_id' => 'Sent', 'name' => 'Sent'])
        ->and($message->subject)->toBe('Project update')
        ->and($message->is_read)->toBeTrue()
        ->and($message->recipients()->where('kind', 'bcc')->pluck('email')->all())->toBe(['hidden@example.test']);
    Queue::assertNotPushed(AppendSentCopyJob::class);
});

test('an account without a Sent folder still sends, and says no copy was saved', function () {
    $account = sendingAccount();

    $this->from('/dashboard')->post('/mail/send', sentMessageInput($account))
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.message', 'Message sent. This account has no Sent folder, so Letter did not save a copy.');

    Queue::assertNotPushed(AppendSentCopyJob::class);
});

test('a message the SMTP server did not accept is never saved as sent', function () {
    $account = sendingAccount();
    Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'Sent', 'kind' => 'sent']);
    $this->sent->failure = ConnectionFailureReason::Unknown;

    $this->from('/dashboard')->post('/mail/send', sentMessageInput($account))->assertSessionHasErrors('send');

    Queue::assertNotPushed(AppendSentCopyJob::class);
});

test('the Sent copy is appended read and the Sent folder syncs afterwards', function () {
    $account = sendingAccount();
    $sent = Mailbox::factory()->for($account, 'account')->create(['provider_id' => 'Sent Items', 'kind' => 'sent']);
    $raw = "Subject: Project update\r\n\r\nThe project is ready.";
    $socket = new ScriptedImapSocket([
        "* OK ready\r\n", "* CAPABILITY IMAP4rev1\r\n", "a1 OK capability\r\n", "+ go\r\n", "+ go\r\n", "a2 OK login\r\n",
        "+ Ready\r\n", "a3 OK append\r\n",
    ]);

    (new AppendSentCopyJob($sent->id, $raw))->handle(app(MailServerConnections::class), new RawImapClient($socket));

    expect(array_slice($socket->written, -3))->toBe(['a3 APPEND "Sent Items" (\\Seen) {'.strlen($raw)."}\r\n", $raw, "\r\n"]);
    Queue::assertPushed(SyncImapMailboxJob::class, fn (SyncImapMailboxJob $job): bool => $job->mailboxId === $sent->id);
});
