<?php

namespace App\Http\Controllers;

use App\Actions\Mail\ChangeMailMessages;
use App\Http\Requests\ChangeMailMessagesRequest;
use App\Models\Mailbox;
use App\Models\MailMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Uri;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class MailMessageChangeController extends Controller
{
    public function store(ChangeMailMessagesRequest $request, ChangeMailMessages $change): RedirectResponse
    {
        /** @var list<int> $ids */
        $ids = $request->validated('messages');
        $messages = MailMessage::query()->whereKey($ids)->with('account')->get();
        abort_unless($messages->count() === count($ids), 404);

        $target = null;
        if ($request->validated('action') === 'move') {
            $target = Mailbox::query()->find($request->integer('mailbox'));
            if ($target === null || $messages->contains(fn (MailMessage $message): bool => $message->mail_account_id !== $target->mail_account_id)) {
                throw ValidationException::withMessages(['mailbox' => 'Choose a folder of the same account. Move messages from one account at a time.']);
            }
        }

        $action = $request->validated('action');
        $toast = $change->handle($messages, $action, $target, $request->boolean('permanent'));
        if ($toast !== null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $toast]);
        }

        return $this->back(in_array($action, ['move', 'delete'], true) ? $ids : []);
    }

    /**
     * Returns to the page the change came from. A message that left the open folder is closed, because
     * that page no longer shows it.
     *
     * @param  list<int>  $closedIds
     */
    private function back(array $closedIds): RedirectResponse
    {
        $previous = Uri::of(url()->previous());
        $open = $previous->query()->get('message');

        return is_numeric($open) && in_array((int) $open, $closedIds, true)
            ? redirect()->to((string) $previous->withoutQuery(['message']))
            : back();
    }
}
