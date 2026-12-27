import { Form, Head, Link, useHttp } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Mail, Search, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { ServerCopiesSetting } from '@/components/accounts/server-copies-setting';
import { ServerSettings } from '@/components/accounts/server-settings';
import { SignInButton } from '@/components/accounts/sign-in-button';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import WorkspaceLayout from '@/layouts/workspace-layout';
import type { SignInProvider } from '@/lib/mail-accounts';
import { cn } from '@/lib/utils';
import { discover, index, store } from '@/routes/accounts';
import { create as testImap } from '@/routes/connections/imap';
import type { DiscoveredMailSettings, IncomingProtocol } from '@/types/mail';

const INCOMING_CHOICES: {
    value: IncomingProtocol;
    label: string;
    description: string;
}[] = [
    {
        value: 'imap',
        label: 'IMAP (recommended)',
        description:
            'Keeps folders and read status the same on all your devices.',
    },
    {
        value: 'pop3',
        label: 'POP3',
        description:
            'Downloads your inbox to this device. Use it if your provider offers only POP3.',
    },
];

function discoveryMessage(
    settings: DiscoveredMailSettings | null,
    signInProviders: Record<SignInProvider, boolean>,
): string {
    if (settings === null) {
        return 'No server settings were found for this address. Enter the server details from your email provider.';
    }
    if (settings.sign_in !== null && !signInProviders[settings.sign_in]) {
        const provider = settings.sign_in === 'gmail' ? 'Google' : 'Microsoft';

        return `${provider} hosts this address, so it needs Sign in with ${provider}. That isn’t set up in this build of Letter, so you can’t add this account yet.`;
    }
    if (settings.sign_in === 'gmail') {
        return 'Gmail and Google Workspace addresses use Sign in with Google, above.';
    }
    if (settings.sign_in === 'microsoft') {
        return 'Outlook and Microsoft 365 addresses use Sign in with Microsoft, above.';
    }

    if (settings.source === 'probe') {
        const found =
            settings.imap === null
                ? 'Your provider publishes no settings, but a POP3 server on your domain answered securely, so POP3 is selected.'
                : 'Your provider publishes no settings, but mail servers on your domain answered securely.';

        return settings.smtp
            ? `${found} Check the settings with your provider, then enter your passwords.`
            : `${found} Enter the outgoing (SMTP) server details from your provider.`;
    }

    if (settings.imap === null && settings.pop3 !== null) {
        return settings.smtp
            ? 'This provider publishes POP3 settings only, so POP3 is selected. Check the settings, then enter your passwords.'
            : 'This provider publishes POP3 settings only, so POP3 is selected. Enter the outgoing (SMTP) server details from your provider.';
    }

    return settings.smtp
        ? 'Server settings filled in. Check them, then enter your passwords.'
        : 'Incoming settings filled in. Enter the outgoing (SMTP) server details from your provider.';
}

export default function CreateAccount({
    hasAccounts,
    secureStorageAvailable,
    signInProviders,
}: {
    hasAccounts: boolean;
    secureStorageAvailable: boolean;
    signInProviders: Record<SignInProvider, boolean>;
}) {
    const [discovered, setDiscovered] = useState<DiscoveredMailSettings | null>(
        null,
    );
    const [discoveryNotice, setDiscoveryNotice] = useState<string | null>(null);
    const [incoming, setIncoming] = useState<IncomingProtocol>('imap');
    const discovery = useHttp<
        { email: string },
        { settings: DiscoveredMailSettings | null }
    >({ email: '' });

    async function findSettings() {
        setDiscoveryNotice(null);
        try {
            await discovery.post(discover.url(), {
                onSuccess: (response) => {
                    setDiscovered(response.settings);
                    if (
                        response.settings?.imap === null &&
                        response.settings.pop3 !== null
                    ) {
                        setIncoming('pop3');
                    }
                    setDiscoveryNotice(
                        discoveryMessage(response.settings, signInProviders),
                    );
                },
                onHttpException: (response) => {
                    if (response.status === 429) {
                        setDiscoveryNotice(
                            'Too many lookups. Wait a minute before trying again.',
                        );
                    } else if (response.status !== 422) {
                        setDiscoveryNotice(
                            'Settings could not be looked up. Enter them manually.',
                        );
                    }
                },
                onNetworkError: () =>
                    setDiscoveryNotice(
                        'The app could not be reached. Check that it is still running and try again.',
                    ),
            });
        } catch {
            // The request callbacks show safe messages; never display raw transport data.
        }
    }

    return (
        <WorkspaceLayout>
            <Head title="Add your email" />
            {hasAccounts && (
                <Link
                    href={index()}
                    className="text-muted-foreground hover:text-foreground mb-6 inline-flex items-center gap-2 text-sm"
                >
                    <ArrowLeft className="size-4" />
                    Back to accounts
                </Link>
            )}
            <div className="mb-8">
                <span className="mb-4 inline-flex rounded-full bg-teal-100 px-3 py-1 text-xs font-medium text-teal-900 dark:bg-teal-950 dark:text-teal-200">
                    {hasAccounts
                        ? 'One workspace for all your mail'
                        : 'Welcome to Letter'}
                </span>
                <h1 className="text-3xl font-semibold tracking-tight">
                    Add your email
                </h1>
                <p className="text-muted-foreground mt-3 max-w-xl text-sm leading-6">
                    Bring your inbox to this device. Sign in with your provider,
                    or use the server settings from your email service.
                </p>
            </div>
            <section className="bg-background mb-6 grid gap-4 rounded-2xl border p-6 shadow-sm">
                <div>
                    <h2 className="text-sm font-semibold">
                        Gmail, Outlook and Microsoft 365
                    </h2>
                    <p className="text-muted-foreground mt-1 text-xs leading-5">
                        Sign in with your provider in your browser. Letter never
                        asks for these passwords.
                    </p>
                </div>
                <div className="flex flex-wrap items-start gap-3">
                    {(['gmail', 'microsoft'] as const).map((provider) => (
                        <SignInButton
                            key={provider}
                            provider={provider}
                            available={
                                secureStorageAvailable &&
                                signInProviders[provider]
                            }
                            loginHint={discovery.data.email}
                        />
                    ))}
                </div>
                {!(signInProviders.gmail && signInProviders.microsoft) && (
                    <p className="text-muted-foreground text-xs leading-5">
                        Sign-in for{' '}
                        {[
                            !signInProviders.gmail && 'Google',
                            !signInProviders.microsoft && 'Microsoft',
                        ]
                            .filter(Boolean)
                            .join(' and ')}{' '}
                        isn’t set up in this build of Letter.
                    </p>
                )}
            </section>
            <h2 className="mb-3 flex items-center gap-2 text-sm font-semibold">
                <Mail className="size-4 text-teal-700 dark:text-teal-300" />
                Other email · IMAP or POP3
            </h2>
            <Button asChild variant="outline" className="mb-6">
                <Link href={testImap()}>Test IMAP connection first</Link>
            </Button>
            {!secureStorageAvailable && (
                <div
                    role="status"
                    className="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100"
                >
                    Open the Letter desktop app on Windows or macOS to save your
                    email passwords securely. You can still test an IMAP
                    connection without saving credentials using the button
                    above.
                </div>
            )}
            <Form
                {...store.form()}
                resetOnSuccess
                resetOnError={[
                    'imap_password',
                    'pop3_password',
                    'smtp_password',
                ]}
                className="bg-background grid gap-6 rounded-2xl border p-6 shadow-sm"
            >
                {({ errors, processing }) => (
                    <>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Account name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    placeholder="Personal or Work"
                                    maxLength={255}
                                    required
                                    aria-invalid={!!errors.name}
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    name="email"
                                    type="email"
                                    placeholder="you@example.com"
                                    maxLength={255}
                                    autoComplete="email"
                                    required
                                    onChange={(event) =>
                                        discovery.setData(
                                            'email',
                                            event.target.value,
                                        )
                                    }
                                    aria-invalid={
                                        !!(
                                            errors.email ??
                                            discovery.errors.email
                                        )
                                    }
                                />
                                <InputError
                                    message={
                                        errors.email ?? discovery.errors.email
                                    }
                                />
                            </div>
                        </div>
                        <div className="flex flex-wrap items-center gap-3">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={findSettings}
                                disabled={
                                    discovery.processing ||
                                    discovery.data.email.trim() === ''
                                }
                            >
                                {discovery.processing ? (
                                    <Spinner />
                                ) : (
                                    <Search className="size-4" />
                                )}
                                {discovery.processing
                                    ? 'Looking up settings…'
                                    : 'Find server settings'}
                            </Button>
                            <p
                                role="status"
                                className="text-muted-foreground max-w-md text-xs leading-5"
                            >
                                {discoveryNotice ??
                                    'Looks up your provider’s server settings. Only your email domain is shared.'}
                            </p>
                        </div>
                        <fieldset className="grid gap-3">
                            <legend className="mb-3 text-sm font-semibold">
                                How should Letter get your mail?
                            </legend>
                            <div className="grid gap-3 sm:grid-cols-2">
                                {INCOMING_CHOICES.map((choice) => (
                                    <label
                                        key={choice.value}
                                        className={cn(
                                            'flex cursor-pointer items-start gap-3 rounded-xl border p-4',
                                            incoming === choice.value &&
                                                'border-teal-600 ring-1 ring-teal-600',
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="incoming_protocol"
                                            value={choice.value}
                                            checked={incoming === choice.value}
                                            onChange={() =>
                                                setIncoming(choice.value)
                                            }
                                            className="mt-1 accent-teal-700"
                                        />
                                        <span>
                                            <span className="block text-sm font-medium">
                                                {choice.label}
                                            </span>
                                            <span className="text-muted-foreground block text-xs leading-5">
                                                {choice.description}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                            <InputError message={errors.incoming_protocol} />
                        </fieldset>
                        <ServerSettings
                            key={incoming}
                            protocol={incoming}
                            errors={errors}
                            defaults={discovered?.[incoming]}
                            passwordEntryAllowed={secureStorageAvailable}
                        >
                            {incoming === 'pop3' && (
                                <ServerCopiesSetting
                                    error={errors.pop3_delete_after_days}
                                />
                            )}
                        </ServerSettings>
                        <ServerSettings
                            protocol="smtp"
                            errors={errors}
                            defaults={discovered?.smtp}
                            passwordEntryAllowed={secureStorageAvailable}
                        />
                        <InputError message={errors.credentials} />
                        <div className="flex flex-wrap items-center justify-between gap-4 border-t pt-5">
                            <p className="text-muted-foreground flex max-w-sm items-start gap-2 text-xs leading-5">
                                <ShieldCheck className="mt-0.5 size-4 shrink-0" />
                                Passwords stay protected on this device. After
                                saving, test the connection from Accounts, then
                                sync your mail.
                            </p>
                            <Button
                                type="submit"
                                disabled={processing || !secureStorageAvailable}
                                className="bg-teal-800 text-white hover:bg-teal-900"
                            >
                                {processing ? 'Saving…' : 'Save account'}
                                <ArrowRight className="size-4" />
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </WorkspaceLayout>
    );
}
