<?php

use App\Models\MailAccount;
use App\Models\MailMessage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
});

test('attachment downloads preserve binary bytes and force a safe file disposition', function () {
    $message = MailMessage::factory()->create();
    $bytes = "<script>untrusted()</script>\x00\xFF";
    $attachment = $message->attachments()->create([
        'provider_id' => 'file', 'filename' => "../../untrusted\r\n.html", 'mime_type' => 'text/html',
        'size' => strlen($bytes), 'content' => base64_encode($bytes),
    ]);

    $this->get(route('mail.attachment', ['account' => $message->mail_account_id, 'message' => $message->id, 'attachment' => $attachment->id]))
        ->assertDownload('untrusted.html')->assertHeader('Content-Type', 'application/octet-stream')
        ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'")
        ->assertStreamedContent($bytes);
});

test('original message download preserves every byte as an eml file', function () {
    $message = MailMessage::factory()->create();
    $raw = "Subject: Original\r\nContent-Type: application/x-unknown\r\n\r\n\x00\xFF";
    $message->body()->create(['raw' => base64_encode($raw)]);

    $this->get(route('mail.source', ['account' => $message->mail_account_id, 'message' => $message->id]))
        ->assertDownload('message-'.$message->id.'.eml')->assertStreamedContent($raw);
});

test('attachment download rejects a message or attachment from another scope with 404', function (string $scope) {
    $message = MailMessage::factory()->create();
    $other = MailMessage::factory()->create();
    $attachment = $other->attachments()->create(['provider_id' => 'file', 'filename' => 'file.txt', 'mime_type' => 'text/plain', 'size' => 4, 'content' => base64_encode('data')]);
    $account = $scope === 'account' ? MailAccount::factory()->create()->id : $message->mail_account_id;

    $this->get(route('mail.attachment', ['account' => $account, 'message' => $message->id, 'attachment' => $attachment->id]))->assertNotFound();
})->with(['account', 'attachment']);

test('uncached or corrupt attachment content returns 404', function (?string $content) {
    $message = MailMessage::factory()->create();
    $attachment = $message->attachments()->create(['provider_id' => 'file', 'filename' => 'file.txt', 'mime_type' => 'text/plain', 'size' => 4, 'content' => $content]);

    $this->get(route('mail.attachment', ['account' => $message->mail_account_id, 'message' => $message->id, 'attachment' => $attachment->id]))->assertNotFound();
})->with(['not cached' => [null], 'corrupt base64' => ['%%%']]);

test('source download rejects uncached content and cross-account requests with 404', function () {
    $message = MailMessage::factory()->create();
    $other = MailAccount::factory()->create();

    $this->get(route('mail.source', ['account' => $message->mail_account_id, 'message' => $message->id]))->assertNotFound();
    $this->get(route('mail.source', ['account' => $other->id, 'message' => $message->id]))->assertNotFound();
});

test('reading returns download availability without raw mail HTML or attachment bytes', function () {
    $message = MailMessage::factory()->create();
    $mailbox = $message->account->mailboxes()->create(['provider_id' => 'INBOX', 'name' => 'Inbox', 'kind' => 'inbox']);
    $mailbox->messages()->attach($message, ['mail_account_id' => $message->mail_account_id]);
    $message->body()->create(['text' => 'Visible text', 'html' => '<script>unsafe()</script>', 'raw' => base64_encode('PRIVATE RAW')]);
    $attachment = $message->attachments()->create(['provider_id' => 'file', 'filename' => 'file.txt', 'mime_type' => 'text/plain', 'size' => 7, 'content' => base64_encode('PRIVATE')]);

    $this->get(route('dashboard', ['message' => $message->id]))->assertInertia(fn (Assert $page) => $page
        ->where('selectedMessage.has_source', true)->where('selectedMessage.attachments.0.is_downloadable', true)
        ->missing('selectedMessage.raw')->missing('selectedMessage.html')->missing('selectedMessage.attachments.0.content'));
    expect($message->body->toArray())->not->toHaveKey('raw');
    expect($attachment->toArray())->not->toHaveKey('content');
});
