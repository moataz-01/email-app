export type MailAccount = {
    id: number;
    name: string;
    email: string;
    provider: 'imap_smtp' | 'pop3_smtp' | 'gmail' | 'microsoft';
    status: string;
    last_synced_at: string | null;
    sync_status: 'idle' | 'queued' | 'syncing' | 'synced' | 'failed';
    sync_error: string | null;
    imap_status: string | null;
    pop3_status: string | null;
    smtp_status: string | null;
    pop3_delete_after_days: number | null;
    last_connection_tested_at: string | null;
};

/** How an account's mail arrives: IMAP keeps folders in step with the server, POP3 downloads the inbox. */
export type IncomingProtocol = 'imap' | 'pop3';

export type Mailbox = {
    id: number;
    mail_account_id: number;
    name: string;
    kind: string;
};

export type MailFilters = {
    account: number | null;
    mailbox: number | null;
    view: 'inbox' | 'starred' | 'all';
    q: string;
};

export type MailMessage = {
    id: number;
    mail_account_id: number;
    mail_thread_id: number | null;
    subject: string;
    from_name: string | null;
    from_email: string | null;
    snippet: string;
    received_at: string;
    is_read: boolean;
    is_starred: boolean;
    has_attachments: boolean;
};

export type SelectedMessage = MailMessage & {
    text: string | null;
    /** The message has a formatted (HTML) version, served sanitized from its own route. */
    has_html: boolean;
    /** The formatted version asks for images from the internet, which stay blocked until the user shows them. */
    has_remote_images: boolean;
    content_notice: string | null;
    has_source: boolean;
    recipients: { kind: string; name: string | null; email: string }[];
    attachments: {
        id: number;
        filename: string;
        mime_type: string;
        size: number;
        is_downloadable: boolean;
    }[];
};

export type MailCompositionMode = 'reply' | 'reply_all' | 'forward';

export type MailComposition = {
    account: string;
    mode: MailCompositionMode;
    original_message: number;
    to: string;
    cc: string;
    bcc: string;
    subject: string;
    body: string;
    forward_attachments: number[];
    cached_attachments: { id: number; filename: string; size: number }[];
    attachment_notice: string | null;
};

export type MailPage = {
    accounts: MailAccount[];
    mailboxes: Mailbox[];
    filters: MailFilters;
    messages: {
        data: MailMessage[];
        next_cursor: string | null;
        prev_cursor: string | null;
    };
    selectedMessage: SelectedMessage | null;
};

export type ServerSettingsValues = {
    host: string;
    port: number;
    encryption: 'tls' | 'starttls';
    username: string;
};

export type DiscoveredMailSettings = {
    source: 'known' | 'autoconfig' | 'ispdb' | 'mx' | 'srv' | 'probe';
    sign_in: 'gmail' | 'microsoft' | null;
    imap: ServerSettingsValues | null;
    smtp: ServerSettingsValues | null;
    pop3: ServerSettingsValues | null;
};

export type EditableMailAccount = {
    id: number;
    name: string;
    email: string;
    provider: MailAccount['provider'];
    imap_host: string | null;
    imap_port: number | null;
    imap_encryption: 'tls' | 'starttls' | null;
    imap_username: string | null;
    pop3_host: string | null;
    pop3_port: number | null;
    pop3_encryption: 'tls' | 'starttls' | null;
    pop3_username: string | null;
    pop3_delete_after_days: number | null;
    smtp_host: string | null;
    smtp_port: number | null;
    smtp_encryption: 'tls' | 'starttls' | null;
    smtp_username: string | null;
};
