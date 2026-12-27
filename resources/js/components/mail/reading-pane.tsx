import { Link } from '@inertiajs/react';
import {
    ArrowLeft,
    Download,
    Forward,
    ImageOff,
    MailOpen,
    Paperclip,
    Reply,
    ReplyAll,
    ShieldCheck,
} from 'lucide-react';
import { useState } from 'react';
import { MessageActions, moveTargets } from '@/components/mail/message-actions';
import { MessageHtmlFrame } from '@/components/mail/message-html-frame';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';
import { attachment as downloadAttachment, source } from '@/routes/mail';
import type { MessageChange } from '@/hooks/use-message-changes';
import type {
    Mailbox,
    MailCompositionMode,
    SelectedMessage,
} from '@/types/mail';

export function ReadingPane({
    message,
    onCompose,
    composePending,
    composeError,
    canCompose,
    mailboxes,
    openMailboxId,
    onChange,
    changing,
}: {
    message: SelectedMessage | null;
    mailboxes: Mailbox[];
    openMailboxId: number | null;
    onChange: (action: MessageChange, mailbox?: number) => void;
    changing: boolean;
    onCompose: (mode: MailCompositionMode) => void;
    composePending: boolean;
    composeError: string | null;
    canCompose: boolean;
}) {
    const [remoteImagesFor, setRemoteImagesFor] = useState<number | null>(null);
    if (!message) {
        return (
            <div className="bg-muted/10 hidden flex-1 flex-col items-center justify-center gap-3 px-8 text-center 2xl:flex">
                <MailOpen className="text-muted-foreground/40 size-9" />
                <p className="text-sm font-medium">Room to focus</p>
                <p className="text-muted-foreground max-w-48 text-xs leading-5">
                    Choose a message to read it here.
                </p>
            </div>
        );
    }
    return (
        <article
            aria-label="Message reading pane"
            className="bg-background flex min-h-0 min-w-0 flex-1 flex-col"
        >
            <div className="flex h-14 shrink-0 items-center gap-3 border-b px-5">
                <Button variant="ghost" size="icon" asChild>
                    <Link
                        href={dashboard({ mergeQuery: { message: null } })}
                        preserveState
                        aria-label="Close message"
                    >
                        <ArrowLeft />
                    </Link>
                </Button>
                <span className="text-muted-foreground text-xs">
                    Reading from your local cache
                </span>
                <div className="ml-auto">
                    <MessageActions
                        messages={[message]}
                        mailboxes={moveTargets(
                            [message],
                            mailboxes,
                            openMailboxId,
                        )}
                        disabled={changing}
                        onChange={onChange}
                    />
                </div>
            </div>
            <div className="flex-1 overflow-y-auto p-6 lg:p-8">
                <h2 className="text-2xl leading-snug font-medium break-words">
                    {message.subject || '(No subject)'}
                </h2>
                <div className="mt-6 flex items-start gap-3">
                    <div
                        aria-hidden="true"
                        className="flex size-10 shrink-0 items-center justify-center rounded-full bg-teal-100 font-semibold text-teal-800 dark:bg-teal-950 dark:text-teal-200"
                    >
                        {(message.from_name || message.from_email || '?')
                            .slice(0, 1)
                            .toUpperCase()}
                    </div>
                    <div className="min-w-0 flex-1">
                        <p className="text-sm font-semibold break-words">
                            {message.from_name ||
                                message.from_email ||
                                'Unknown sender'}
                        </p>
                        <p className="text-muted-foreground text-xs break-all">
                            {message.from_email}
                        </p>
                        <p className="text-muted-foreground mt-1 text-xs break-words">
                            {message.recipients
                                .filter(
                                    (recipient) =>
                                        recipient.kind === 'to' ||
                                        recipient.kind === 'cc',
                                )
                                .map(
                                    (recipient) =>
                                        `${recipient.kind}: ${recipient.name || recipient.email}`,
                                )
                                .join(', ')}
                        </p>
                    </div>
                </div>
                <time
                    dateTime={message.received_at}
                    className="text-muted-foreground mt-3 block text-xs"
                >
                    {new Date(message.received_at).toLocaleString()}
                </time>
                {message.has_html ? (
                    <div className="mt-8">
                        {message.has_remote_images &&
                            remoteImagesFor !== message.id && (
                                <div
                                    role="status"
                                    className="bg-muted/50 mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3 py-2 text-xs"
                                >
                                    <span className="text-muted-foreground flex items-center gap-2">
                                        <ImageOff className="size-3.5 shrink-0" />
                                        Images from the internet are hidden, so
                                        the sender can’t tell you opened this
                                        message.
                                    </span>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setRemoteImagesFor(message.id)
                                        }
                                    >
                                        Show images
                                    </Button>
                                </div>
                            )}
                        <MessageHtmlFrame
                            message={message}
                            showRemoteImages={remoteImagesFor === message.id}
                        />
                    </div>
                ) : (
                    <div className="mt-8 text-sm leading-7 break-words whitespace-pre-wrap">
                        {message.text ??
                            'This message has no readable body. Its content may be available in the attachments or original message.'}
                    </div>
                )}
                {message.content_notice && (
                    <p className="text-muted-foreground mt-4 text-xs leading-5">
                        {message.content_notice}
                    </p>
                )}
                {message.has_source && (
                    <a
                        href={
                            source({
                                account: message.mail_account_id,
                                message: message.id,
                            }).url
                        }
                        download
                        className="text-primary mt-4 inline-flex items-center gap-2 text-xs underline underline-offset-4"
                    >
                        <Download className="size-3.5" /> Download original
                        (.eml)
                    </a>
                )}
                {message.attachments.length > 0 && (
                    <section
                        aria-label="Attachments"
                        className="mt-8 border-t pt-5"
                    >
                        <h3 className="mb-3 text-xs font-semibold">
                            {message.attachments.length} attachments
                        </h3>
                        <div className="flex flex-wrap gap-2">
                            {message.attachments.map((attachment) => (
                                <div
                                    key={attachment.id}
                                    className="flex max-w-full items-center gap-3 rounded-lg border px-3 py-2"
                                >
                                    <Paperclip className="text-muted-foreground size-4 shrink-0" />
                                    <span className="min-w-0">
                                        <span className="block truncate text-sm">
                                            {attachment.filename}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {Math.ceil(attachment.size / 1024)}{' '}
                                            KB · {attachment.mime_type}
                                        </span>
                                    </span>
                                    {attachment.is_downloadable ? (
                                        <Button
                                            asChild
                                            variant="ghost"
                                            size="icon"
                                        >
                                            <a
                                                href={
                                                    downloadAttachment({
                                                        account:
                                                            message.mail_account_id,
                                                        message: message.id,
                                                        attachment:
                                                            attachment.id,
                                                    }).url
                                                }
                                                download
                                                aria-label={`Download ${attachment.filename}`}
                                            >
                                                <Download className="size-4" />
                                            </a>
                                        </Button>
                                    ) : (
                                        <span className="text-muted-foreground text-xs">
                                            Not cached
                                        </span>
                                    )}
                                </div>
                            ))}
                        </div>
                    </section>
                )}
                <div className="mt-8 flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        disabled={!canCompose || composePending}
                        onClick={() => onCompose('reply')}
                    >
                        <Reply className="size-4" /> Reply
                    </Button>
                    <Button
                        variant="outline"
                        disabled={!canCompose || composePending}
                        onClick={() => onCompose('reply_all')}
                    >
                        <ReplyAll className="size-4" /> Reply all
                    </Button>
                    <Button
                        variant="outline"
                        disabled={!canCompose || composePending}
                        onClick={() => onCompose('forward')}
                    >
                        <Forward className="size-4" /> Forward
                    </Button>
                </div>
                {composeError && (
                    <p role="alert" className="text-destructive mt-3 text-xs">
                        {composeError}
                    </p>
                )}
                <p className="text-muted-foreground mt-10 flex items-center gap-2 text-xs">
                    <ShieldCheck className="size-3.5 shrink-0" />
                    {message.has_html
                        ? 'Formatted view · Scripts and forms are removed'
                        : 'Plain-text view · Remote content is blocked'}
                </p>
            </div>
        </article>
    );
}
