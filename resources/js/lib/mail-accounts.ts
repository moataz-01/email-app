import type { MailAccount } from '@/types/mail';

type AccountKind = Pick<MailAccount, 'provider' | 'status'>;

export type SignInProvider = 'gmail' | 'microsoft';

/** Gmail and Microsoft accounts sign in with their provider instead of a password. */
export function usesSignIn(account: AccountKind): boolean {
    return account.provider === 'gmail' || account.provider === 'microsoft';
}

/** Every real account sends through its own SMTP server; sample accounts never do. */
export function canSendFrom(account: AccountKind): boolean {
    return account.status !== 'demo';
}

/**
 * Accounts whose mail Letter downloads right now, over IMAP or POP3:
 * not samples, and not waiting for the user to sign in again.
 */
export function syncsMail(account: AccountKind): boolean {
    return (
        (account.provider === 'imap_smtp' ||
            account.provider === 'pop3_smtp' ||
            usesSignIn(account)) &&
        account.status !== 'demo' &&
        account.status !== 'needs_sign_in'
    );
}
