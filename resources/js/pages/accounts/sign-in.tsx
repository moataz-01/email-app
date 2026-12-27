import { Head, Link, usePoll } from '@inertiajs/react';
import { ArrowLeft, ExternalLink, TriangleAlert } from 'lucide-react';
import { useEffect } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import WorkspaceLayout from '@/layouts/workspace-layout';
import { create } from '@/routes/accounts';

type SignInStatus = {
    status: 'pending' | 'failed';
    provider: string | null;
    message: string | null;
};

export default function SignIn({ signIn }: { signIn: SignInStatus }) {
    const pending = signIn.status === 'pending';
    // Keep checking while the user is in their browser; the server redirects here once sign-in finishes.
    const { stop } = usePoll(
        2000,
        { only: ['signIn'] },
        { autoStart: pending, keepAlive: true },
    );
    useEffect(() => {
        if (!pending) {
            stop();
        }
    }, [pending, stop]);

    return (
        <WorkspaceLayout>
            <Head title="Sign in" />
            <Link
                href={create()}
                className="text-muted-foreground hover:text-foreground mb-6 inline-flex items-center gap-2 text-sm"
            >
                <ArrowLeft className="size-4" />
                {pending ? 'Cancel and go back' : 'Back to Add email account'}
            </Link>
            <div
                role="status"
                className="bg-background grid max-w-xl gap-4 rounded-2xl border p-8 shadow-sm"
            >
                {pending ? (
                    <>
                        <ExternalLink className="size-8 text-teal-700 dark:text-teal-300" />
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Continue in your browser
                        </h1>
                        <p className="text-muted-foreground text-sm leading-6">
                            Finish signing in to {signIn.provider} in the
                            browser window that just opened. Letter never sees
                            your password. This page moves on by itself when
                            you’re done.
                        </p>
                        <p className="text-muted-foreground flex items-center gap-2 text-sm">
                            <Spinner />
                            Waiting for {signIn.provider}…
                        </p>
                    </>
                ) : (
                    <>
                        <TriangleAlert className="size-8 text-amber-600" />
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Sign-in didn’t finish
                        </h1>
                        <p className="text-muted-foreground text-sm leading-6">
                            {signIn.message}
                        </p>
                        <Button asChild variant="outline" className="w-fit">
                            <Link href={create()}>Try again</Link>
                        </Button>
                    </>
                )}
            </div>
        </WorkspaceLayout>
    );
}
