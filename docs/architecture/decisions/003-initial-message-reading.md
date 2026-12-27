# ADR-003: Plain-text reading before HTML rendering

## Status

Accepted; amended in M9 (2026-12-14) for HTML mail

## Context

The starter kit has no HTML sanitizer or isolated email renderer. Email HTML and attachment names are untrusted inputs; a desktop browser context raises the consequence of script execution.

## Decision

The initial reading pane displays cached plain text through React's escaped text rendering. Raw HTML is hidden from model serialization and is not sent to the reading pane. HTML-only messages show an explicit unavailable-body state. No remote images, embedded frames, clickable untrusted URLs, or attachment file operations are enabled in this increment.

## Alternatives Considered

- Render raw HTML directly: rejected due to script execution and tracking risks.
- Build a sanitizer with regular expressions: rejected; real email markup needs a maintained parser/sanitizer and isolated rendering policy.

## Consequences

Plain-text messages are readable safely now. Rich HTML, CID resolution, attachments, external link handling, and privacy controls remain later work, with their own security tests and dependency review.

## Amendment (M9, 2026-12-14): sanitized HTML in an isolated frame

The decision above stands for plain-text mail. For mail with an HTML part:

- The sync keeps the best HTML part (up to 5 MiB; larger parts fall back to text with a notice). Raw HTML stays out of model serialization and Inertia props; the page receives only `has_html` and `has_remote_images`.
- `GET accounts/{account}/messages/{message}/html` returns a document sanitized with `symfony/html-sanitizer` (a maintained, DOM-based Symfony component). It keeps safe elements and inline `style`, drops scripts, forms, frames, objects, `<style>` blocks and meta refresh, allows only `http`, `https` and `mailto` links, and forces `target="_blank" rel="noopener noreferrer"`.
- The response carries its own Content-Security-Policy (`default-src 'none'`, `sandbox allow-same-origin`, no scripts, `form-action 'none'`, `frame-ancestors 'self'`), `nosniff`, `no-referrer` and `no-store`. The reading pane shows it in an `<iframe sandbox="allow-same-origin">`, so nothing in the message can run script, even if the sanitizer missed something.
- Remote images and other remote resources are blocked by the CSP until the user chooses "Show images" for that message (`remote_images=1` widens `img-src` only). `cid:` images are embedded from cached attachments as `data:` URIs.
- Link clicks are handled by the reading pane: the desktop app opens them in the system browser through `POST mail/links` (desktop only, `http`/`https`/`mailto` only, rate-limited); the browser workspace opens a new tab with `noopener`.

Remembering "show images" per sender, attachment files on disk and bodies downloaded on demand remain later work.
