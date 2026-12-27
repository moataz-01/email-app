<?php

use App\Models\MailAccount;
use App\Models\MailMessage;

beforeEach(function () {
    $this->withoutVite();
});

function messageForComposition(): MailMessage
{
    $account = MailAccount::factory()->create(['email' => 'me@example.test']);
    $message = MailMessage::factory()->for($account, 'account')->create([
        'from_name' => 'Alice', 'from_email' => 'alice@example.test',
        'subject' => 'Project', 'received_at' => '2026-09-27 10:00:00',
    ]);
    $message->body()->create(['text' => "First line\nSecond line", 'html' => '<script>unsafe()</script>', 'raw' => base64_encode('RAW SOURCE')]);
    $message->recipients()->createMany([
        ['kind' => 'reply_to', 'email' => 'support@example.test'],
        ['kind' => 'to', 'email' => 'ME@example.test'],
        ['kind' => 'to', 'email' => 'bob@example.test'],
        ['kind' => 'cc', 'email' => 'BOB@example.test'],
        ['kind' => 'cc', 'email' => 'carol@example.test'],
        ['kind' => 'cc', 'email' => 'support@example.test'],
        ['kind' => 'bcc', 'email' => 'private@example.test'],
    ]);

    return $message;
}

test('reply drafts honor Reply-To and reply all excludes self duplicates and Bcc', function (string $mode, string $cc) {
    $message = messageForComposition();

    $response = $this->getJson(route('mail.composition', ['account' => $message->mail_account_id, 'message' => $message->id, 'mode' => $mode]));

    $response->assertJsonPath('to', 'support@example.test')->assertJsonPath('cc', $cc)
        ->assertJsonPath('bcc', '')->assertJsonPath('subject', 'Re: Project')
        ->assertJsonPath('original_message', $message->id)->assertJsonPath('account', (string) $message->mail_account_id)
        ->assertJsonMissingPath('raw')->assertJsonMissingPath('html');
    expect($response->json('body'))->toContain('Alice <alice@example.test>', '> First line', '> Second line');
    expect($response->getContent())->not->toContain('private@example.test', 'RAW SOURCE', 'unsafe()');
})->with(['reply' => ['reply', ''], 'reply all' => ['reply_all', 'bob@example.test, carol@example.test']]);

test('reply drafts fall back to From and do not add another Re prefix', function () {
    $message = messageForComposition();
    $message->recipients()->where('kind', 'reply_to')->delete();
    $message->update(['subject' => 'rE: Project']);

    $this->getJson(route('mail.composition', ['account' => $message->mail_account_id, 'message' => $message->id, 'mode' => 'reply']))
        ->assertJsonPath('to', 'alice@example.test')->assertJsonPath('subject', 'rE: Project');
});

test('replies to a sent message target its recipients instead of the sending account', function () {
    $message = messageForComposition();
    $message->recipients()->where('kind', 'reply_to')->delete();
    $message->update(['from_email' => 'ME@example.test']);

    $this->getJson(route('mail.composition', ['account' => $message->mail_account_id, 'message' => $message->id, 'mode' => 'reply']))
        ->assertJsonPath('to', 'bob@example.test');
});

test('forward drafts include original headers body and only cached attachments', function () {
    $message = messageForComposition();
    $attachment = $message->attachments()->create(['provider_id' => 'p1', 'filename' => 'report.pdf', 'mime_type' => 'application/pdf', 'size' => 3, 'content' => base64_encode('PDF')]);
    $message->attachments()->create(['provider_id' => 'p2', 'filename' => 'uncached.txt', 'mime_type' => 'text/plain', 'size' => 3]);

    $response = $this->getJson(route('mail.composition', ['account' => $message->mail_account_id, 'message' => $message->id, 'mode' => 'forward']));

    $response->assertJsonPath('subject', 'Fwd: Project')->assertJsonPath('to', '')->assertJsonPath('cc', '')->assertJsonPath('bcc', '')
        ->assertJsonPath('forward_attachments', [$attachment->id])->assertJsonPath('cached_attachments.0.filename', 'report.pdf')
        ->assertJsonPath('attachment_notice', 'Some original attachments are not cached and will not be forwarded.')
        ->assertJsonMissingPath('cached_attachments.0.content');
    expect($response->json('body'))->toContain('Forwarded message', 'From: Alice', 'Subject: Project', 'First line');
    expect($response->getContent())->not->toContain('private@example.test', base64_encode('PDF'));
});

test('composition rejects messages belonging to a different account with 404', function () {
    $message = messageForComposition();
    $other = MailAccount::factory()->create();

    $this->getJson(route('mail.composition', ['account' => $other->id, 'message' => $message->id, 'mode' => 'reply']))->assertNotFound();
});

test('composition rejects unsupported modes with 422', function () {
    $message = messageForComposition();

    $this->getJson(route('mail.composition', ['account' => $message->mail_account_id, 'message' => $message->id, 'mode' => 'invalid']))->assertUnprocessable()->assertJsonValidationErrors('mode');
});
