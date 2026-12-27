import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft, Save, ShieldCheck } from 'lucide-react';
import { ServerCopiesSetting } from '@/components/accounts/server-copies-setting';
import { ServerSettings } from '@/components/accounts/server-settings';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import WorkspaceLayout from '@/layouts/workspace-layout';
import { index, update } from '@/routes/accounts';
import type { EditableMailAccount, ServerSettingsValues } from '@/types/mail';

function savedServer(
    account: EditableMailAccount,
    protocol: 'imap' | 'pop3' | 'smtp',
): ServerSettingsValues | null {
    const host = account[`${protocol}_host`];
    const port = account[`${protocol}_port`];
    const encryption = account[`${protocol}_encryption`];
    const username = account[`${protocol}_username`];

    return host && port && encryption && username
        ? { host, port, encryption, username }
        : null;
}

export default function EditAccount({
    account,
    secureStorageAvailable,
}: {
    account: EditableMailAccount;
    secureStorageAvailable: boolean;
}) {
    const passwordHint =
        'Leave blank to keep the saved password. Required if you change the server.';
    const incoming = account.provider === 'pop3_smtp' ? 'pop3' : 'imap';

    return (
        <WorkspaceLayout>
            <Head title={`Edit ${account.name}`} />
            <Link
                href={index()}
                className="text-muted-foreground hover:text-foreground mb-6 inline-flex items-center gap-2 text-sm"
            >
                <ArrowLeft className="size-4" />
                Back to accounts
            </Link>
            <div className="mb-8">
                <h1 className="text-3xl font-semibold tracking-tight">
                    Edit account
                </h1>
                <p className="text-muted-foreground mt-3 max-w-xl text-sm leading-6">
                    Change how Letter connects to {account.email}. Changing a
                    server or password clears the last connection test, so test
                    the connection again after saving.
                </p>
            </div>
            {!secureStorageAvailable && (
                <div
                    role="status"
                    className="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100"
                >
                    Open the Letter desktop app on Windows or macOS to change
                    saved passwords. You can still edit other settings here.
                </div>
            )}
            <Form
                {...update.form(account.id)}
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
                                    defaultValue={account.name}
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
                                    defaultValue={account.email}
                                    maxLength={255}
                                    autoComplete="email"
                                    required
                                    aria-invalid={!!errors.email}
                                />
                                <InputError message={errors.email} />
                            </div>
                        </div>
                        <ServerSettings
                            protocol={incoming}
                            errors={errors}
                            defaults={savedServer(account, incoming)}
                            passwordEntryAllowed={secureStorageAvailable}
                            passwordRequired={false}
                            passwordHint={passwordHint}
                        >
                            {incoming === 'pop3' && (
                                <ServerCopiesSetting
                                    error={errors.pop3_delete_after_days}
                                    defaultDays={account.pop3_delete_after_days}
                                />
                            )}
                        </ServerSettings>
                        <ServerSettings
                            protocol="smtp"
                            errors={errors}
                            defaults={savedServer(account, 'smtp')}
                            passwordEntryAllowed={secureStorageAvailable}
                            passwordRequired={false}
                            passwordHint={passwordHint}
                        />
                        <InputError message={errors.credentials} />
                        <div className="flex flex-wrap items-center justify-between gap-4 border-t pt-5">
                            <p className="text-muted-foreground flex max-w-sm items-start gap-2 text-xs leading-5">
                                <ShieldCheck className="mt-0.5 size-4 shrink-0" />
                                Saved passwords stay encrypted on this device
                                and are never shown again.
                            </p>
                            <Button
                                type="submit"
                                disabled={processing}
                                className="bg-teal-800 text-white hover:bg-teal-900"
                            >
                                <Save className="size-4" />
                                {processing ? 'Saving…' : 'Save changes'}
                            </Button>
                        </div>
                    </>
                )}
            </Form>
        </WorkspaceLayout>
    );
}
