<?php

namespace App\Actions\Mail;

use App\Jobs\PushMailChangesJob;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Models\MailPendingChange;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies read, star, move and delete to the local cache at once. For IMAP accounts each change is also
 * queued for the server (PushMailChanges); POP3 and sample accounts change only on this device.
 *
 * @phpstan-type Membership array{mailbox_id: int, uid: ?string, uid_validity: ?string, kind: string}
 */
class ChangeMailMessages
{
    public const ACTIONS = ['mark_read', 'mark_unread', 'star', 'unstar', 'move', 'delete'];

    /** @var array<string, array{0: string, 1: bool}> */
    private const FLAGS = [
        'mark_read' => ['is_read', true],
        'mark_unread' => ['is_read', false],
        'star' => ['is_starred', true],
        'unstar' => ['is_starred', false],
    ];

    /**
     * @param  Collection<int, MailMessage>  $messages
     * @return string|null A short confirmation for moves and deletes.
     */
    public function handle(Collection $messages, string $action, ?Mailbox $target = null, bool $permanent = false): ?string
    {
        $memberships = $this->memberships($messages->modelKeys());
        foreach ($messages as $message) {
            if ($this->syncsChanges($message->account)
                && in_array(null, array_column($memberships[$message->id] ?? [], 'uid'), true)) {
                throw ValidationException::withMessages(['messages' => 'Some of these messages are still moving on the server. Try again in a moment.']);
            }
        }

        $trashes = [];
        $deletesForGood = [];
        if ($action === 'delete') {
            foreach ($messages as $message) {
                $trash = $trashes[$message->mail_account_id] ??= $this->trash($message->account);
                $deletesForGood[$message->id] = $trash === null
                    || in_array('trash', array_column($memberships[$message->id] ?? [], 'kind'), true);
            }
            if (in_array(true, $deletesForGood, true) && ! $permanent) {
                throw ValidationException::withMessages(['permanent' => 'These messages will be deleted for good. Confirm to continue.']);
            }
        }

        $changedAccounts = DB::transaction(function () use ($messages, $action, $target, $memberships, $trashes, $deletesForGood): array {
            $changed = [];
            foreach ($messages as $message) {
                $messageMemberships = $memberships[$message->id] ?? [];
                $queued = match (true) {
                    isset(self::FLAGS[$action]) => $this->changeFlag($message, $action, $messageMemberships),
                    $action === 'move' && $target !== null => $this->move($message, $target, $messageMemberships),
                    $deletesForGood[$message->id] ?? false => $this->deleteForGood($message, $messageMemberships),
                    default => $this->move($message, $trashes[$message->mail_account_id] ?? $this->trash($message->account), $messageMemberships),
                };
                if ($queued) {
                    $changed[$message->mail_account_id] = true;
                }
            }

            return array_keys($changed);
        });
        foreach ($changedAccounts as $accountId) {
            PushMailChangesJob::dispatch($accountId);
        }

        return match (true) {
            $action === 'move' && $target !== null => "Moved to {$target->name}.",
            $action !== 'delete' => null,
            ! in_array(true, $deletesForGood, true) => 'Moved to '.(reset($trashes) ?: null)?->name.'.',
            ! in_array(false, $deletesForGood, true) => 'Deleted for good.',
            default => 'Deleted.',
        };
    }

    /**
     * Where each message is filed, by message ID.
     *
     * @param  array<int, int>  $messageIds
     * @return array<int, list<Membership>>
     */
    private function memberships(array $messageIds): array
    {
        $memberships = [];
        $rows = DB::table('mailbox_messages')
            ->join('mailboxes', 'mailboxes.id', '=', 'mailbox_messages.mailbox_id')
            ->whereIn('mailbox_messages.mail_message_id', $messageIds)
            ->get(['mailbox_messages.mail_message_id', 'mailbox_messages.mailbox_id', 'mailbox_messages.uid', 'mailbox_messages.uid_validity', 'mailboxes.kind']);
        foreach ($rows as $row) {
            $memberships[(int) $row->mail_message_id][] = [
                'mailbox_id' => (int) $row->mailbox_id,
                'uid' => $row->uid === null ? null : (string) $row->uid,
                'uid_validity' => $row->uid_validity === null ? null : (string) $row->uid_validity,
                'kind' => (string) $row->kind,
            ];
        }

        return $memberships;
    }

    /** Whether this account's changes go to a server. */
    private function syncsChanges(MailAccount $account): bool
    {
        return $account->usesImap() && $account->status !== 'demo';
    }

    /** The folder deleted mail goes to; POP3 accounts get a local Trash. Null means delete for good. */
    private function trash(MailAccount $account): ?Mailbox
    {
        if ($account->usesPop3()) {
            return Mailbox::query()->firstOrCreate(
                ['mail_account_id' => $account->id, 'provider_id' => 'Trash'],
                ['name' => 'Trash', 'kind' => 'trash'],
            );
        }

        return $account->mailboxes()->where('kind', 'trash')->orderBy('id')->first();
    }

    /** @param list<Membership> $memberships */
    private function changeFlag(MailMessage $message, string $action, array $memberships): bool
    {
        [$column, $value] = self::FLAGS[$action];
        if ($message->{$column} === $value) {
            return false;
        }
        $message->update([$column => $value]);

        return $this->queue($message, $action, $memberships);
    }

    /** @param list<Membership> $memberships */
    private function move(MailMessage $message, Mailbox $target, array $memberships): bool
    {
        $sources = array_values(array_filter($memberships, fn (array $membership): bool => $membership['mailbox_id'] !== $target->id));
        if ($sources === []) {
            return false;
        }
        DB::table('mailbox_messages')->where('mail_message_id', $message->id)
            ->whereIn('mailbox_id', array_column($sources, 'mailbox_id'))->delete();
        DB::table('mailbox_messages')->insertOrIgnore([
            'mail_account_id' => $message->mail_account_id, 'mailbox_id' => $target->id,
            'mail_message_id' => $message->id, 'uid' => null, 'uid_validity' => null,
        ]);

        return $this->queue($message, 'move', $sources, $target);
    }

    /** @param list<Membership> $memberships */
    private function deleteForGood(MailMessage $message, array $memberships): bool
    {
        $queued = $this->queue($message, 'delete', $memberships);
        if ($message->account->usesPop3()) {
            DB::table('mail_deleted_messages')->insertOrIgnore([
                'mail_account_id' => $message->mail_account_id, 'provider_id' => $message->provider_id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $message->delete();

        return $queued;
    }

    /** @param list<Membership> $memberships */
    private function queue(MailMessage $message, string $action, array $memberships, ?Mailbox $target = null): bool
    {
        if (! $this->syncsChanges($message->account)) {
            return false;
        }
        foreach ($memberships as $membership) {
            MailPendingChange::query()->create([
                'mail_account_id' => $message->mail_account_id, 'mailbox_id' => $membership['mailbox_id'],
                'uid' => $membership['uid'], 'uid_validity' => $membership['uid_validity'],
                'action' => $action, 'target_mailbox_id' => $target?->id,
            ]);
        }

        return $memberships !== [];
    }
}
