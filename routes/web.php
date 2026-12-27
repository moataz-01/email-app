<?php

use App\Http\Controllers\ImapConnectionTestController;
use App\Http\Controllers\LaunchController;
use App\Http\Controllers\MailAccountController;
use App\Http\Controllers\MailboxController;
use App\Http\Controllers\MailCompositionController;
use App\Http\Controllers\MailDownloadController;
use App\Http\Controllers\MailHtmlController;
use App\Http\Controllers\MailMessageChangeController;
use App\Http\Controllers\MailSettingsDiscoveryController;
use App\Http\Controllers\MailSyncController;
use App\Http\Controllers\OAuthSignInController;
use App\Http\Controllers\OpenMailLinkController;
use App\Http\Controllers\SendMailController;
use Illuminate\Support\Facades\Route;

Route::get('/', LaunchController::class)->name('home');
Route::get('connections/imap', [ImapConnectionTestController::class, 'create'])->name('connections.imap.create');
Route::post('connections/imap', [ImapConnectionTestController::class, 'store'])->middleware('throttle:6,1')->name('connections.imap.store');
Route::get('dashboard', [MailboxController::class, 'index'])->name('dashboard');
Route::post('accounts/discover', [MailSettingsDiscoveryController::class, 'store'])->middleware('throttle:20,1')->name('accounts.discover');
Route::post('accounts/sign-in/{provider}', [OAuthSignInController::class, 'store'])->middleware('throttle:10,1')->name('accounts.sign-in.store');
Route::get('accounts/sign-in/{flow}', [OAuthSignInController::class, 'show'])->where('flow', '[0-9a-f]{32}')->name('accounts.sign-in.show');
Route::get('oauth/callback', [OAuthSignInController::class, 'callback'])->middleware('throttle:20,1')->name('oauth.callback');
Route::resource('accounts', MailAccountController::class)->except(['show']);
Route::post('accounts/{account}/test-connection', [MailAccountController::class, 'test'])->name('accounts.test-connection');
Route::post('mail/sync', [MailSyncController::class, 'store'])->name('mail.sync');
Route::post('mail/send', [SendMailController::class, 'store'])->middleware('throttle:10,1')->name('mail.send');
Route::post('mail/links', OpenMailLinkController::class)->middleware('throttle:30,1')->name('mail.links');
Route::post('mail/changes', [MailMessageChangeController::class, 'store'])->name('mail.changes');

Route::scopeBindings()->group(function (): void {
    Route::get('accounts/{account}/messages/{message}/compose', [MailCompositionController::class, 'show'])->name('mail.composition');
    Route::get('accounts/{account}/messages/{message}/source', [MailDownloadController::class, 'source'])->name('mail.source');
    Route::get('accounts/{account}/messages/{message}/html', [MailHtmlController::class, 'show'])->name('mail.html');
    Route::get('accounts/{account}/messages/{message}/attachments/{attachment}', [MailDownloadController::class, 'attachment'])->name('mail.attachment');
});

require __DIR__.'/settings.php';
