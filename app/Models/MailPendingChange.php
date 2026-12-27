<?php

namespace App\Models;

use Database\Factories\MailPendingChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change made in Letter that still has to reach the IMAP server.
 *
 * @property int $id
 * @property int $mail_account_id
 * @property int $mailbox_id
 * @property string $uid
 * @property string $uid_validity
 * @property string $action
 * @property int|null $target_mailbox_id
 * @property int $attempts
 */
#[Fillable(['mail_account_id', 'mailbox_id', 'uid', 'uid_validity', 'action', 'target_mailbox_id', 'attempts'])]
class MailPendingChange extends Model
{
    /** @use HasFactory<MailPendingChangeFactory> */
    use HasFactory;

    /** Actions that only change flags; sync must not overwrite these flags while they wait. */
    public const FLAG_ACTIONS = ['mark_read', 'mark_unread', 'star', 'unstar'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['attempts' => 'integer'];
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    /** @return BelongsTo<Mailbox, $this> */
    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class, 'mailbox_id');
    }

    /** @return BelongsTo<Mailbox, $this> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class, 'target_mailbox_id');
    }
}
