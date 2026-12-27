# ADR-007: Sign in with Google and Microsoft

## Status

Accepted. Fulfils the OAuth follow-up in ADR-002. Makes one narrow exception to NativePHP's process-secret gate, which ADR-004 keeps.

## Context

Gmail and Google Workspace never receive a password from Letter: setup rejects Gmail addresses. Microsoft refuses password (basic) authentication for Outlook.com and Microsoft 365 IMAP and SMTP. Both providers accept OAuth 2.0 access tokens over IMAP and SMTP with the SASL XOAUTH2 mechanism.

Letter is a desktop app with no server of its own, so it is an OAuth public client. RFC 8252 says such a client must use the system browser, not an embedded web view, and should receive the authorization response on a loopback redirect. Google's Desktop-app clients and Microsoft's mobile-and-desktop clients both allow `http://127.0.0.1` on any port.

NativePHP registers a global middleware that refuses any request without the app's secret cookie or `X-NativePHP-Secret` header. The user's browser has neither, so it would be refused when the provider sends it back.

## Decision

**Flow.**

- Use the authorization code grant with PKCE (S256), a 256-bit random `state`, and a 384-bit code verifier.
- The state, verifier and redirect URI go into the cache for 10 minutes and are consumed under a lock, so each state works at most once. The cache is used because the app window and the user's browser share no session.
- "Sign in with …" opens the consent page with `Shell::openExternal`. The redirect is `http://127.0.0.1:{app port}/oauth/callback`.
- While the user signs in, the app window shows a waiting page. It polls a separate random flow id, never the state.

**Callback.**

- `NativeBrowserGate` replaces NativePHP's gate through the container. It lets through exactly `GET /oauth/callback`; every other path and method still needs the app secret. `EnsureLocalWorkspace` still requires a loopback address and a localhost host.
- The callback acts only on a known, unexpired, unused state. A provider error, a failed token exchange, or an ID token whose issuer, audience, expiry or (for Google) verified address does not check out creates no account.
- The ID token arrives directly from the token endpoint over TLS, so its signature is not verified (OpenID Connect Core 3.1.3.7). Its claims still are, so a token minted for another client is refused.
- The page shown in the browser contains only a fixed title and message. It is sent with `no-store` and `Referrer-Policy: no-referrer`.

**Scopes.**

- Google: `openid email https://mail.google.com/`, with `access_type=offline` and `prompt=consent` so a refresh token is returned.
- Microsoft: `openid email offline_access` plus `https://outlook.office.com/IMAP.AccessAsUser.All` and `SMTP.Send`, on the `common` tenant by default.
- POP and anything beyond mail are not requested.

**Tokens.**

- Refresh token, access token and expiry are stored only through `CredentialStore`, under the same platform protection as passwords (ADR-002).
- `MailAccessTokens` refreshes a token that expires within 60 seconds. A per-account lock serializes concurrent refreshes, and rotated refresh tokens (Microsoft) are saved.
- `invalid_grant` marks the account `needs_sign_in`. That stops scheduled sync and offers "Sign in again". Network failures are temporary and change nothing.
- Signing in again with the same provider and address updates the existing account.

**Protocols.**

- `MailServerConnections` builds IMAP and SMTP settings with the account's own method: a saved password, or a current access token.
- IMAP sends `AUTHENTICATE XOAUTH2`, inline when SASL-IR is advertised. A provider error continuation is answered with an empty line and reported as an authentication failure.
- SMTP uses only Symfony's XOAUTH2 authenticator for signed-in accounts and only CRAM-MD5, PLAIN or LOGIN for password accounts. A token never falls back to a password, and a password is never sent as a token.

**Folders.** Virtual folders flagged `\All`, `\Flagged` or `\Important` (RFC 6154, RFC 8457) are not synced. This keeps Gmail from storing each message two or three times.

**Configuration.**

- Client IDs come from `GOOGLE_OAUTH_CLIENT_ID` and `MICROSOFT_OAUTH_CLIENT_ID`. A provider with no client ID has no sign-in button and returns 404.
- Google's Desktop-app client secret is documented by Google as non-confidential and must ship in the app. It is named `GOOGLE_OAUTH_CLIENT_SECRET_DESKTOP` so that NativePHP's `*_SECRET` bundle cleanup keeps it; a test guards this.
- Microsoft public clients have no secret.

## Alternatives Considered

- **Embedded web view for consent:** forbidden by RFC 8252 and blocked by Google, and it would let the app see the user's password.
- **Custom URL scheme (deep link):** Google no longer offers it for desktop clients, and any other app can register the same scheme.
- **Disable NativePHP's gate, or exempt a path prefix:** exposes local mail data to other local programs and web pages.
- **A temporary loopback listener in a child process:** avoids the gate exception, but adds a process, a port race and coordination between processes. The single-use state already gives the callback nothing to act on without the app's own request.
- **Password or app-password sign-in for Gmail and Microsoft:** Google discourages it and Microsoft no longer accepts it.

## Consequences

- People can add Gmail, Google Workspace, Outlook.com and Microsoft 365 accounts without giving Letter a password.
- Sync, send and connection tests work the same way for every account.
- Archived Gmail messages that have no other label live only in "All Mail", so Letter does not show them until a later milestone adds label-aware sync.
- Releases need registered client IDs. Google requires app verification, a privacy policy and a homepage for the restricted `https://mail.google.com/` scope, and unverified apps are limited to test users. Microsoft needs a public-client app registration with `http://127.0.0.1` as a redirect URI. If the portal refuses that address, add it in the app manifest.
- Removing an account deletes its tokens from this device but does not revoke the grant at the provider. The user can revoke it in their Google or Microsoft account settings.
- End-to-end consent with real providers can only be confirmed with registered clients, as part of M10 acceptance.

References: [RFC 8252 OAuth 2.0 for native apps](https://www.rfc-editor.org/rfc/rfc8252), [RFC 7636 PKCE](https://www.rfc-editor.org/rfc/rfc7636), [Google OAuth for desktop apps](https://developers.google.com/identity/protocols/oauth2/native-app), [Google XOAUTH2](https://developers.google.com/workspace/gmail/imap/xoauth2-protocol), [Microsoft IMAP/POP/SMTP with OAuth](https://learn.microsoft.com/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth), [Microsoft redirect URI rules](https://learn.microsoft.com/entra/identity-platform/reply-url).
