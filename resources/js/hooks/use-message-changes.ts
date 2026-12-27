import { router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import { changes } from '@/routes/mail';

export type MessageChange =
    | 'mark_read'
    | 'mark_unread'
    | 'star'
    | 'unstar'
    | 'move'
    | 'delete';

type ChangeOptions = {
    mailbox?: number;
    permanent?: boolean;
    /** Leave failures unannounced, for changes the user did not ask for directly (marking read on open). */
    quiet?: boolean;
    onSuccess?: () => void;
};

/**
 * Read, star, move and delete for cached messages. The server applies them locally at once and sends them
 * to IMAP accounts in the background. Deleting for good waits for the user to confirm (`pendingDeletion`).
 */
export function useMessageChanges() {
    const [processing, setProcessing] = useState(false);
    const [pendingDeletion, setPendingDeletion] = useState<number[] | null>(
        null,
    );

    function change(
        messages: number[],
        action: MessageChange,
        options: ChangeOptions = {},
    ) {
        if (messages.length === 0) {
            return;
        }
        router.post(
            changes.url(),
            {
                messages,
                action,
                mailbox: options.mailbox ?? null,
                permanent: options.permanent ?? false,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => options.onSuccess?.(),
                onError: (errors) => {
                    if (errors.permanent && !options.permanent) {
                        setPendingDeletion(messages);

                        return;
                    }
                    if (!options.quiet) {
                        toast.error(
                            Object.values(errors)[0] ??
                                'These messages could not be changed. Try again.',
                        );
                    }
                },
            },
        );
    }

    return {
        change,
        processing,
        pendingDeletion,
        confirmDeletion: () => {
            if (pendingDeletion) {
                change(pendingDeletion, 'delete', { permanent: true });
            }
            setPendingDeletion(null);
        },
        cancelDeletion: () => setPendingDeletion(null),
    };
}
