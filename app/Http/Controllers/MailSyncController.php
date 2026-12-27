<?php

namespace App\Http\Controllers;

use App\Actions\Mail\QueueMailSync;
use App\Models\MailAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Queues mail sync for IMAP and POP3 accounts when the user asks. Page requests never contact a mail server
 * themselves; the scheduler queues the periodic sync (`mail:sync-due`).
 */
class MailSyncController extends Controller
{
    public function store(Request $request, QueueMailSync $queue): RedirectResponse
    {
        $data = $request->validate(['account' => ['nullable', 'integer', 'min:1']]);
        $query = MailAccount::query()->syncable();
        if (isset($data['account'])) {
            $query->whereKey($data['account']);
        }
        $accounts = $query->get();
        if (isset($data['account']) && $accounts->isEmpty()) {
            abort(404);
        }
        foreach ($accounts as $account) {
            $queue->handle($account, true);
        }
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $accounts->isEmpty() ? 'No accounts to sync yet.' : 'Mail sync queued.',
        ]);

        return back();
    }
}
