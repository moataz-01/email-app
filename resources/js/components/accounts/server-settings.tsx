import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { ServerSettingsValues } from '@/types/mail';

type Protocol = 'imap' | 'pop3' | 'smtp';

const LEGENDS: Record<Protocol, string> = {
    imap: 'Incoming mail · IMAP',
    pop3: 'Incoming mail · POP3',
    smtp: 'Outgoing mail · SMTP',
};

const DEFAULT_PORTS: Record<Protocol, number> = {
    imap: 993,
    pop3: 995,
    smtp: 587,
};

export function ServerSettings({
    protocol,
    errors,
    passwordEntryAllowed,
    defaults = null,
    passwordRequired = true,
    passwordHint,
    children,
}: {
    protocol: Protocol;
    errors: Record<string, string>;
    passwordEntryAllowed: boolean;
    defaults?: ServerSettingsValues | null;
    passwordRequired?: boolean;
    passwordHint?: string;
    /** Extra settings shown at the end of this server's section. */
    children?: ReactNode;
}) {
    const incoming = protocol !== 'smtp';
    const field = (name: string) => `${protocol}_${name}`;
    // Remount only the prefilled fields when new defaults arrive, so a typed password survives.
    const defaultsKey = JSON.stringify(defaults);
    return (
        <fieldset className="grid gap-4 rounded-xl border p-5">
            <legend className="px-2 text-sm font-semibold">
                {LEGENDS[protocol]}
            </legend>
            <div className="grid gap-4 sm:grid-cols-[1fr_100px]">
                <div className="grid gap-2">
                    <Label htmlFor={field('host')}>Server hostname</Label>
                    <Input
                        key={defaultsKey}
                        id={field('host')}
                        name={field('host')}
                        placeholder={`${protocol === 'pop3' ? 'pop' : protocol}.example.com`}
                        defaultValue={defaults?.host}
                        required
                        maxLength={253}
                        aria-invalid={!!errors[field('host')]}
                    />
                    <InputError message={errors[field('host')]} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor={field('port')}>Port</Label>
                    <Input
                        key={defaultsKey}
                        id={field('port')}
                        name={field('port')}
                        type="number"
                        min={1}
                        max={65535}
                        defaultValue={defaults?.port ?? DEFAULT_PORTS[protocol]}
                        required
                        aria-invalid={!!errors[field('port')]}
                    />
                    <InputError message={errors[field('port')]} />
                </div>
            </div>
            <div className="grid gap-2">
                <Label htmlFor={field('encryption')}>Connection security</Label>
                <select
                    key={defaultsKey}
                    id={field('encryption')}
                    name={field('encryption')}
                    defaultValue={
                        defaults?.encryption ?? (incoming ? 'tls' : 'starttls')
                    }
                    className="bg-background focus-visible:ring-ring h-10 rounded-md border px-3 text-sm focus-visible:ring-2"
                >
                    <option value="tls">SSL/TLS</option>
                    <option value="starttls">STARTTLS</option>
                </select>
                <InputError message={errors[field('encryption')]} />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor={field('username')}>Username</Label>
                    <Input
                        key={defaultsKey}
                        id={field('username')}
                        name={field('username')}
                        autoComplete="off"
                        placeholder="Usually your email address"
                        defaultValue={defaults?.username}
                        required
                        maxLength={255}
                        aria-invalid={!!errors[field('username')]}
                    />
                    <InputError message={errors[field('username')]} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor={field('password')}>
                        Password or app password
                    </Label>
                    <Input
                        id={field('password')}
                        name={field('password')}
                        type="password"
                        autoComplete="off"
                        required={passwordRequired}
                        maxLength={4096}
                        disabled={!passwordEntryAllowed}
                        aria-describedby={
                            passwordHint ? field('password-hint') : undefined
                        }
                        aria-invalid={!!errors[field('password')]}
                    />
                    {passwordHint && (
                        <p
                            id={field('password-hint')}
                            className="text-muted-foreground text-xs"
                        >
                            {passwordHint}
                        </p>
                    )}
                    <InputError message={errors[field('password')]} />
                </div>
            </div>
            {children}
        </fieldset>
    );
}
