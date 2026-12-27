import {
    FolderInput,
    Mail,
    MailOpen,
    Star,
    StarOff,
    Trash2,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { MessageChange } from '@/hooks/use-message-changes';
import type { Mailbox, MailMessage } from '@/types/mail';

/** Read, star, move and delete buttons for one message or a selection. */
export function MessageActions({
    messages,
    mailboxes,
    onChange,
    disabled,
}: {
    messages: Pick<
        MailMessage,
        'id' | 'mail_account_id' | 'is_read' | 'is_starred'
    >[];
    /** Folders the messages can move to; empty when they come from more than one account. */
    mailboxes: Mailbox[];
    onChange: (action: MessageChange, mailbox?: number) => void;
    disabled: boolean;
}) {
    const anyUnread = messages.some((message) => !message.is_read);
    const anyUnstarred = messages.some((message) => !message.is_starred);

    return (
        <div className="flex items-center gap-1">
            <Button
                variant="ghost"
                size="icon"
                disabled={disabled}
                onClick={() =>
                    onChange(anyUnread ? 'mark_read' : 'mark_unread')
                }
                aria-label={anyUnread ? 'Mark as read' : 'Mark as unread'}
                title={anyUnread ? 'Mark as read' : 'Mark as unread'}
            >
                {anyUnread ? <MailOpen /> : <Mail />}
            </Button>
            <Button
                variant="ghost"
                size="icon"
                disabled={disabled}
                onClick={() => onChange(anyUnstarred ? 'star' : 'unstar')}
                aria-label={anyUnstarred ? 'Star' : 'Remove star'}
                title={anyUnstarred ? 'Star' : 'Remove star'}
            >
                {anyUnstarred ? <Star /> : <StarOff />}
            </Button>
            {mailboxes.length > 0 && (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon"
                            disabled={disabled}
                            aria-label="Move to folder"
                            title="Move to folder"
                        >
                            <FolderInput />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="end"
                        className="max-h-80 overflow-y-auto"
                    >
                        <DropdownMenuLabel>Move to</DropdownMenuLabel>
                        {mailboxes.map((mailbox) => (
                            <DropdownMenuItem
                                key={mailbox.id}
                                onSelect={() => onChange('move', mailbox.id)}
                            >
                                {mailbox.name}
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
            <Button
                variant="ghost"
                size="icon"
                disabled={disabled}
                onClick={() => onChange('delete')}
                aria-label="Delete"
                title="Delete"
            >
                <Trash2 />
            </Button>
        </div>
    );
}

/** Folders the given messages can move to: those of their one account, except the folder open now. */
export function moveTargets(
    messages: Pick<MailMessage, 'mail_account_id'>[],
    mailboxes: Mailbox[],
    openMailboxId: number | null,
): Mailbox[] {
    const accountIds = new Set(
        messages.map((message) => message.mail_account_id),
    );
    if (accountIds.size !== 1) {
        return [];
    }
    const [accountId] = accountIds;

    return mailboxes.filter(
        (mailbox) =>
            mailbox.mail_account_id === accountId &&
            mailbox.id !== openMailboxId,
    );
}

export function DeleteForGoodDialog({
    count,
    onConfirm,
    onCancel,
}: {
    count: number | null;
    onConfirm: () => void;
    onCancel: () => void;
}) {
    return (
        <Dialog
            open={count !== null}
            onOpenChange={(open) => !open && onCancel()}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        Delete{' '}
                        {count === 1 ? 'this message' : `${count} messages`} for
                        good?
                    </DialogTitle>
                    <DialogDescription>
                        {count === 1 ? 'It is' : 'They are'} already in Trash,
                        or the account has no Trash folder. This can’t be
                        undone.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" onClick={onCancel}>
                        Cancel
                    </Button>
                    <Button variant="destructive" onClick={onConfirm}>
                        Delete for good
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
