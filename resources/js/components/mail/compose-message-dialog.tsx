import { Link, useForm } from '@inertiajs/react';
import { Expand, Minimize2, Minus, Paperclip, Trash2, X } from 'lucide-react';
import {
    useEffect,
    useRef,
    useState,
    type ChangeEvent,
    type FormEvent,
} from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { canSendFrom } from '@/lib/mail-accounts';
import { cn } from '@/lib/utils';
import { create as addAccount } from '@/routes/accounts';
import { send } from '@/routes/mail';
import type {
    MailAccount,
    MailComposition,
    MailCompositionMode,
} from '@/types/mail';

const newDraftKey = 'letter:compose-draft';
const maxAttachmentCount = 5;
const maxAttachmentBytes = 10 * 1024 * 1024;
const maxTotalAttachmentBytes = 15 * 1024 * 1024;

type ComposeFields = {
    account: string;
    to: string;
    cc: string;
    bcc: string;
    subject: string;
    body: string;
    attachments: File[];
    mode: 'new' | MailCompositionMode;
    original_message: number | null;
    forward_attachments: number[];
    send?: string;
};

type SavedDraft = Pick<
    ComposeFields,
    'account' | 'to' | 'cc' | 'bcc' | 'subject' | 'body' | 'forward_attachments'
>;

function readDraft(draftKey: string): Partial<SavedDraft> {
    try {
        const stored = window.localStorage.getItem(draftKey);
        if (!stored) {
            return {};
        }

        const parsed: unknown = JSON.parse(stored);
        if (!parsed || typeof parsed !== 'object') {
            return {};
        }

        const draft = parsed as Record<string, unknown>;
        return {
            account: typeof draft.account === 'string' ? draft.account : '',
            to: typeof draft.to === 'string' ? draft.to : '',
            cc: typeof draft.cc === 'string' ? draft.cc : '',
            bcc: typeof draft.bcc === 'string' ? draft.bcc : '',
            subject: typeof draft.subject === 'string' ? draft.subject : '',
            body: typeof draft.body === 'string' ? draft.body : '',
            forward_attachments: Array.isArray(draft.forward_attachments)
                ? draft.forward_attachments.filter(
                      (id): id is number =>
                          typeof id === 'number' && Number.isInteger(id),
                  )
                : [],
        };
    } catch {
        return {};
    }
}

function clearDraft(draftKey: string): void {
    try {
        window.localStorage.removeItem(draftKey);
    } catch {
        // Browser storage may be unavailable; clearing the form still discards the draft.
    }
}

function fileError(files: { size: number }[]): string | null {
    if (files.length > maxAttachmentCount) {
        return 'Attach no more than 5 files.';
    }
    if (files.some((file) => file.size > maxAttachmentBytes)) {
        return 'Each attachment must be 10 MB or smaller.';
    }
    if (
        files.reduce((total, file) => total + file.size, 0) >
        maxTotalAttachmentBytes
    ) {
        return 'Attachments must total no more than 15 MB.';
    }
    return null;
}

export function ComposeMessageDialog({
    accounts,
    composition,
    selectedAccountId,
    open,
    onOpenChange,
    online,
}: {
    accounts: MailAccount[];
    composition: MailComposition | null;
    selectedAccountId: number | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    online: boolean;
}) {
    const draftKey = composition
        ? `${newDraftKey}:${composition.mode}:${composition.original_message}`
        : newDraftKey;
    const availableAccounts = accounts.filter(canSendFrom);
    const initialAccount = availableAccounts.find(
        (account) => account.id === selectedAccountId,
    );
    const form = useForm<ComposeFields>({
        account:
            composition?.account ??
            String(initialAccount?.id ?? availableAccounts[0]?.id ?? ''),
        to: composition?.to ?? '',
        cc: composition?.cc ?? '',
        bcc: '',
        subject: composition?.subject ?? '',
        body: composition?.body ?? '',
        attachments: [],
        mode: composition?.mode ?? 'new',
        original_message: composition?.original_message ?? null,
        forward_attachments: composition?.forward_attachments ?? [],
    });
    const [draftLoaded, setDraftLoaded] = useState(false);
    const [draftSaved, setDraftSaved] = useState(false);
    const [showCc, setShowCc] = useState(Boolean(composition?.cc));
    const [showBcc, setShowBcc] = useState(false);
    const [minimized, setMinimized] = useState(false);
    const [expanded, setExpanded] = useState(false);
    const fileInput = useRef<HTMLInputElement>(null);
    const toInput = useRef<HTMLInputElement>(null);
    const wasOpen = useRef(false);
    const forwardedAttachments = (composition?.cached_attachments ?? []).filter(
        (attachment) => form.data.forward_attachments.includes(attachment.id),
    );
    const combinedAttachmentError = fileError([
        ...form.data.attachments,
        ...forwardedAttachments,
    ]);

    useEffect(() => {
        const draft = readDraft(draftKey);
        form.setData((current) => ({
            ...current,
            ...draft,
            forward_attachments:
                draft.forward_attachments?.filter((id) =>
                    composition?.cached_attachments.some(
                        (attachment) => attachment.id === id,
                    ),
                ) ?? current.forward_attachments,
            account:
                !composition &&
                availableAccounts.some(
                    (account) => String(account.id) === draft.account,
                )
                    ? draft.account!
                    : current.account,
        }));
        setShowCc(Boolean(draft.cc ?? composition?.cc));
        setShowBcc(Boolean(draft.bcc));
        setDraftLoaded(true);
        // Restore only when this composer mounts.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (!draftLoaded) {
            return;
        }

        const draft: SavedDraft = {
            account: form.data.account,
            to: form.data.to,
            cc: form.data.cc,
            bcc: form.data.bcc,
            subject: form.data.subject,
            body: form.data.body,
            forward_attachments: form.data.forward_attachments,
        };
        const hasContent = [
            draft.to,
            draft.cc,
            draft.bcc,
            draft.subject,
            draft.body,
        ].some(Boolean);
        try {
            if (hasContent) {
                window.localStorage.setItem(draftKey, JSON.stringify(draft));
                setDraftSaved(true);
            } else {
                clearDraft(draftKey);
                setDraftSaved(false);
            }
        } catch {
            setDraftSaved(false);
        }
    }, [
        draftLoaded,
        draftKey,
        form.data.forward_attachments,
        form.data.account,
        form.data.to,
        form.data.cc,
        form.data.bcc,
        form.data.subject,
        form.data.body,
    ]);

    useEffect(() => {
        if (open && !minimized) {
            toInput.current?.focus();
        }
    }, [open, minimized]);

    useEffect(() => {
        const justOpened = open && !wasOpen.current;
        wasOpen.current = open;
        if (
            !justOpened ||
            !draftLoaded ||
            composition ||
            selectedAccountId === null
        ) {
            return;
        }
        if (
            [
                form.data.to,
                form.data.cc,
                form.data.bcc,
                form.data.subject,
                form.data.body,
            ].some(Boolean) ||
            form.data.attachments.length > 0
        ) {
            return;
        }
        if (
            accounts.some(
                (account) =>
                    account.id === selectedAccountId && canSendFrom(account),
            )
        ) {
            form.setData('account', String(selectedAccountId));
        }
    }, [open, draftLoaded, selectedAccountId, accounts, composition, form]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onOpenChange(false);
            }
        };
        window.addEventListener('keydown', closeOnEscape);
        return () => window.removeEventListener('keydown', closeOnEscape);
    }, [open, onOpenChange]);

    function updateFiles(event: ChangeEvent<HTMLInputElement>) {
        const selected = [
            ...form.data.attachments,
            ...Array.from(event.target.files ?? []),
        ];
        const error = fileError([...selected, ...forwardedAttachments]);
        if (error) {
            form.setError('attachments', error);
        } else {
            form.clearErrors('attachments');
            form.setData('attachments', selected);
        }
        event.target.value = '';
    }

    function removeFile(index: number) {
        form.setData(
            'attachments',
            form.data.attachments.filter((_, fileIndex) => fileIndex !== index),
        );
        form.clearErrors('attachments');
    }

    function discard() {
        form.setData({
            account: form.data.account,
            to: '',
            cc: '',
            bcc: '',
            subject: '',
            body: '',
            attachments: [],
            mode: form.data.mode,
            original_message: form.data.original_message,
            forward_attachments: [],
        });
        form.clearErrors();
        clearDraft(draftKey);
        setDraftSaved(false);
        setShowCc(false);
        setShowBcc(false);
        onOpenChange(false);
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post(send().url, {
            preserveScroll: true,
            onSuccess: () => {
                form.setData({
                    account: form.data.account,
                    to: '',
                    cc: '',
                    bcc: '',
                    subject: '',
                    body: '',
                    attachments: [],
                    mode: form.data.mode,
                    original_message: form.data.original_message,
                    forward_attachments: [],
                });
                form.clearErrors();
                clearDraft(draftKey);
                setDraftSaved(false);
                onOpenChange(false);
            },
        });
    }

    if (!open) {
        return null;
    }

    const attachmentError =
        form.errors.attachments ??
        Object.entries(form.errors).find(([field]) =>
            field.startsWith('attachments.'),
        )?.[1];

    return (
        <section
            role="dialog"
            aria-label={
                composition
                    ? composition.mode === 'forward'
                        ? 'Forward message'
                        : 'Reply to message'
                    : 'Compose message'
            }
            aria-modal={false}
            className={cn(
                'bg-background fixed inset-0 z-50 flex flex-col overflow-hidden shadow-2xl sm:inset-auto sm:right-6 sm:bottom-0 sm:h-[min(620px,calc(100dvh-32px))] sm:w-[min(560px,calc(100vw-32px))] sm:rounded-t-xl sm:border',
                expanded &&
                    !minimized &&
                    'sm:h-[calc(100dvh-32px)] sm:w-[min(900px,calc(100vw-32px))]',
                minimized &&
                    'inset-auto right-0 bottom-0 h-auto w-full sm:right-6 sm:w-[350px]',
            )}
        >
            <div className="flex h-12 shrink-0 items-center justify-between gap-3 bg-[#eaf1fb] px-4 text-[#1f1f1f] dark:bg-[#2c3947] dark:text-white">
                <h2 className="min-w-0 truncate text-sm font-semibold">
                    {form.data.subject || 'New message'}
                </h2>
                <div className="flex shrink-0 items-center gap-1">
                    <button
                        type="button"
                        aria-label={
                            minimized ? 'Restore composer' : 'Minimize composer'
                        }
                        onClick={() => setMinimized(!minimized)}
                        className="rounded p-1.5 hover:bg-black/10 focus-visible:outline-2"
                    >
                        <Minus className="size-4" />
                    </button>
                    <button
                        type="button"
                        aria-label={
                            expanded ? 'Restore size' : 'Expand composer'
                        }
                        onClick={() => {
                            setExpanded(!expanded);
                            setMinimized(false);
                        }}
                        className="hidden rounded p-1.5 hover:bg-black/10 focus-visible:outline-2 sm:block"
                    >
                        {expanded ? (
                            <Minimize2 className="size-4" />
                        ) : (
                            <Expand className="size-4" />
                        )}
                    </button>
                    <button
                        type="button"
                        aria-label="Close composer"
                        onClick={() => onOpenChange(false)}
                        className="rounded p-1.5 hover:bg-black/10 focus-visible:outline-2"
                    >
                        <X className="size-4" />
                    </button>
                </div>
            </div>
            {!minimized &&
                (availableAccounts.length === 0 ? (
                    <div className="flex flex-col gap-4 p-5 text-sm">
                        <p className="text-muted-foreground">
                            Add an IMAP &amp; SMTP account before sending mail.
                        </p>
                        <Button asChild>
                            <Link href={addAccount()}>Add email account</Link>
                        </Button>
                    </div>
                ) : (
                    <form
                        onSubmit={submit}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <div className="border-b px-4">
                            <div className="flex min-h-11 items-center gap-3 border-b text-sm">
                                <label
                                    htmlFor="compose-account"
                                    className="text-muted-foreground w-10 shrink-0"
                                >
                                    From
                                </label>
                                <select
                                    id="compose-account"
                                    value={form.data.account}
                                    disabled={Boolean(composition)}
                                    onChange={(event) =>
                                        form.setData(
                                            'account',
                                            event.target.value,
                                        )
                                    }
                                    className="min-w-0 flex-1 bg-transparent py-2 outline-none"
                                    aria-invalid={!!form.errors.account}
                                >
                                    {availableAccounts.map((account) => (
                                        <option
                                            key={account.id}
                                            value={account.id}
                                        >
                                            {account.name} &lt;{account.email}
                                            &gt;
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <InputError message={form.errors.account} />
                            <div className="flex min-h-11 items-center gap-2 border-b text-sm">
                                <label
                                    htmlFor="compose-to"
                                    className="text-muted-foreground w-10 shrink-0"
                                >
                                    To
                                </label>
                                <Input
                                    ref={toInput}
                                    id="compose-to"
                                    type="email"
                                    multiple
                                    value={form.data.to}
                                    onChange={(event) =>
                                        form.setData('to', event.target.value)
                                    }
                                    maxLength={8192}
                                    required
                                    aria-invalid={!!form.errors.to}
                                    placeholder="Recipients"
                                    className="h-10 min-w-0 flex-1 border-0 px-0 shadow-none focus-visible:ring-0"
                                />
                                {!showCc && (
                                    <button
                                        type="button"
                                        onClick={() => setShowCc(true)}
                                        className="text-muted-foreground hover:text-foreground text-xs"
                                    >
                                        Cc
                                    </button>
                                )}
                                {!showBcc && (
                                    <button
                                        type="button"
                                        onClick={() => setShowBcc(true)}
                                        className="text-muted-foreground hover:text-foreground text-xs"
                                    >
                                        Bcc
                                    </button>
                                )}
                            </div>
                            <InputError message={form.errors.to} />
                            {showCc && (
                                <div className="flex min-h-11 items-center gap-2 border-b text-sm">
                                    <label
                                        htmlFor="compose-cc"
                                        className="text-muted-foreground w-10 shrink-0"
                                    >
                                        Cc
                                    </label>
                                    <Input
                                        id="compose-cc"
                                        type="email"
                                        multiple
                                        value={form.data.cc}
                                        onChange={(event) =>
                                            form.setData(
                                                'cc',
                                                event.target.value,
                                            )
                                        }
                                        maxLength={8192}
                                        aria-invalid={!!form.errors.cc}
                                        className="h-10 min-w-0 flex-1 border-0 px-0 shadow-none focus-visible:ring-0"
                                    />
                                </div>
                            )}
                            <InputError message={form.errors.cc} />
                            {showBcc && (
                                <div className="flex min-h-11 items-center gap-2 border-b text-sm">
                                    <label
                                        htmlFor="compose-bcc"
                                        className="text-muted-foreground w-10 shrink-0"
                                    >
                                        Bcc
                                    </label>
                                    <Input
                                        id="compose-bcc"
                                        type="email"
                                        multiple
                                        value={form.data.bcc}
                                        onChange={(event) =>
                                            form.setData(
                                                'bcc',
                                                event.target.value,
                                            )
                                        }
                                        maxLength={8192}
                                        aria-invalid={!!form.errors.bcc}
                                        className="h-10 min-w-0 flex-1 border-0 px-0 shadow-none focus-visible:ring-0"
                                    />
                                </div>
                            )}
                            <InputError message={form.errors.bcc} />
                            <Input
                                id="compose-subject"
                                aria-label="Subject"
                                value={form.data.subject}
                                onChange={(event) =>
                                    form.setData('subject', event.target.value)
                                }
                                maxLength={255}
                                required
                                aria-invalid={!!form.errors.subject}
                                placeholder="Subject"
                                className="h-11 border-0 px-0 shadow-none focus-visible:ring-0"
                            />
                            <InputError message={form.errors.subject} />
                        </div>
                        <textarea
                            id="compose-body"
                            aria-label="Message body"
                            value={form.data.body}
                            onChange={(event) =>
                                form.setData('body', event.target.value)
                            }
                            maxLength={100000}
                            required
                            aria-invalid={!!form.errors.body}
                            className="min-h-24 w-full flex-1 resize-none bg-transparent px-4 py-3 text-sm outline-none"
                        />
                        <div className="max-h-32 space-y-1 overflow-y-auto px-4">
                            {forwardedAttachments.map((attachment) => (
                                <div
                                    key={attachment.id}
                                    className="bg-muted flex items-center gap-2 rounded px-2 py-1 text-xs"
                                >
                                    <Paperclip className="size-3.5 shrink-0" />
                                    <span className="min-w-0 flex-1 truncate">
                                        {attachment.filename}
                                    </span>
                                    <span className="text-muted-foreground">
                                        Forwarded
                                    </span>
                                    <button
                                        type="button"
                                        aria-label={`Remove ${attachment.filename}`}
                                        onClick={() => {
                                            form.setData(
                                                'forward_attachments',
                                                form.data.forward_attachments.filter(
                                                    (id) =>
                                                        id !== attachment.id,
                                                ),
                                            );
                                            form.clearErrors(
                                                'forward_attachments',
                                            );
                                        }}
                                        className="rounded p-1 hover:bg-black/10"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </div>
                            ))}
                            {form.data.attachments.map((file, index) => (
                                <div
                                    key={file.name + '-' + index}
                                    className="bg-muted flex items-center gap-2 rounded px-2 py-1 text-xs"
                                >
                                    <Paperclip className="size-3.5 shrink-0" />
                                    <span className="min-w-0 flex-1 truncate">
                                        {file.name}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {(file.size / 1024 / 1024).toFixed(1)}{' '}
                                        MB
                                    </span>
                                    <button
                                        type="button"
                                        aria-label={'Remove ' + file.name}
                                        onClick={() => removeFile(index)}
                                        className="rounded p-1 hover:bg-black/10"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                </div>
                            ))}
                        </div>
                        <div className="px-4">
                            <InputError message={form.errors.body} />
                            <InputError
                                message={form.errors.original_message}
                            />
                            <InputError
                                message={form.errors.forward_attachments}
                            />
                            {composition?.attachment_notice && (
                                <p className="text-muted-foreground text-xs">
                                    {composition.attachment_notice}
                                </p>
                            )}
                            {combinedAttachmentError && (
                                <p
                                    role="alert"
                                    className="text-destructive text-xs"
                                >
                                    {combinedAttachmentError} Remove files
                                    before sending.
                                </p>
                            )}
                            <InputError message={attachmentError} />
                            <InputError message={form.errors.send} />
                            {!online && (
                                <p className="text-muted-foreground text-xs">
                                    Connect to the internet before sending.
                                </p>
                            )}
                            {form.progress && (
                                <p className="text-muted-foreground text-xs">
                                    Uploading {form.progress.percentage}%
                                </p>
                            )}
                            {form.data.attachments.length > 0 && (
                                <p className="text-muted-foreground text-xs">
                                    Files must be reselected after reopening the
                                    app.
                                </p>
                            )}
                        </div>
                        <div className="flex shrink-0 items-center gap-2 border-t px-4 py-3">
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    !online ||
                                    Boolean(combinedAttachmentError)
                                }
                                className="rounded-full bg-[#0b57d0] px-6 text-white hover:bg-[#0842a0]"
                            >
                                {form.processing ? 'Sending…' : 'Send'}
                            </Button>
                            <input
                                ref={fileInput}
                                type="file"
                                multiple
                                className="sr-only"
                                aria-label="Attach files"
                                onChange={updateFiles}
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label="Attach files"
                                title="Attach files"
                                onClick={() => fileInput.current?.click()}
                            >
                                <Paperclip className="size-4" />
                            </Button>
                            {draftSaved && (
                                <span className="text-muted-foreground hidden text-xs sm:inline">
                                    Draft saved on this device
                                </span>
                            )}
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label="Discard draft"
                                title="Discard draft"
                                className="ml-auto"
                                onClick={discard}
                            >
                                <Trash2 className="size-4" />
                            </Button>
                        </div>
                    </form>
                ))}
        </section>
    );
}
