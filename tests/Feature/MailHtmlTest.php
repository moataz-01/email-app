<?php

use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use Inertia\Testing\AssertableInertia as Assert;
use Native\Desktop\Facades\Shell;

/** @param list<array<string, mixed>> $attachments */
function htmlMessage(?string $html, array $attachments = []): MailMessage
{
    $account = MailAccount::factory()->create();
    $mailbox = Mailbox::factory()->for($account, 'account')->create(['kind' => 'inbox']);
    $message = MailMessage::factory()->for($account, 'account')->create();
    $mailbox->messages()->attach($message, ['mail_account_id' => $account->id]);
    $message->body()->create(['text' => 'Plain version', 'html' => $html]);
    foreach ($attachments as $attachment) {
        $message->attachments()->create($attachment);
    }

    return $message;
}

/** @param array<string, mixed> $query */
function htmlUrl(MailMessage $message, array $query = []): string
{
    return route('mail.html', ['account' => $message->mail_account_id, 'message' => $message->id, ...$query]);
}

test('HTML mail is served without scripts, event handlers, forms, frames or style blocks', function () {
    $message = htmlMessage('<p onclick="steal()">Hello <b>there</b></p><script>steal()</script>'
        .'<iframe src="https://evil.test/frame"></iframe><form action="https://evil.test/login"><input name="password"></form>'
        .'<a href="javascript:steal()">Bad link</a><object data="https://evil.test/x.swf"></object><style>p{color:red}</style>'
        .'<meta http-equiv="refresh" content="0;url=https://evil.test">');

    $response = $this->get(htmlUrl($message))->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($response->getContent())->toContain('Hello <b>there</b>', 'Bad link')
        ->not->toContain('<script', 'steal()', '<iframe', '<form', '<input', '<object', 'onclick', 'javascript:', 'p{color:red}', 'evil.test');
    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'none'", 'sandbox allow-same-origin', "form-action 'none'", "base-uri 'none'", "frame-ancestors 'self'")
        ->not->toContain('script-src', 'allow-scripts', 'allow-forms', 'allow-top-navigation');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('links keep only web and mail addresses and never open inside the message view', function () {
    $message = htmlMessage('<a href="https://example.test/offer">Offer</a><a href="mailto:help@example.test">Mail</a>'
        .'<a href="file:///C:/secret.txt">File</a><a href="/accounts">Relative</a>');

    $html = html_entity_decode($this->get(htmlUrl($message))->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('href="https://example.test/offer"', 'href="mailto:help@example.test"', 'target="_blank"', 'rel="noopener noreferrer"')
        ->not->toContain('file:', 'href="/accounts"');
});

test('remote images and backgrounds stay blocked until the user shows them for the message', function () {
    $message = htmlMessage('<img src="https://tracker.test/pixel.gif" alt="Logo">'
        .'<table><tr><td background="http://tracker.test/bg.png">Cell</td></tr></table>'
        .'<div style="background-image:url(https://tracker.test/bg.png)">Styled</div>');

    $blocked = $this->get(htmlUrl($message))->assertOk();
    expect($blocked->getContent())->toContain('alt="Logo"', 'Cell', 'Styled')
        ->not->toContain('src="https://tracker.test', 'background="http://tracker.test');
    expect($blocked->headers->get('Content-Security-Policy'))->toContain('img-src data:;')->not->toContain('https:');

    $shown = $this->get(htmlUrl($message, ['remote_images' => 1]))->assertOk();
    expect($shown->getContent())->toContain('src="https://tracker.test/pixel.gif"', 'background="http://tracker.test/bg.png"');
    expect($shown->headers->get('Content-Security-Policy'))->toContain('img-src data: https: http:;');
});

test('inline images referenced by Content-ID render from cached image attachments only', function () {
    $png = "\x89PNG\r\n\x1A\nimage-bytes";
    $message = htmlMessage('<img src="cid:logo@example.test" alt="Logo"><img src="cid:page@example.test" alt="Page"><img src="cid:missing@example.test" alt="Missing">', [
        ['provider_id' => '2', 'filename' => 'logo.png', 'mime_type' => 'image/png', 'size' => strlen($png), 'content_id' => '<logo@example.test>', 'content' => base64_encode($png)],
        ['provider_id' => '3', 'filename' => 'page.html', 'mime_type' => 'text/html', 'size' => 8, 'content_id' => '<page@example.test>', 'content' => base64_encode('<b>x</b>')],
    ]);

    $html = html_entity_decode($this->get(htmlUrl($message))->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5);

    expect($html)->toContain('src="data:image/png;base64,'.base64_encode($png).'"', 'alt="Page"', 'alt="Missing"')
        ->not->toContain('cid:', 'data:text/html');
});

test('the HTML view is not found for plain-text messages or through another account', function () {
    $plain = htmlMessage(null);
    $message = htmlMessage('<p>Hello</p>');
    $other = MailAccount::factory()->create();

    $this->get(htmlUrl($plain))->assertNotFound();
    $this->get(route('mail.html', ['account' => $other->id, 'message' => $message->id]))->assertNotFound();
});

test('the reading pane learns whether a message has HTML and remote images but never receives the HTML', function () {
    $remote = htmlMessage('<p>Private markup</p><img src="https://tracker.test/pixel.gif">');
    $local = htmlMessage('<p>Only text</p>');

    $response = $this->get(route('dashboard', ['message' => $remote->id]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('selectedMessage.has_html', true)
            ->where('selectedMessage.has_remote_images', true)
            ->missing('selectedMessage.html'));
    expect($response->getContent())->not->toContain('Private markup');

    $this->get(route('dashboard', ['message' => $local->id]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('selectedMessage.has_html', true)
            ->where('selectedMessage.has_remote_images', false));
});

test('links from mail open in the system browser from the desktop app', function () {
    config(['nativephp-internal.running' => true, 'nativephp-internal.secret' => 'test-native-process-secret']);
    $shell = Shell::fake();

    $this->withHeader('X-NativePHP-Secret', 'test-native-process-secret')
        ->postJson(route('mail.links'), ['url' => 'https://example.test/offer?id=1'])
        ->assertOk()->assertJson(['opened' => true]);

    $shell->assertOpenedExternal('https://example.test/offer?id=1');
});

test('only web and mail links can be opened, and only from the desktop app', function (string $url, bool $desktop, int $status) {
    config(['nativephp-internal.running' => $desktop, 'nativephp-internal.secret' => 'test-native-process-secret']);
    $shell = Shell::fake();

    $this->withHeader('X-NativePHP-Secret', 'test-native-process-secret')
        ->postJson(route('mail.links'), ['url' => $url])
        ->assertStatus($status);

    expect($shell->openExternalCalls)->toBe([]);
})->with([
    'script URL' => ['javascript:alert(1)', true, 422],
    'local file' => ['file:///C:/Windows/system32/calc.exe', true, 422],
    'line break' => ["https://example.test/\r\nx", true, 422],
    'browser development' => ['https://example.test/offer', false, 404],
]);
