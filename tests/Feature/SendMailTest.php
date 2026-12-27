<?php

use App\Contracts\CredentialCipher;
use App\Contracts\SmtpMessageSender;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Services\Credentials\CredentialStore;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use App\Services\Mail\ConnectionTesting\SmtpConnectionSettings;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Mime\Email;
use Tests\Fakes\FakeCredentialCipher;

class RecordingSmtpMessageSender implements SmtpMessageSender
{
    /** @var list<array{settings: SmtpConnectionSettings, message: Email}> */
    public array $calls = [];

    public ?ConnectionFailureReason $failure = null;

    public function send(SmtpConnectionSettings $settings, Email $message): ?ConnectionFailureReason
    {
        $this->calls[] = ['settings' => $settings, 'message' => $message];

        return $this->failure;
    }
}

function configuredSmtpAccount(array $overrides = []): MailAccount
{
    $account = MailAccount::factory()->create(array_replace([
        'name' => 'Work', 'email' => 'sender@example.test',
        'smtp_host' => 'smtp.example.test', 'smtp_port' => 587,
        'smtp_encryption' => 'starttls', 'smtp_username' => 'smtp-user',
    ], $overrides));
    app(CredentialStore::class)->put($account, [
        'imap_password' => 'imap-secret', 'smtp_password' => 'smtp-secret',
    ]);

    return $account;
}

function messageInput(MailAccount $account): array
{
    return [
        'account' => $account->id,
        'to' => 'recipient@example.test',
        'subject' => 'Project update',
        'body' => "Hello,\nThe project is ready.",
    ];
}

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
});

test('send uses only the selected account settings and its protected password', function () {
    $other = configuredSmtpAccount(['email' => 'other@example.test', 'smtp_host' => 'other.example.test']);
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [
        ...messageInput($account),
        'smtp_host' => 'attacker.example.test',
        'smtp_password' => 'wrong-password',
    ])->assertRedirect('/dashboard')->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.type', 'success');

    expect($sender->calls)->toHaveCount(1);
    $settings = $sender->calls[0]['settings'];
    $message = $sender->calls[0]['message'];
    expect($settings->host)->toBe('smtp.example.test');
    expect($settings->port)->toBe(587);
    expect($settings->encryption)->toBe('starttls');
    expect($settings->username)->toBe('smtp-user');
    expect($settings->password)->toBe('smtp-secret');
    expect($message->getFrom()[0]->getAddress())->toBe($account->email);
    expect($message->getFrom()[0]->getName())->toBe('Work');
    expect($message->getTo()[0]->getAddress())->toBe('recipient@example.test');
    expect($message->getSubject())->toBe('Project update');
    expect($message->getTextBody())->toBe("Hello,\nThe project is ready.");
    expect($other->id)->not->toBe($account->id);
});

test('send accepts multiple To, Cc, and Bcc recipients with a bounded attachment', function () {
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);
    $attachment = UploadedFile::fake()->createWithContent('notes.txt', 'Meeting notes');

    $this->from('/dashboard')->post('/mail/send', [
        ...messageInput($account),
        'to' => 'first@example.test, second@example.test',
        'cc' => 'manager@example.test',
        'bcc' => 'archive@example.test',
        'attachments' => [$attachment],
    ])->assertRedirect('/dashboard')->assertSessionHasNoErrors();

    expect($sender->calls)->toHaveCount(1);
    $message = $sender->calls[0]['message'];
    expect(array_map(fn ($address) => $address->getAddress(), $message->getTo()))
        ->toBe(['first@example.test', 'second@example.test']);
    expect($message->getCc()[0]->getAddress())->toBe('manager@example.test');
    expect($message->getBcc()[0]->getAddress())->toBe('archive@example.test');
    expect($message->toString())->not->toContain('archive@example.test');
    expect($message->getAttachments())->toHaveCount(1);
    expect($message->getAttachments()[0]->getFilename())->toBe('notes.txt');
});

test('invalid Cc recipients and oversized attachments cannot reach SMTP', function () {
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [
        ...messageInput($account),
        'cc' => 'valid@example.test, not-an-address',
        'attachments' => [UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf')],
    ])->assertRedirect('/dashboard')->assertSessionHasErrors(['cc', 'attachments.0']);

    expect($sender->calls)->toBeEmpty();
});

test('attachment count and combined size limits stop the send', function () {
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [
        ...messageInput($account),
        'attachments' => [
            UploadedFile::fake()->create('first.pdf', 8192, 'application/pdf'),
            UploadedFile::fake()->create('second.pdf', 8192, 'application/pdf'),
        ],
    ])->assertSessionHasErrors(['attachments']);

    $this->from('/dashboard')->post('/mail/send', [
        ...messageInput($account),
        'attachments' => array_map(
            fn (int $number): UploadedFile => UploadedFile::fake()->create("file-{$number}.txt", 1, 'text/plain'),
            range(1, 6),
        ),
    ])->assertSessionHasErrors(['attachments']);

    $this->from('/dashboard')->post('/mail/send', [
        ...messageInput($account),
        'attachments' => [['nested' => UploadedFile::fake()->create('nested.txt', 1)]],
    ])->assertSessionHasErrors(['attachments.0']);

    expect($sender->calls)->toBeEmpty();
});

test('invalid recipient and subject cannot reach SMTP', function () {
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [
        ...messageInput($account),
        'to' => "victim@example.test\r\nBcc: hidden@example.test",
        'subject' => "Hello\r\nBcc: hidden@example.test",
    ])->assertRedirect('/dashboard')->assertSessionHasErrors(['to', 'subject']);

    expect($sender->calls)->toBeEmpty();
});

test('required compose fields are checked before sending', function () {
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', ['account' => $account->id])
        ->assertRedirect('/dashboard')->assertSessionHasErrors(['to', 'subject', 'body']);

    expect($sender->calls)->toBeEmpty();
});

test('a demo or nonexistent account cannot send', function () {
    $demo = MailAccount::factory()->create(['status' => 'demo']);
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->post('/mail/send', messageInput($demo))->assertNotFound();
    $this->post('/mail/send', [...messageInput($demo), 'account' => 999999])->assertNotFound();

    expect($sender->calls)->toBeEmpty();
});

test('unavailable saved credentials stop sending and return a safe form error', function () {
    $account = MailAccount::factory()->create([
        'smtp_host' => 'smtp.example.test', 'smtp_port' => 587,
        'smtp_encryption' => 'starttls', 'smtp_username' => 'smtp-user',
    ]);
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', messageInput($account))
        ->assertRedirect('/dashboard')->assertSessionHasErrors(['send']);

    expect($sender->calls)->toBeEmpty();
});

test('an account without SMTP settings cannot reach the sender', function () {
    $account = MailAccount::factory()->create();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', messageInput($account))
        ->assertRedirect('/dashboard')->assertSessionHasErrors(['account']);

    expect($sender->calls)->toBeEmpty();
});

test('SMTP rejection keeps the compose form open with a safe error', function () {
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $sender->failure = ConnectionFailureReason::AuthenticationFailed;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', messageInput($account))
        ->assertRedirect('/dashboard')->assertSessionHasErrors(['send']);

    expect($sender->calls)->toHaveCount(1);
    expect(session('errors')->first('send'))->toContain('Check your provider’s Sent folder before retrying.');
    expect(session('errors')->first('send'))->not->toContain('smtp-secret');
});

test('replies send standard threading headers derived only from the original cached message', function (string $mode) {
    $account = configuredSmtpAccount();
    $original = MailMessage::factory()->for($account, 'account')->create(['message_id_header' => '<parent@example.test>']);
    $original->body()->create(['text' => 'Original', 'references' => ['root@example.test']]);
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [...messageInput($account), 'mode' => $mode, 'original_message' => $original->id, 'in_reply_to' => '<attacker@example.test>'])
        ->assertRedirect('/dashboard')->assertSessionHasNoErrors();

    expect($sender->calls)->toHaveCount(1);
    $headers = $sender->calls[0]['message']->getHeaders();
    expect($headers->get('In-Reply-To')->getBodyAsString())->toBe('<parent@example.test>');
    expect($headers->get('References')->getBodyAsString())->toBe('<root@example.test> <parent@example.test>');
})->with(['reply', 'reply_all']);

test('reply to a message without a valid identifier still sends without invalid headers', function () {
    $account = configuredSmtpAccount();
    $original = MailMessage::factory()->for($account, 'account')->create(['message_id_header' => "<bad id>\r\nX-Injected: value"]);
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [...messageInput($account), 'mode' => 'reply', 'original_message' => $original->id])->assertSessionHasNoErrors();

    expect($sender->calls)->toHaveCount(1);
    expect($sender->calls[0]['message']->getHeaders()->has('In-Reply-To'))->toBeFalse();
    expect($sender->calls[0]['message']->toString())->not->toContain('X-Injected:');
});

test('forwarding sends cached attachment bytes and new uploads without reply threading', function () {
    $account = configuredSmtpAccount();
    $original = MailMessage::factory()->for($account, 'account')->create(['message_id_header' => '<original@example.test>']);
    $bytes = "\x00\xFForiginal";
    $attachment = $original->attachments()->create(['provider_id' => 'file', 'filename' => 'report.bin', 'mime_type' => 'application/octet-stream', 'size' => strlen($bytes), 'content' => base64_encode($bytes)]);
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [...messageInput($account), 'mode' => 'forward', 'original_message' => $original->id,
        'forward_attachments' => [$attachment->id], 'attachments' => [UploadedFile::fake()->createWithContent('note.txt', 'Note')],
    ])->assertSessionHasNoErrors();

    expect($sender->calls)->toHaveCount(1);
    $message = $sender->calls[0]['message'];
    expect($message->getAttachments())->toHaveCount(2);
    expect($message->getAttachments()[0]->getBody())->toBe($bytes);
    expect($message->getAttachments()[0]->getFilename())->toBe('report.bin');
    expect($message->getHeaders()->has('In-Reply-To'))->toBeFalse();
    expect($message->getHeaders()->has('References'))->toBeFalse();
});

test('reply and forward cannot reference another account message', function (string $mode) {
    $account = configuredSmtpAccount();
    $other = MailMessage::factory()->create();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->post('/mail/send', [...messageInput($account), 'mode' => $mode, 'original_message' => $other->id])->assertNotFound();

    expect($sender->calls)->toBeEmpty();
})->with(['reply', 'forward']);

test('forward cannot attach a file from a different original message', function () {
    $account = configuredSmtpAccount();
    $original = MailMessage::factory()->for($account, 'account')->create();
    $other = MailMessage::factory()->for($account, 'account')->create();
    $attachment = $other->attachments()->create(['provider_id' => 'file', 'filename' => 'file.txt', 'mime_type' => 'text/plain', 'size' => 4, 'content' => base64_encode('data')]);
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->post('/mail/send', [...messageInput($account), 'mode' => 'forward', 'original_message' => $original->id, 'forward_attachments' => [$attachment->id]])->assertNotFound();

    expect($sender->calls)->toBeEmpty();
});

test('uncached or corrupt forwarded attachment bytes cannot reach SMTP', function (?string $content, string $error) {
    $account = configuredSmtpAccount();
    $original = MailMessage::factory()->for($account, 'account')->create();
    $attachment = $original->attachments()->create(['provider_id' => 'file', 'filename' => 'file.txt', 'mime_type' => 'text/plain', 'size' => 4, 'content' => $content]);
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [...messageInput($account), 'mode' => 'forward', 'original_message' => $original->id, 'forward_attachments' => [$attachment->id]])->assertSessionHasErrors($error);

    expect($sender->calls)->toBeEmpty();
})->with(['uncached' => [null, 'forward_attachments'], 'corrupt' => ['%%%', 'send'], 'wrong size' => [base64_encode('x'), 'send']]);

test('forwarded attachments share count and size limits with new uploads', function (int $size, int $count, int $uploadSize) {
    $account = configuredSmtpAccount();
    $original = MailMessage::factory()->for($account, 'account')->create();
    $attachments = $original->attachments()->createMany(array_map(fn (int $index): array => [
        'provider_id' => (string) $index, 'filename' => "file-{$index}.txt", 'mime_type' => 'text/plain', 'size' => $size, 'content' => base64_encode('data'),
    ], range(1, $count)));
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [...messageInput($account), 'mode' => 'forward', 'original_message' => $original->id, 'forward_attachments' => $attachments->modelKeys(), 'attachments' => [UploadedFile::fake()->create('new.txt', $uploadSize)]])->assertSessionHasErrors('forward_attachments');

    expect($sender->calls)->toBeEmpty();
})->with([
    'too many combined files' => [4, 5, 1],
    'oversized original file' => [10 * 1024 * 1024 + 1, 1, 1],
    'combined total too large' => [8 * 1024 * 1024, 1, 8192],
]);

test('invalid composition context cannot reach SMTP', function (array $context, string $error) {
    $account = configuredSmtpAccount();
    $sender = new RecordingSmtpMessageSender;
    $this->instance(SmtpMessageSender::class, $sender);

    $this->from('/dashboard')->post('/mail/send', [...messageInput($account), ...$context])->assertSessionHasErrors($error);

    expect($sender->calls)->toBeEmpty();
})->with([
    'reply missing original' => [['mode' => 'reply'], 'original_message'],
    'unsupported mode' => [['mode' => 'bounce'], 'mode'],
    'duplicate attachment IDs' => [['mode' => 'forward', 'original_message' => 1, 'forward_attachments' => [1, 1]], 'forward_attachments.0'],
    'reply with forwarded files' => [['mode' => 'reply', 'original_message' => 1, 'forward_attachments' => [1]], 'forward_attachments'],
]);
