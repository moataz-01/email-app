import { Form, Head, Link, router } from '@inertiajs/react';
import {
    ArrowRight,
    Mail,
    Pencil,
    Plug,
    Plus,
    RefreshCw,
    Trash2,
} from 'lucide-react';
import { useEffect } from 'react';
import { SignInButton } from '@/components/accounts/sign-in-button';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import WorkspaceLayout from '@/layouts/workspace-layout';
import { dashboard } from '@/routes';
import { create, destroy, edit, testConnection } from '@/routes/accounts';
import { create as testImap } from '@/routes/connections/imap';
import { sync } from '@/routes/mail';
import { syncsMail } from '@/lib/mail-accounts';
import type { SignInProvider } from '@/lib/mail-accounts';
import type { MailAccount } from '@/types/mail';

function hasEditableServerSettings(account: MailAccount): boolean {
    return (
        (account.provider === 'imap_smtp' ||
            account.provider === 'pop3_smtp') &&
        account.status !== 'demo'
    );
}

/** For POP3 accounts: how Letter treats the copies left on the server. */
function serverCopiesLabel(account: MailAccount): string | null {
    if (account.provider !== 'pop3_smtp') {
        return null;
    }

    return account.pop3_delete_after_days === null
        ? 'POP3 · Copies stay on the server'
        : `POP3 · Server copies removed ${account.pop3_delete_after_days} days after downloading`;
}

/** Shown only after the provider revoked the account's sign-in. */
function SignInAgainButton({
    account,
    signInProviders,
}: {
    account: MailAccount;
    signInProviders: Record<SignInProvider, boolean>;
}) {
    const provider =
        account.provider === 'gmail' || account.provider === 'microsoft'
            ? account.provider
            : null;
    if (account.status !== 'needs_sign_in' || provider === null) {
        return null;
    }

    return (
        <SignInButton
            provider={provider}
            available={signInProviders[provider]}
            loginHint={account.email}
            label="Sign in again"
        />
    );
}

function RemoveAccountDialog({ account }: { account: MailAccount }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button
                    variant="outline"
                    aria-label={`Remove ${account.email}`}
                >
                    <Trash2 className="size-4" />
                    Remove
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Remove {account.email}?</DialogTitle>
                    <DialogDescription>
                        This deletes the account’s downloaded mail and saved
                        passwords from this device. Mail on your provider’s
                        server is not affected, and you can add the account
                        again later.
                        {account.pop3_delete_after_days !== null &&
                            ' Messages Letter has already removed from the server exist only here and will be deleted for good.'}
                    </DialogDescription>
                </DialogHeader>
                <Form {...destroy.form(account.id)}>
                    {({ processing }) => (
                        <DialogFooter>
                            <DialogClose asChild>
                                <Button type="button" variant="outline">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={processing}
                            >
                                {processing ? <Spinner /> : <Trash2 />}
                                {processing ? 'Removing…' : 'Remove account'}
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function connectionStatusLabel(account: MailAccount): string {
    if (account.status === 'demo') {
        return 'Sample account · No provider connected';
    }

    if (account.status === 'needs_sign_in') {
        return 'Signed out · Sign in again to keep using this account';
    }

    if (account.status === 'connected') {
        return account.last_connection_tested_at
            ? `Connection test passed · ${new Date(account.last_connection_tested_at).toLocaleString()}`
            : 'Connection test passed';
    }

    if (account.status === 'connection_failed') {
        const incoming = account.provider === 'pop3_smtp' ? 'POP3' : 'IMAP';
        const incomingStatus =
            account.provider === 'pop3_smtp'
                ? account.pop3_status
                : account.imap_status;
        const failedProtocols = [
            incomingStatus !== 'connected' ? incoming : null,
            account.smtp_status !== 'connected' ? 'SMTP' : null,
        ].filter(Boolean);

        return failedProtocols.length > 0
            ? `Connection failed · ${failedProtocols.join(' & ')}`
            : 'Connection failed';
    }

    return 'Settings saved · Not connected';
}

export default function Accounts({
    accounts,
    signInProviders,
}: {
    accounts: MailAccount[];
    signInProviders: Record<SignInProvider, boolean>;
}) {
    const syncing = accounts.some(
        (account) =>
            account.sync_status === 'queued' ||
            account.sync_status === 'syncing',
    );
    useEffect(() => {
        if (!syncing) {
            return;
        }
        const interval = window.setInterval(
            () => router.reload({ only: ['accounts'] }),
            4000,
        );
        return () => window.clearInterval(interval);
    }, [syncing]);

    return (
        <WorkspaceLayout>
            <Head title="Email accounts" />
            <div className="mb-8 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Email accounts
                    </h1>
                    <p className="text-muted-foreground mt-2 text-sm">
                        Your mail, together on this device.
                    </p>
                </div>
                <Button
                    asChild
                    className="bg-teal-800 text-white hover:bg-teal-900"
                >
                    <Link href={create()}>
                        <Plus />
                        Add email account
                    </Link>
                </Button>
            </div>
            <Link
                href={testImap()}
                className="mb-6 inline-flex items-center gap-2 text-sm font-medium underline"
            >
                <Plug className="size-4" />
                Test IMAP without saving an account
            </Link>
            {accounts.length === 0 ? (
                <div className="bg-background flex flex-col items-center gap-4 rounded-2xl border p-12 text-center">
                    <Mail className="size-10 text-teal-700" />
                    <h2 className="text-lg font-semibold">
                        Start with your first email account
                    </h2>
                    <p className="text-muted-foreground max-w-sm text-sm leading-6">
                        Add your email address and server settings to prepare
                        your local inbox.
                    </p>
                    <Button asChild variant="outline">
                        <Link href={create()}>
                            Add your email
                            <ArrowRight />
                        </Link>
                    </Button>
                </div>
            ) : (
                <div className="grid gap-4">
                    {accounts.map((account) => (
                        <section
                            key={account.id}
                            className="bg-background flex flex-wrap items-center justify-between gap-4 rounded-2xl border p-6 shadow-sm"
                        >
                            <div className="flex min-w-0 items-start gap-4">
                                <div className="rounded-xl bg-teal-50 p-3 text-teal-700 dark:bg-teal-950 dark:text-teal-200">
                                    <Mail className="size-5" />
                                </div>
                                <div className="min-w-0">
                                    <h2 className="truncate font-semibold">
                                        {account.name}
                                    </h2>
                                    <p className="text-muted-foreground truncate text-sm">
                                        {account.email}
                                    </p>
                                    <p className="text-muted-foreground mt-2 text-xs">
                                        {connectionStatusLabel(account)}
                                    </p>
                                    {serverCopiesLabel(account) && (
                                        <p className="text-muted-foreground mt-1 text-xs">
                                            {serverCopiesLabel(account)}
                                        </p>
                                    )}
                                    <p
                                        className="text-muted-foreground mt-1 text-xs"
                                        role="status"
                                    >
                                        {account.sync_error ??
                                            (account.sync_status === 'queued' ||
                                            account.sync_status === 'syncing'
                                                ? 'Syncing mail…'
                                                : account.last_synced_at
                                                  ? `Last synced ${new Date(account.last_synced_at).toLocaleString()}`
                                                  : 'Mail has not been synced yet')}
                                    </p>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <SignInAgainButton
                                    account={account}
                                    signInProviders={signInProviders}
                                />
                                {syncsMail(account) && (
                                    <Form {...sync.form()}>
                                        {({ processing }) => (
                                            <>
                                                <input
                                                    type="hidden"
                                                    name="account"
                                                    value={account.id}
                                                />
                                                <Button
                                                    type="submit"
                                                    variant="outline"
                                                    disabled={
                                                        processing ||
                                                        account.sync_status ===
                                                            'queued' ||
                                                        account.sync_status ===
                                                            'syncing'
                                                    }
                                                >
                                                    <RefreshCw className="size-4" />
                                                    Sync now
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                )}
                                {account.status !== 'demo' && (
                                    <Form {...testConnection.form(account.id)}>
                                        {({ processing }) => (
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                {processing ? (
                                                    <Spinner />
                                                ) : (
                                                    <Plug />
                                                )}
                                                {processing
                                                    ? 'Testing…'
                                                    : 'Test connection'}
                                            </Button>
                                        )}
                                    </Form>
                                )}
                                {hasEditableServerSettings(account) && (
                                    <Button asChild variant="outline">
                                        <Link href={edit(account.id)}>
                                            <Pencil className="size-4" />
                                            Edit
                                        </Link>
                                    </Button>
                                )}
                                <RemoveAccountDialog account={account} />
                                <Button asChild variant="outline">
                                    <Link
                                        href={dashboard({
                                            query: { account: account.id },
                                        })}
                                    >
                                        Open inbox
                                        <ArrowRight />
                                    </Link>
                                </Button>
                            </div>
                        </section>
                    ))}
                </div>
            )}
        </WorkspaceLayout>
    );
}
