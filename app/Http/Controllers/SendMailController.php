<?php

namespace App\Http\Controllers;

use App\Actions\Mail\SendMailMessage;
use App\Actions\Mail\StoreSentCopy;
use App\Exceptions\CredentialStorageUnavailable;
use App\Exceptions\MailAccessTokenUnavailable;
use App\Http\Requests\SendMailRequest;
use App\Models\MailAccount;
use App\Models\MailAttachment;
use App\Services\Mail\ConnectionTesting\ConnectionFailureReason;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SendMailController extends Controller
{
    public function store(SendMailRequest $request, SendMailMessage $send, StoreSentCopy $sentCopy): RedirectResponse
    {
        $data = $request->validated();
        $account = MailAccount::query()->where('status', '!=', 'demo')->findOrFail($request->integer('account'));
        if ($account->smtp_host === null || $account->smtp_port === null
            || $account->smtp_encryption === null || $account->smtp_username === null) {
            throw ValidationException::withMessages([
                'account' => 'Configure SMTP settings for this account before sending.',
            ]);
        }

        $attachments = $request->file('attachments', []);
        if (! is_array($attachments)) {
            throw ValidationException::withMessages(['attachments' => 'Choose valid attachment files.']);
        }

        $mode = $data['mode'] ?? 'new';
        $original = $mode !== 'new'
            ? $account->messages()->findOrFail($request->integer('original_message')) : null;
        $forwarded = new Collection;
        if ($mode === 'forward' && ($data['forward_attachments'] ?? []) !== []) {
            $ids = $data['forward_attachments'];
            $metadata = $original->attachments()->select(['id', 'mail_message_id', 'size'])
                ->selectRaw('content IS NOT NULL AS is_downloadable')->whereKey($ids)->get();
            abort_unless($metadata->count() === count($ids), 404);
            if ($metadata->contains(fn (MailAttachment $attachment): bool => ! $attachment->getAttribute('is_downloadable'))) {
                throw ValidationException::withMessages(['forward_attachments' => 'An original attachment is not cached. Remove it before sending.']);
            }
            $totalBytes = $metadata->sum('size') + array_sum(array_map(fn ($file): int => $file->getSize(), $attachments));
            if ($metadata->count() + count($attachments) > 5
                || $metadata->contains(fn (MailAttachment $attachment): bool => $attachment->size > 10 * 1024 * 1024)
                || $totalBytes > 15 * 1024 * 1024) {
                throw ValidationException::withMessages(['forward_attachments' => 'Send at most 5 attachments, each up to 10 MB, totaling no more than 15 MB.']);
            }
            $forwarded = $original->attachments()->whereKey($ids)->get();
        }

        try {
            $sent = $send->handle(
                $account,
                $request->addresses('to'),
                $request->addresses('cc'),
                $request->addresses('bcc'),
                $data['subject'],
                $data['body'],
                array_values($attachments),
                $original,
                $mode,
                array_values($forwarded->all()),
            );
        } catch (CredentialStorageUnavailable|MailAccessTokenUnavailable $exception) {
            throw ValidationException::withMessages(['send' => $exception->getMessage()]);
        }

        if ($sent instanceof ConnectionFailureReason) {
            throw ValidationException::withMessages([
                'send' => 'Could not confirm the message was sent. '.$sent->summary().' Check your provider’s Sent folder before retrying.',
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $sentCopy->handle($account, $sent)]);

        return back();
    }
}
