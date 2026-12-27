<?php

use App\Contracts\CredentialCipher;
use App\Exceptions\CredentialStorageUnavailable;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Services\Credentials\CredentialStore;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeCredentialCipher;

function connectedMailAccount(): MailAccount
{
    $account = MailAccount::factory()->create([
        'name' => 'Work', 'email' => 'me@example.test', 'status' => 'connected',
        'imap_host' => 'imap.example.test', 'imap_port' => 993, 'imap_encryption' => 'tls',
        'imap_username' => 'me@example.test', 'imap_status' => 'connected',
        'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'starttls',
        'smtp_username' => 'me@example.test', 'smtp_status' => 'connected',
        'last_connection_tested_at' => now(),
    ]);
    app(CredentialStore::class)->put($account, ['imap_password' => 'saved-imap-secret', 'smtp_password' => 'saved-smtp-secret']);

    return $account;
}

/** @return array<string, mixed> */
function accountUpdateInput(array $overrides = []): array
{
    return array_replace([
        'name' => 'Work', 'email' => 'me@example.test',
        'imap_host' => 'imap.example.test', 'imap_port' => 993, 'imap_encryption' => 'tls',
        'imap_username' => 'me@example.test', 'imap_password' => '',
        'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'starttls',
        'smtp_username' => 'me@example.test', 'smtp_password' => '',
    ], $overrides);
}

beforeEach(function () {
    $this->withoutVite();
    $this->instance(CredentialCipher::class, new FakeCredentialCipher);
});

test('the edit page shows saved server settings without any secret', function () {
    $account = connectedMailAccount();

    $response = $this->get("/accounts/{$account->id}/edit");

    $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('accounts/edit')
        ->where('account.id', $account->id)
        ->where('account.imap_host', 'imap.example.test')
        ->where('account.smtp_port', 587)
        ->missing('account.credential_reference')
        ->missing('account.imap_password')
        ->has('secureStorageAvailable'));
    expect($response->getContent())->not->toContain('saved-imap-secret');
});

test('sample and sign-in accounts have no editable server settings', function (array $attributes) {
    $account = MailAccount::factory()->create($attributes);

    $this->get("/accounts/{$account->id}/edit")->assertNotFound();
    $this->put("/accounts/{$account->id}", accountUpdateInput(['name' => 'Changed']))->assertNotFound();

    expect($account->fresh()->name)->toBe($account->name);
})->with([
    'sample account' => [['status' => 'demo']],
    'Google sign-in account' => [['provider' => 'gmail']],
]);

test('leaving passwords blank keeps them and renaming keeps the connection result', function () {
    $account = connectedMailAccount();

    $response = $this->put("/accounts/{$account->id}", accountUpdateInput(['name' => 'Office']));

    $response->assertRedirect('/accounts')->assertSessionHasNoErrors();
    $account->refresh();
    expect($account->name)->toBe('Office')
        ->and($account->status)->toBe('connected')
        ->and($account->imap_status)->toBe('connected');
    expect(app(CredentialStore::class)->get($account))->toBe([
        'imap_password' => 'saved-imap-secret', 'smtp_password' => 'saved-smtp-secret',
    ]);
});

test('changing server settings or a password clears the previous connection result', function (array $changes) {
    $account = connectedMailAccount();

    $this->put("/accounts/{$account->id}", accountUpdateInput($changes))->assertSessionHasNoErrors();

    $account->refresh();
    expect($account->status)->toBe('not_connected')
        ->and($account->imap_status)->toBeNull()
        ->and($account->smtp_status)->toBeNull()
        ->and($account->last_connection_tested_at)->toBeNull();
})->with([
    'IMAP port' => [['imap_port' => 143, 'imap_encryption' => 'starttls']],
    'SMTP username' => [['smtp_username' => 'alias@example.test']],
    'new SMTP password' => [['smtp_password' => 'new-smtp-secret']],
]);

test('a new password replaces only that server’s saved password', function () {
    $account = connectedMailAccount();

    $this->put("/accounts/{$account->id}", accountUpdateInput(['imap_password' => '  new imap secret  ']))
        ->assertSessionHasNoErrors();

    expect(app(CredentialStore::class)->get($account->fresh()))->toBe([
        'imap_password' => '  new imap secret  ', 'smtp_password' => 'saved-smtp-secret',
    ]);
});

test('moving to a different server requires entering that server’s password again', function () {
    $account = connectedMailAccount();

    $response = $this->put("/accounts/{$account->id}", accountUpdateInput(['imap_host' => 'mail.other.test']));

    $response->assertSessionHasErrors('imap_password')->assertSessionDoesntHaveErrors('smtp_password');
    expect($account->fresh()->imap_host)->toBe('imap.example.test');
});

test('a credential storage failure leaves the account and its passwords unchanged', function () {
    $account = connectedMailAccount();
    $ciphertext = DB::table('mail_credentials')->value('ciphertext');
    $this->mock(CredentialCipher::class)->shouldReceive('encrypt')->andThrow(new CredentialStorageUnavailable);

    $response = $this->from("/accounts/{$account->id}/edit")->put("/accounts/{$account->id}", accountUpdateInput([
        'name' => 'Office', 'imap_password' => 'new-imap-secret', 'smtp_password' => 'new-smtp-secret',
    ]));

    $response->assertRedirect("/accounts/{$account->id}/edit")->assertSessionHasErrors('credentials')
        ->assertSessionMissing('_old_input.imap_password')->assertSessionMissing('_old_input.smtp_password');
    expect($account->fresh()->name)->toBe('Work')
        ->and($account->fresh()->status)->toBe('connected');
    expect(DB::table('mail_credentials')->value('ciphertext'))->toBe($ciphertext);
});

test('invalid edited settings are rejected without flashing passwords', function () {
    $account = connectedMailAccount();

    $response = $this->put("/accounts/{$account->id}", accountUpdateInput(['smtp_encryption' => 'none', 'smtp_password' => 'new-smtp-secret']));

    $response->assertSessionHasErrors('smtp_encryption')->assertSessionMissing('_old_input.smtp_password');
    expect($account->fresh()->smtp_encryption)->toBe('starttls');
});

test('removing an account deletes its cached mail and passwords but keeps other accounts', function () {
    $account = connectedMailAccount();
    $mailbox = Mailbox::factory()->for($account, 'account')->create();
    $message = MailMessage::factory()->for($account, 'account')->create();
    $mailbox->messages()->attach($message, ['mail_account_id' => $account->id, 'uid' => '7', 'uid_validity' => '1']);
    $otherMessage = MailMessage::factory()->create();

    $response = $this->delete("/accounts/{$account->id}");

    $response->assertRedirect('/accounts');
    $this->assertModelMissing($account);
    $this->assertModelMissing($mailbox);
    $this->assertModelMissing($message);
    $this->assertDatabaseCount('mail_credentials', 0);
    $this->assertModelExists($otherMessage);
    $this->assertModelExists($otherMessage->account);
});

function connectedPop3Account(): MailAccount
{
    $account = MailAccount::factory()->pop3()->create([
        'name' => 'Home', 'email' => 'me@example.test', 'status' => 'connected',
        'pop3_username' => 'me@example.test', 'smtp_username' => 'me@example.test', 'pop3_status' => 'connected', 'smtp_status' => 'connected', 'last_connection_tested_at' => now(),
    ]);
    app(CredentialStore::class)->put($account, ['pop3_password' => 'saved-pop3-secret', 'smtp_password' => 'saved-smtp-secret']);

    return $account;
}

/** @return array<string, mixed> */
function pop3AccountUpdateInput(array $overrides = []): array
{
    return array_replace([
        'name' => 'Home', 'email' => 'me@example.test',
        'pop3_host' => 'pop.example.test', 'pop3_port' => 995, 'pop3_encryption' => 'tls',
        'pop3_username' => 'me@example.test', 'pop3_password' => '', 'pop3_delete_after_days' => '',
        'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_encryption' => 'starttls',
        'smtp_username' => 'me@example.test', 'smtp_password' => '',
    ], $overrides);
}

test('POP3 accounts are edited with their own settings and keep their protocol', function () {
    $account = connectedPop3Account();

    $this->get("/accounts/{$account->id}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('account.provider', 'pop3_smtp')
        ->where('account.pop3_host', 'pop.example.test')
        ->where('account.pop3_delete_after_days', null)
        ->missing('account.pop3_password'));
    $this->put("/accounts/{$account->id}", pop3AccountUpdateInput(['incoming_protocol' => 'imap', 'pop3_delete_after_days' => '14']))
        ->assertRedirect('/accounts')->assertSessionHasNoErrors();

    $account->refresh();
    expect($account->provider)->toBe('pop3_smtp')
        ->and($account->pop3_delete_after_days)->toBe(14)
        ->and($account->status)->toBe('connected');
    expect(app(CredentialStore::class)->get($account))->toBe([
        'pop3_password' => 'saved-pop3-secret', 'smtp_password' => 'saved-smtp-secret',
    ]);
});

test('moving a POP3 account to another server needs its password again and clears the test result', function () {
    $account = connectedPop3Account();

    $this->put("/accounts/{$account->id}", pop3AccountUpdateInput(['pop3_host' => 'mail.other.test']))
        ->assertSessionHasErrors('pop3_password');
    $this->put("/accounts/{$account->id}", pop3AccountUpdateInput(['pop3_host' => 'mail.other.test', 'pop3_password' => 'new-pop3-secret']))
        ->assertSessionHasNoErrors();

    $account->refresh();
    expect($account->pop3_host)->toBe('mail.other.test')
        ->and($account->status)->toBe('not_connected')
        ->and($account->pop3_status)->toBeNull();
    expect(app(CredentialStore::class)->get($account))->toBe([
        'pop3_password' => 'new-pop3-secret', 'smtp_password' => 'saved-smtp-secret',
    ]);
});
