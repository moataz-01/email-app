import { http, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { html as messageHtml, links } from '@/routes/mail';
import type { SelectedMessage } from '@/types/mail';

const MIN_HEIGHT = 160;

/**
 * The formatted view of a message: sanitized HTML from its own route, in a frame sandboxed without scripts,
 * forms or navigation (ADR-003). Letter itself reads the frame to size it and to open clicked links outside the app.
 */
export function MessageHtmlFrame({
    message,
    showRemoteImages,
}: {
    message: SelectedMessage;
    showRemoteImages: boolean;
}) {
    const frame = useRef<HTMLIFrameElement>(null);
    const [height, setHeight] = useState(MIN_HEIGHT);
    const desktopApp = usePage().props.desktopApp === true;
    const source = messageHtml(
        { account: message.mail_account_id, message: message.id },
        showRemoteImages ? { query: { remote_images: 1 } } : undefined,
    ).url;

    const measure = useCallback(() => {
        const document = frame.current?.contentDocument;
        if (document?.documentElement) {
            setHeight(
                Math.max(MIN_HEIGHT, document.documentElement.scrollHeight),
            );
        }
    }, []);

    const openLink = useCallback(
        (event: MouseEvent) => {
            const target = event.target;
            const link =
                target instanceof Element
                    ? target.closest<HTMLAnchorElement>('a[href]')
                    : null;
            if (!link) {
                return;
            }
            event.preventDefault();
            const url = link.href;
            if (!/^(https?:|mailto:)/i.test(url)) {
                return;
            }
            if (desktopApp) {
                void http
                    .getClient()
                    .request({
                        method: 'post',
                        url: links.url(),
                        data: { url },
                    })
                    .catch(() => undefined);
            } else {
                window.open(url, '_blank', 'noopener,noreferrer');
            }
        },
        [desktopApp],
    );

    useEffect(() => {
        const element = frame.current;
        if (!element) {
            return;
        }
        const observer = new ResizeObserver(measure);
        observer.observe(element);

        return () => observer.disconnect();
    }, [measure]);

    return (
        <iframe
            ref={frame}
            key={source}
            src={source}
            title="Message content"
            sandbox="allow-same-origin"
            referrerPolicy="no-referrer"
            onLoad={() => {
                const document = frame.current?.contentDocument;
                document?.addEventListener('click', openLink);
                document?.addEventListener('auxclick', openLink);
                measure();
            }}
            style={{ height }}
            className="w-full rounded-lg border bg-white"
        />
    );
}
