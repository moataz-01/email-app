import { Form } from '@inertiajs/react';
import { LogIn } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { SignInProvider } from '@/lib/mail-accounts';
import { store as startSignIn } from '@/routes/accounts/sign-in';

const providerNames: Record<SignInProvider, string> = {
    gmail: 'Google',
    microsoft: 'Microsoft',
};

const looksLikeEmail = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/**
 * Starts provider sign-in. The consent page opens in the user's own browser, never inside Letter.
 */
export function SignInButton({
    provider,
    available,
    loginHint = '',
    label,
}: {
    provider: SignInProvider;
    available: boolean;
    loginHint?: string;
    label?: string;
}) {
    const hint = loginHint.trim();

    return (
        <Form {...startSignIn.form(provider)}>
            {({ errors, processing }) => (
                <div className="grid gap-1">
                    {looksLikeEmail.test(hint) && (
                        <input type="hidden" name="login_hint" value={hint} />
                    )}
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={!available || processing}
                    >
                        {processing ? (
                            <Spinner />
                        ) : (
                            <LogIn className="size-4" />
                        )}
                        {label ?? `Sign in with ${providerNames[provider]}`}
                    </Button>
                    <InputError message={errors.sign_in ?? errors.login_hint} />
                </div>
            )}
        </Form>
    );
}
