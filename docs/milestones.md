# Email client implementation ledger

## Server settings for domains that publish nothing (2026-12-27)

Repository findings: after installing 0.1.0, the owner reported that server settings were not detected. The installed app's own PHP finds the settings of Yahoo, iCloud, GMX, Fastmail and Zoho, so the lookup works. It stops when a domain has no autoconfig, ISPDB entry, usable MX provider or SRV records, which is common for company and web-hosting domains. For addresses hosted by Google or Microsoft, the page pointed to a sign-in button that is switched off in builds without client IDs.

Objective: suggest working settings for domains that publish none, without sending anything about the user, and say plainly when an address can't be added yet.

Definition of Done:

- [x] When every published source is empty, Letter tries `mail.`, `imap.` and `pop.` names, and the mail exchanger if it is in the address's own domain. Another company's server is never suggested.
- [x] A server is suggested only when it answers with the right greeting over TLS with a valid certificate. SMTP on port 587 must switch to TLS. Nothing is signed in to, and neither the address nor a password is sent.
- [x] No new server is tried more than 20 seconds after the lookup started, and each attempt ends within 5 seconds, not counting the system's own DNS lookup.
- [x] The page says that such settings were found by trying, and asks the user to check them. For Google and Microsoft addresses it says when that sign-in isn't set up in this build.
- [x] The privacy policy draft describes the new lookup.
- [x] Relevant tests, PHPStan, Pint, TypeScript, lint and build pass.
- [ ] Not verified: the owner's own domain, and the change inside a packaged app.

Verification evidence:

- Tests were written first. Five discovery tests failed because no names were tried, and all 13 probe tests failed because the class did not exist. Breaking the domain, lookalike-domain, time-limit and STARTTLS rules on purpose makes a test fail; the STARTTLS test had to be strengthened for that.
- One existing test changed: "an address with no published settings returns nothing to prefill" now uses a fake probe, so that it does not reach the network.
- With the installed app's PHP and certificate list, the probe accepted live IMAP, POP3 and SMTP servers of GMX and Fastmail. It refused an expired certificate, a certificate for another name, a web server and a name that does not exist. With every published source emptied, the lookup found the IMAP and SMTP servers of GMX, Fastmail and Zoho in about 10 seconds each.
- In the browser, the Microsoft message came from a real lookup. The message for settings found by trying was checked with a simulated answer.

## M10 — Release readiness (2026-12-27)

Repository findings:

- `release.yml` has never run, and reading it against NativePHP 2.6 and electron-builder shows it would not give a correct release:
    - The two macOS jobs each publish their own `latest-mac.yml`. The later one overwrites the other, so Macs of one architecture would get no updates or the wrong ones.
    - NativePHP ignores the exit code of the Electron build, and its notarization hook only logs errors. A failed or un-notarized build looks successful.
    - Parallel jobs upload to the same draft before anything has been checked, and no tests run first.
    - The Mac certificate is also passed to the Windows job, where electron-builder would use it to sign the Windows installer. When it is missing, the empty value makes the macOS build fail instead of skipping signing.
- A bundle built from a checkout contains `tests`, `docs`, `.agents`, `.claude`, `.github` and other development files. On a developer's machine it also contains `bootstrap/ssr`. With that bundle present, Inertia posts every page's props, including mail, to whatever listens on `127.0.0.1:13714`.
- Sent copies may take 120 seconds, but the database queue hands a job to another worker after 90 seconds, so a slow upload could store the copy twice.
- NativePHP asks for a single-instance lock only when a deep-link scheme is set. None is, so on Windows a second start opens a second Letter on the same database.
- The help dialog describes an early version, and the app never shows its version number.
- There is no homepage, privacy policy, release notes or acceptance checklist.

Objective: make a tagged release produce correct, checked installers for Windows and macOS, prove the Windows installer on this machine, and leave a short, exact list of the steps only the owner can do.

Definition of Done, recorded before implementation:

- [x] A `v*` tag runs the tests, builds Windows x64 and both Mac architectures without publishing, checks the results, and only then creates one draft GitHub release with every file. Any failure creates no release.
- [x] The checks fail when an installer or update file is missing, when the update file does not match the installers, or when signing is configured but a signature or notarization is not valid. Without signing secrets the build still works and is clearly reported as unsigned.
- [x] The bundle leaves out development files, server-rendering output and private local files.
- [x] A queued job is never handed to a second worker while the first may still be running.
- [x] Starting Letter again on Windows brings the running window forward instead of opening a second copy.
- [x] The app shows its version, and its help text matches what it does.
- [x] Drafts of the homepage, privacy policy and first release notes exist, and an owner's guide covers one-time setup, releasing and the acceptance checklist. The drafts cannot be published while owner details are missing.
- [x] An unsigned Windows installer is built from a clean copy with release settings. The packaged app starts, creates its database, shows Letter, keeps its data after a restart, and refuses a second copy.
- [x] Relevant tests, PHPStan, Pint, TypeScript, lint and build pass.
- [ ] Only the owner can do these: app ID and publisher details, signing certificates, Google and Microsoft client registration and Google verification, publishing the pages and the release, and acceptance on real Macs, Windows and mail accounts, including an update from one version to the next.

Verification evidence — M10:

- New tests cover 13 packaging exclusions and the `retry_after` margin over every job and worker timeout, which failed before the fix. Tests for showing the window when Letter is started again (a second start, and a web link whose address is ignored) and for the version reaching the page were written together with the code. Opening the main window moved to `OpenMainWindow`, which the provider and the `ShowMainWindow` listener share.
- Release workflow. YAML parses, and its shell steps were run here:
    - The version step refuses `v1.0`, `v1.0.0-beta.1`, `v01.0.0`, the placeholder app ID and missing release notes. The signing step accepts none or all of a system's secrets and stops on a partial set.
    - `check-installers.sh` passed a mock two-architecture Mac build and refused nine broken ones: a missing Intel zip, a changed file, an update file with one architecture, a wrong version, missing PHP, a build secret in the app, the server-rendering bundle, a missing Intel app, and debugging left on.
    - The signature and notarization steps need real certificates and have not been run.
    - On GitHub, the first `v0.1.0` run failed and created no release: PHP for Windows starts without `fileinfo` and `zip`, which Composer needs. After enabling them, the tests, the Windows build and both Mac builds passed, and the workflow created one unsigned draft pre-release with 12 files. The Mac job needed a second attempt, because GitHub had no free Mac runner.
- Windows build from a clean copy, with the workflow's own environment step, version 0.1.0 and a test app ID: `composer install`, `npm ci` and `native:build win x64` gave `Letter-0.1.0-setup.exe` (150 MB), its block map and `latest.yml` without publishing anything. The real output passed `check-installers.sh`.
- The packaged app was started from the build folder, not through the installer:
    - First start: 43 seconds to the account page, with all 16 migrations run. Next start: 9 seconds.
    - A made-up account was saved through the app. After closing and starting again it was still there, and its password could be decrypted: the connection test got as far as looking up the server. The stored value is Electron `safeStorage` ciphertext, which is the first real check of ADR-002 on Windows.
    - A second start ended within a second or so and restored the minimized window. Whether Windows also puts it in front of other programs could not be judged from an automated start.
    - Closing the window left no Letter or PHP process behind. The app's log stayed empty.
    - The update check reached GitHub and reported that there are no published versions yet.
- `vp check` failed on 29 files written by Laravel Boost, so the `tests` workflow, and with it every release, would have failed. Those files are now left out of formatting, and `vp check` passes on the whole project.
- `php artisan test`: 430 passed, 13 skipped (opt-in socket tests). The 13 socket tests passed separately. PHPStan reports no errors; Pint, `npm run types:check`, `vp check` and the production build pass.
- `package.json` and the lock file moved to vite-plus 1.10.0 on 2026-12-14, outside this milestone. `npm ci`, the build, types and lint all pass with it. `npm audit` reports one high-severity advisory in `es-toolkit`, an indirect dependency; it concerns a template function, and an update within range is available.

Not in M10:

- A certificate from a commercial authority for Windows signing. The workflow supports Azure Artifact Signing only.
- Checking for updates while Letter stays open. It checks once at each start.
- Keeping Letter running in the background after its window is closed on Windows.

## M9 — Everyday essentials (2026-12-13)

Repository findings:

- The parser turns HTML parts into plain text and drops the HTML. `mail_message_bodies.html` exists but is always empty, and the reading pane shows escaped plain text only (ADR-003). No HTML sanitizer is installed.
- Read, star, move and delete never reach the server. Sync's flag scan overwrites local flags with the server's, and the message list says "Bulk actions coming with synchronization".
- Sent mail is not saved anywhere. IMAP folder roles come only from special-use flags, so servers without them have no known Sent or Trash folder.
- The first sync of a folder downloads every message back to UID 1.
- Periodic sync is a 5-minute timer in the page (`resources/js/app.tsx`), so it stops when no page is open. NativePHP already runs `php artisan schedule:run` every minute, but `routes/console.php` schedules nothing. There are no new-mail notifications.
- Links in mail are plain text. The desktop window refuses new windows (`suppressNewWindows`), so a link that tries to open one does nothing.

Objective: make Letter usable as an everyday mail client: show HTML mail safely, keep read, star, move and delete in step with the server, keep a copy of sent mail, keep the first sync of large mailboxes short, and sync and notify in the background.

Definition of Done, recorded before implementation:

- [x] Sync keeps the HTML part of a message next to its text. HTML is never sent in Inertia props: it is sanitized with `symfony/html-sanitizer` when read and served from its own route with a strict Content-Security-Policy (no scripts, forms, frames, plugins or remote fonts), inside an iframe sandboxed without scripts.
- [x] Remote images and CSS backgrounds are blocked by default, and the user can show them for one message. Inline `cid:` images render from cached attachments.
- [x] Links open in the system browser from the desktop app (a new tab in browser development), never inside Letter. Only `http`, `https` and `mailto` links work.
- [x] Read, unread, star, unstar, move to another folder and delete apply locally right away. For IMAP accounts they are pushed to the server with `UID STORE`, `UID MOVE` (or `UID COPY`, `\Deleted` and `UID EXPUNGE` when `MOVE` is missing), from a durable local queue that survives being offline. Sync does not undo a change that is still waiting. Delete moves to Trash; deleting from Trash, or on an account without Trash, deletes for good after a confirmation. POP3 and sample accounts change only on this device.
- [x] Opening an unread message marks it read. The message list has bulk actions for the selected messages.
- [x] After a successful send, IMAP accounts save a copy, Bcc included, to the Sent folder with `APPEND`. Google and Microsoft are skipped because their servers save sent mail themselves, and POP3 accounts keep the copy in a local Sent folder. A failed copy never turns a sent message into a send failure.
- [x] When a server has no special-use flags, common folder names (Sent, Sent Items, Trash, Deleted Items, Drafts, Junk, Spam, Archive) identify folder roles.
- [x] The first sync of an IMAP folder downloads only the last 90 days. Later syncs download all new mail.
- [x] Sync runs from the Laravel scheduler every 5 minutes instead of a page timer, and also pushes waiting changes. New unread Inbox mail that arrives after the first sync shows one desktop notification per account, only in the desktop app.
- [x] ADR-003 records the HTML reading policy. Tests use scripted sockets and fakes. Relevant tests, PHPStan, Pint, TypeScript, lint and build pass.
- [ ] Not verifiable here: HTML mail from real providers, desktop notifications and the system browser on Windows and macOS. That is part of M10 acceptance.

Verification evidence — M9:

- Tests were written before the code for each part and failed first; the one exception is the test that moving the open message closes it, written together with that fix. New tests:
    - `MailHtmlTest` (8 tests, 11 cases): scripts, frames, forms, objects, event handlers, `javascript:` and `<style>` are removed; the CSP and headers are set; `file:` and relative links are dropped and `target`/`rel` forced; remote images stay blocked until `remote_images=1`; `cid:` images are embedded; another account's message and text-only mail return 404; props carry `has_html` and never the HTML; desktop link opening goes through `Shell::openExternal`, and `javascript:`, `file:`, CRLF and browser-workspace requests are refused.
    - `ImapMessageChangesProtocolTest` (10 tests): `UID STORE +FLAGS.SILENT`, `UID MOVE` with `COPYUID`, the `UID COPY` + `\Deleted` + `UID EXPUNGE` fallback, `EXPUNGE` only with UIDPLUS, `APPEND` with a literal, a refused command raising its own exception, and folder roles from common names when the server sends no special-use flags.
    - `MailMessageChangesTest` (10 tests, 14 cases): flags change locally and queue only real changes; move and delete to Trash; deleting from Trash needs confirmation; POP3 gets a local Trash and remembers mail deleted for good; moves across accounts, other accounts' folders, mail still moving and more than 100 messages are refused; the push re-keys a moved message from `COPYUID`, drops refused changes and restores the message, keeps changes while the server is unreachable, and drops them after a UIDVALIDITY change; sync keeps a waiting star or read change; moving the open message closes it.
    - `SentCopyTest` (6 tests, 7 cases): IMAP copies queued to the Sent folder with Bcc and the sent Message-ID; Google and Microsoft skipped; POP3 local Sent; no Sent folder still sends; a refused send saves nothing; the job appends with `\Seen` and then syncs Sent.
    - `NewMailNotificationTest` (5 tests, 7 cases): one notification per account for new unread Inbox mail after a finished sync, for IMAP and POP3; none on a first sync, for mail already read or outside the Inbox; the desktop notifier posts sender and subject (or a count) to NativePHP and does nothing in the browser.
    - `ImapSyncTest`: the first sync searches 200-UID ranges with `SINCE 15-Sep-2026` (90 days), stops after three ranges of older mail, and starts the flag scan at the oldest kept message; the scheduler runs `mail:sync-due` every minute and queues waiting changes. `Pop3SyncTest`: mail deleted for good is not downloaded again and leaves the server only when the account removes copies.
- Existing tests changed on purpose: `ImapSyncTest` now expects the HTML part to be stored (it asserted `null`); the periodic sync tests in `ImapSyncTest` and `MailAccessTokenTest` run `php artisan mail:sync-due` instead of posting to the removed `mail/sync-due` page route.
- `php artisan test --compact`: 412 passed, 13 skipped (opt-in socket tests). `RUN_IMAP_SOCKET_TESTS=1 … --filter=Socket`: 13 passed. PHPStan: no errors. Pint, `npm run types:check`, `vp lint` and `npm run build` pass; `vp fmt --check` still reports the same 29 pre-existing files.
- Browser check on the sample workspace (MariaDB): bulk star, opening an unread message marks it read, Delete moves to Trash with a toast and closes the message, Delete in Trash asks for confirmation (cancelled), and Move lists only that account's other folders. No console errors.
- Found during the browser check: on MariaDB the `mail_messages.received_at` column had been created with `ON UPDATE CURRENT_TIMESTAMP`, so any flag change reset a message's date. Migration `2026_12_14_081027_fix_mail_messages_received_at_auto_update` gives it an explicit default on MySQL/MariaDB; SQLite (the desktop app) was never affected. Verified with `information_schema` after migrating.
- Dependency added under the vetted-package approval: `symfony/html-sanitizer` ^8.2. Browser development now also starts `schedule:work` (`DevCommands`), since periodic sync comes from the scheduler.

Not in M9:

- Storing attachments as files instead of in the database, and downloading bodies only when a message is opened. The 90-day first sync keeps the cache bounded for now.
- Remembering "show images" for a sender.
- Gmail-style archive. Gmail's All Mail folder is not synced, so there is no archive folder to move to.
- A date window for POP3. POP3 has no dates without downloading the message, so POP3 keeps downloading newest first.
- Drafts saved on the server.

## M8 — POP3 accounts (2026-12-13)

Repository findings:

- The account `provider` column already accepts `pop3_smtp` (M6), but there is no POP3 client, sync, connection test or setup path.
- Server settings live in `imap_*` and `smtp_*` columns, and passwords in `CredentialStore` under `imap_password` and `smtp_password`.
- The IMAP socket (`StreamImapSocket`) refuses any line longer than 8 KiB. That is right for IMAP responses, but a downloaded POP3 message is read line by line, and some real messages have longer lines.
- Message parsing (`ImapMessageParser`) and saving (`SyncImapMailbox::persist`) are not IMAP-specific, but saving lives inside the IMAP sync.
- Sync is queued only for IMAP accounts (`ImapSyncController`), and the frontend offers "Sync now" only for IMAP and sign-in accounts.

Objective: let people add a POP3 account with SMTP sending, test it, and download its inbox to Letter, with the choice to keep copies on the server or remove them after a number of days.

Definition of Done, recorded before implementation:

- [x] Accounts store POP3 settings in their own `pop3_*` columns and the password under `pop3_password` in `CredentialStore`. Existing IMAP accounts are unchanged.
- [x] A POP3 client reads the greeting and `CAPA`, and secures the connection with implicit TLS or `STLS`, never continuing in plain text. It logs in with `AUTH PLAIN` when advertised, otherwise `USER`/`PASS`, and refuses when neither is available. It reads `UIDL`, `LIST`, `RETR` (dot-unstuffed, with bounded size) and sends `DELE` and `QUIT`.
- [x] A locked mailbox or a temporary server error (`[IN-USE]`, `[LOGIN-DELAY]`, `[SYS/TEMP]`) is reported as "busy, try again later", not as a wrong password.
- [x] Sync downloads new messages, newest first, into a local Inbox, in bounded batches that continue in the background. A message is never downloaded twice. Messages that disappear from the server stay in Letter. Messages larger than the download limit are skipped without stopping sync.
- [x] "Keep copies on the server" is the default. When the user chooses to remove them after 7, 14, 30 or 90 days, Letter deletes from the server only messages it saved at least that long ago, and only through `DELE` followed by a successful `QUIT`.
- [x] Connection tests check POP3 and SMTP for POP3 accounts. `php artisan mail:test-pop3` tests a POP3 login without saving anything.
- [x] Setup offers IMAP (recommended) or POP3 for incoming mail, discovery fills POP3 settings when a provider publishes them, and POP3 accounts can be edited. "Sync now" and scheduled sync include POP3 accounts.
- [x] Message saving is shared by IMAP and POP3 sync. Tests use scripted sockets and fakes; opt-in local TLS socket tests cover the real stream. Relevant tests, PHPStan, Pint, TypeScript, lint and build pass.
- [ ] Not verifiable here: a real POP3 provider. That is part of M10 acceptance.

Not in M8: POP3 sign-in with Google or Microsoft (those accounts use IMAP), and local Sent and Trash folders, which arrive with M9's sent copies and delete actions.

Verification evidence — M8:

- Tests were written before the code. 43 of the 75 account, setup, discovery and command tests failed at first, and all 9 sync tests failed.
- `RawPop3ClientTest`, 22 tests using a scripted socket:
    - AUTH PLAIN over implicit TLS, and the AUTH PLAIN continuation for long passwords;
    - STLS followed by a fresh `CAPA`; a refused STLS never sends the username or password;
    - `USER`/`PASS` when the server has no `CAPA`;
    - wrong credentials, and `[IN-USE]`, `[LOGIN-DELAY]` and `[SYS/TEMP]` reported as busy;
    - no supported login method, and a greeting that is not `+OK`;
    - `UIDL` and `LIST` parsing, malformed listings, and a server without `UIDL`;
    - `RETR` dot-unstuffing, the size limit, `DELE`, and a refused `DELE` or `QUIT`.
- `Pop3SyncTest`, 9 tests:
    - the first sync downloads newest first into a local Inbox and sends no `DELE`;
    - later syncs download only new mail and keep mail that left the server;
    - 25 messages arrive in batches of 20 and 5 through the job, which queues itself again;
    - an oversized message is skipped while sync completes;
    - with a 14-day period, only the copy saved 15 days ago gets `DELE`, and the 13-day-old copy does not;
    - messages saved before a dropped connection are kept;
    - failure messages are fixed text, never provider text;
    - POP3 mail appears in the unified inbox.
- Account tests:
    - setup saves POP3 settings and the `pop3_password` (whitespace kept) and keeps copies by default; it rejects plaintext POP3, a missing password, an unsupported period and an unknown protocol;
    - editing keeps the protocol, keeps saved passwords when left blank, and asks for the password again on a new host;
    - connection tests use the POP3 tester, never the IMAP one, and report "POP3: …";
    - `mail:test-pop3` uses default ports 995 and 110 and refuses bad, plaintext or non-interactive input.
- Discovery offers POP3 next to IMAP, fills POP3-only providers, and reads `_pop3s._tcp` service records. Existing discovery expectations gained `"pop3": null`.
- Two M6 tests asserted that POP3 accounts are never synced. They now assert that manual and scheduled sync queue `SyncPop3AccountJob` and not the IMAP job.
- IMAP sync now saves messages through the shared `StoreSyncedMessage`, and the 54 sync and inbox tests still pass. `ImapSyncController` was renamed `MailSyncController`. Its toast now reads "Mail sync queued."
- Full PHP suite: **356 passed, 1565 assertions, 13 opt-in socket tests skipped**. PHPStan reports no errors, and `pint --dirty`, `npm run types:check`, `vp lint` and `npm run build` pass. `vp check` still reports the same 29 untouched files.
- Opt-in local TLS socket tests: 13 of 13 passed. These cover POP3 TLS, STLS, a 20,000-character message line, and every IMAP socket test with the reworked line reader. They were run with `RUN_IMAP_SOCKET_TESTS=1`.
    - On this Windows PHP they also need `OPENSSL_CONF` (for example `C:/xampp/php/extras/ssl/openssl.cnf`). Without it, PHP cannot create the test certificate and the handshakes fail. This was so before M8.
    - The IMAP "total attempt budget" test depends on timing: with a 0.2-second budget, the TLS handshake can use it up. It failed once and passed once on the pre-M8 socket, and passed 4 times in a row on the new one.
- Browser dev build: choosing POP3 in setup switches the server fields to POP3 (port 995) and shows "Copies on the server". There were no console errors. The account list and edit page were not checked on screen, because browser development cannot save passwords.
- The browser-development MySQL database now has the M6 provider migration and the M8 POP3 migration applied.
- Known limits:
    - New POP3 messages arrive unread, because POP3 has no read or starred flags.
    - Messages over 50 MB are skipped without a placeholder.
    - Servers without `UIDL` cannot be synced.
    - The removal period counts from when Letter saved a message, not from the message's date.
    - POP3 has no browser diagnostic page; `mail:test-pop3` covers that.

## M7 — Google and Microsoft sign-in (2026-12-13)

Repository findings:

- Gmail addresses are rejected at setup, and Microsoft refuses password sign-in for Outlook.com and Microsoft 365, so neither can connect.
- NativePHP adds a global middleware that refuses any request without the app's secret cookie or header. A sign-in redirect opened in the user's own browser would therefore get 403.
- IMAP authenticates only with PLAIN or LOGIN. The SMTP sender and the connection tester each build their own Symfony transport.
- Gmail lists "All Mail", "Important" and "Starred" as folders that repeat messages from other folders.

Objective: let people add Gmail, Google Workspace, Outlook.com and Microsoft 365 accounts by signing in with their provider, never with a password, and use those accounts for sync, send and connection tests.

Definition of Done, recorded before implementation:

- [x] "Sign in with Google" and "Sign in with Microsoft" open the system browser at the provider's consent page, using:
    - authorization code with PKCE (S256);
    - a loopback redirect to the app (RFC 8252);
    - a single-use random state that expires after 10 minutes;
    - the narrowest mail scopes: Google `https://mail.google.com/`, Microsoft `IMAP.AccessAsUser.All`, `SMTP.Send` and `offline_access`, plus `openid email`.

    Sign-in is offered only when the provider's client ID is configured and secure credential storage is available.

- [x] Only the callback path is exempt from NativePHP's browser gate; every other path still needs the app secret. The callback creates no account for unknown, reused or expired state, for provider errors, or for ID tokens with the wrong issuer or audience, an expired token or an unverified address.
- [x] A successful sign-in creates the account with the provider's IMAP and SMTP servers, or updates the existing account for the same provider and address. Refresh and access tokens are stored only through `CredentialStore`. No token appears in page props, flashed input, logs or the callback page.
- [x] Access tokens are refreshed before IMAP or SMTP use when they expire within a minute. Rotated refresh tokens are saved, and concurrent refreshes for one account are serialized. A revoked grant (`invalid_grant`) marks the account "Sign in again" and stops scheduled sync for it.
- [x] IMAP authenticates with `AUTHENTICATE XOAUTH2`. It sends the initial response inline when the server advertises SASL-IR, and reports a provider's error continuation as an authentication failure. SMTP uses Symfony's XOAUTH2 authenticator. Password accounts behave as before. Sync, send and connection tests use each account's sign-in method.
- [x] Virtual folders (`\All`, `\Flagged`, `\Important`) are not synced, so Gmail messages are not stored twice.
- [x] Client IDs are configuration, and their env names avoid the `*_SECRET` bundle cleanup. ADR-007 records the OAuth decisions. Tests use `Http::fake()` and scripted sockets and streams; no test touches the network. Relevant tests, PHPStan, Pint, TypeScript, lint and build pass.
- [ ] Not verifiable here: real Google and Microsoft consent, and IMAP/SMTP with live tokens. Both need registered client IDs (an M10 acceptance gate), and Gmail's restricted scope needs Google verification.

Verification evidence — M7:

- New tests were written first and failed before the implementation (35 of 38 failed at first).
- `OAuthSignInTest`, 20 tests:
    - the consent URL for each provider (PKCE S256, state format, scopes, offline access, login hint, no client secret in the URL);
    - no sign-in for an unknown provider, a build without a client ID, or no secure storage;
    - account creation for Google and a Microsoft personal account: exact servers, tokens readable only through `CredentialStore`, and ciphertext without the token;
    - the waiting page moving on to the account list with a toast, and showing a provider error;
    - eight rejected callbacks: unknown state, cancelled, rejected code, wrong audience, wrong issuer, expired token, unverified address, no refresh token;
    - single-use state, and signing in again updating the existing account;
    - with NativePHP's gate active, `/accounts` and `POST /oauth/callback` are refused while `GET /oauth/callback` is reachable.
- `MailAccessTokenTest`, 10 tests:
    - current tokens are used without a request;
    - Google keeps its refresh token, and Microsoft's rotated one is saved and requested with scopes;
    - `invalid_grant` sets `needs_sign_in`, while an unreachable provider stays temporary;
    - Gmail sync sends `AUTHENTICATE XOAUTH2` and skips All Mail, Starred and Important;
    - a revoked sign-in stops sync with the provider message, and scheduled sync skips the account;
    - sending and connection tests use the access token, and a revoked sign-in during a test shows "Sign in again".
- Protocol tests:
    - `ImapXOAuth2Test`, 5 tests: SASL-IR, a continuation without SASL-IR, the error continuation answered and reported as an authentication failure, no token sent to a server without XOAUTH2, and password accounts still using PLAIN.
    - `EsmtpTransportFactoryTest`, 3 tests, using a scripted SMTP stream: the exact XOAUTH2 command, no fallback to password mechanisms after a rejected token, and a password never sent as a token.
- `NativeBuildTest` confirms that the bundled `.env` keeps `GOOGLE_OAUTH_CLIENT_SECRET_DESKTOP` and the client IDs while still stripping `*_SECRET` keys.
- Full PHP suite: `php artisan test --compact` passed **306 tests, 1359 assertions, 10 opt-in socket tests skipped**. PHPStan: zero errors. `pint --dirty`: passed. `npm run types:check`, `vp lint` and `npm run build` pass. `vp check` still reports the same 29 untouched files.
- Browser dev build: the setup page shows both sign-in buttons, disabled, with a note that this build has no client IDs. No errors came from the new page.
- Configuration: `.env.example` documents the four OAuth keys, and the release workflow writes them from repository variables and the `GOOGLE_OAUTH_CLIENT_SECRET_DESKTOP` secret. ADR-007 records the decisions, and ADR-002 points to it.
- Shared code: the SMTP sender and the connection tester now build transports through `EsmtpTransportFactory`. Password accounts now offer only CRAM-MD5, PLAIN and LOGIN, so a password is never offered as an XOAUTH2 token.
- Known limits:
    - Gmail messages that live only in All Mail (archived, no other label) are not shown.
    - Removing an account does not revoke the grant at the provider.
    - The `.ai/rules/app.md` rule still says to keep NativePHP's gate, with no mention of the callback exception. ADR-007 documents the exception; the rule text was not changed.

## M6 — Account types, setup auto-discovery and account management (2026-12-13)

Repository findings: `mail_accounts.provider` is an enum of `gmail` and `imap_smtp`; only `imap_smtp` is ever written, and backend sync/send code compares against that literal. Users must type server settings by hand. Accounts can be created and tested but not edited or removed. The SQLite `->change()` rebuild that ADR-004's migration already uses disables foreign keys during the copy, so widening the enum keeps cached mail.

Objective: prepare the account model for POP3 and OAuth providers, fill server settings from the email address, and let users edit or remove an account.

Definition of Done, recorded before implementation:

- [x] The provider column accepts `imap_smtp`, `pop3_smtp`, `gmail` (Google sign-in) and `microsoft`. Existing rows and cached mail survive the SQLite rebuild. Rollback refuses while rows use the new types. `MailAccount` helpers replace the hard-coded `imap_smtp` checks in the backend sync code.
- [x] Discovery fills IMAP and SMTP settings from, in order: known sign-in providers, the domain's own HTTPS autoconfig, the Thunderbird ISPDB (only the domain is sent), MX records, then RFC 6186 SRV records. Only TLS/STARTTLS servers that accept passwords are offered. Redirects stay on HTTPS, DOCTYPEs are rejected, and responses are size- and time-bounded. Gmail and Microsoft addresses get a "needs sign-in" notice. Discovery stores nothing and is only run by an explicit click.
- [x] Editing keeps saved passwords when the fields are left blank and replaces them when entered. Changing server settings resets the connection status. A credential-storage failure leaves the account unchanged. Secrets never appear in page props. Demo accounts can't be edited.
- [x] Removing an account deletes its cached mail and credentials and leaves other accounts alone. The UI asks for confirmation.
- [x] Tests use `Http::fake()` and a fake DNS resolver; no test touches the network. Relevant tests, PHPStan, Pint, TypeScript, lint and build pass.
- [ ] Not verified here: the Edit page and the Remove dialog on screen. The browser dev database has no accounts, and one can't be saved without the desktop app's secure storage. Both are covered by feature tests.

Verification evidence — M6:

- New tests failed before each change:
    - The old SQLite schema accepted any provider value, because the ADR-004 rebuild had dropped the enum CHECK constraint. The new migration restores it.
    - Discovery and the edit, update and remove routes returned 404.
    - Accounts that can't be edited reached password validation before the 404. Editability now runs in the request's authorization, which happens before validation.
- `MailAccountProviderMigrationTest` downgrades, inserts an old-style account with cached mail, re-runs the migration, and checks the data survived. Rollback refuses while a `pop3_smtp` row exists.
- Discovery (`MailSettingsDiscoveryTest`, 15 tests) covers every source, the skip rules (plain-text, OAuth-only and invalid hostnames), and malformed, DOCTYPE, wrong-root and oversized documents. It also checks that the ISPDB receives only the domain, MX-to-provider and MX-to-hosting-domain lookups, SRV priority with null targets, empty results, and validation. Responses are `no-store`, and the endpoint is limited to 20 lookups a minute.
- Account management (`MailAccountManagementTest`, 12 tests) checks four things:
    - Blank passwords keep the saved ones; a new password replaces only its own.
    - Changing a host, port, encryption, username or password clears the last connection test.
    - Moving to a different host requires that server's password again, so a saved password is never sent to a new host unasked.
    - A storage failure leaves the row and ciphertext unchanged and flashes no passwords. Removal cascades to mailboxes, messages and credentials but leaves other accounts alone.
- Full PHP suite: `php artisan test --compact` passed **267 tests, 1141 assertions, 10 opt-in socket tests skipped**. PHPStan: zero errors. `pint --dirty`: passed. `npm run types:check`, `vp lint` and `npm run build` pass. `vp check` still reports the same 29 untouched files.
- Manual check in the browser dev build:
    - A Gmail address showed the sign-in notice without any network lookup.
    - A Fastmail address filled `imap.fastmail.com:993` and `smtp.fastmail.com:465`, both SSL/TLS, from published settings.
    - No server or console errors.
- The browser dev MySQL database still has the provider migration pending. Run `php artisan migrate` there before adding POP3 or Microsoft accounts. Installed desktop builds run migrations at start-up when the app version changes. In desktop dev mode (`native:run`), run `php artisan native:migrate` yourself.
- Out of scope, by design: the backend send path and the frontend still check for `imap_smtp` directly. M7 (OAuth) and M8 (POP3) change those paths. Discovery does not cache results, and it sends the full address only to the domain's own autoconfig host.

## M5 — Cross-platform foundation (2026-12-13)

Release roadmap, as agreed with the product owner: M5 cross-platform foundation → M6 account model, setup auto-discovery and account management → M7 Google/Microsoft OAuth (XOAUTH2) → M8 POP3 → M9 HTML reading, two-way sync, Sent copies, scalable sync, scheduled sync and notifications → M10 signed releases and real-device acceptance. Scope for the first public release is IMAP, POP3 and OAuth; there is no Exchange/Graph provider. Vetted packages may be added where they reduce security risk (HTML sanitizing).

Repository findings: credential storage fails closed everywhere except Windows, so no account can be saved on macOS. The bundle still uses starter defaults (`com.nativephp.app`, `Laravel`, a NativePHP description and website, the Laravel logo as favicon) and has no `public/icon.png`. The updater defaults to an unconfigured `spaces` provider. CI runs on PHP 8.3, but the locked Symfony 8 packages need PHP 8.4 or later. Electron installs its default application menu when an app sets none, and NativePHP 2.3 sets none, so macOS already has Edit-menu shortcuts. No explicit menu is added.

Objective: make the same build save credentials and run on Windows and macOS, harden the main window against navigating away, replace starter branding, and add a signed release pipeline for both platforms.

Definition of Done, recorded before implementation:

- [x] Native credential storage is available on Windows (DPAPI) and macOS (Keychain) when the bridge can encrypt, and still fails closed on Linux, in the browser, and when the bridge refuses. Error and setup copy no longer name a single platform.
- [x] The main window cannot navigate to another host or open new windows.
- [x] Starter branding is replaced: app name, description, website, an original app icon and favicons. The bundle identifier and publisher stay configurable, and the release pipeline refuses to build with the placeholder identifier.
- [x] The updater uses GitHub Releases by default.
- [x] CI tests on PHP 8.4 (see evidence). A tag-triggered release workflow builds Windows x64 and macOS arm64/x64 installers, with signing and notarization when the secrets exist.
- [x] ADR-002 reflects the platform policy; the shared `app.md` rule is platform-neutral and still accurate. Relevant tests, PHPStan, Pint, TypeScript, lint and build pass.
- [ ] Not verifiable here: a real Mac Keychain round trip, restart with saved credentials, signed installers and auto-update. These remain M10 acceptance gates.

Verification evidence — M5:

- New tests failed before the fix: Linux was reported as available on this Windows host (the OS check was hard-coded), and the window-navigation test found no `preventLeaveDomain`/`suppressNewWindows` in the open-window payload. Both pass after the change. The Windows and macOS cases pass on any host because the OS family is injected.
- Full PHP suite: `php artisan test --compact` passed **236 tests, 1014 assertions, 10 opt-in socket tests skipped**. PHPStan: zero errors. `pint --dirty`: passed.
- `npm run types:check`, `vp lint` and `npm run build` pass. `vp check` still reports formatting issues in 29 files that this milestone did not touch; none of the changed files are among them.
- PHP version: the locked Symfony 8 packages require PHP 8.4.1 or later, this machine runs PHP 8.4.27, and NativePHP bundles the PHP minor version that runs the build. CI and releases therefore use 8.4. `composer.json` still declares `^8.3`.
- The release workflow parses as valid YAML. Its `.env` writer was dry-run locally and re-read with phpdotenv, including quotes and `$` in values. The workflow itself has not run: it needs a pushed `v*` tag, the `NATIVEPHP_APP_ID` repository variable and, for signed builds, the Apple and Azure secrets.
- The app icon (`public/icon.png`, 1024×1024) and favicons reuse the in-app mark (the Lucide feather on teal-800) and replace the Laravel logo. The starter `AppLogo` and sidebar components still contain Laravel branding but are not rendered by any page.
- No explicit menu was added: NativePHP 2.3 never sets an application menu, so Electron's default menu, including Edit-menu shortcuts on macOS, applies. Confirm Cmd+C/V in a real macOS build during M10.

## M4a follow-up — Real IMAP diagnostics (2026-09-26)

Repository findings: Laravel 13.33, NativePHP 2.3.1, Inertia 3.4 and Symfony Mailer 8.1.7 are installed. Saved-account connection testing already exists; 19 targeted tests pass before this increment. Browser/Linux onboarding remains blocked by the intentional Windows-only credential cipher. Setup copy is stale. The raw IMAP client needs authentication-negotiation and response-bound fixes before broader interoperability testing. Git metadata remains unavailable.

Objective: test a real IMAP login from the app or terminal without requiring saved credentials or SMTP configuration. ADR-006 applies. No new package or schema change is required.

Definition of Done, recorded before implementation:

- [x] An accessible IMAP test page accepts TLS/STARTTLS settings and reports success or a fixed actionable failure; retry and request errors are handled.
- [x] The CLI uses a hidden password prompt, correct exit codes, and the same provider boundary.
- [x] Diagnostics never create accounts or persist passwords; validation/session/recording boundaries are tested, history remembering is unused, and React clears the password data and defaults after the attempt. Local access and CSRF remain enforced.
- [x] Protocol tests cover authentication negotiation/rejection, unsolicited responses, TLS refusal, malformed/oversized replies and bounded processing; opt-in stream transport tests exercise real local TLS.
- [x] Existing saved-account tests continue to pass; relevant PHP tests, PHPStan, TypeScript, scoped formatting, application lint and build pass.
- [x] [Windows testing instructions](imap-connection-testing.md) and actual verification limits are documented. No claim of completed mailbox sync or full application roadmap.
- [ ] Windows UI/credential restart checks and the user's real provider login remain unverified: this environment is Linux and no real account credentials were supplied. Enter credentials locally using the documented Windows flow; do not send them in chat. This acceptance gate is outstanding.

Verification: `RUN_IMAP_SOCKET_TESTS=1 php artisan test --compact` passed **145 tests, 644 assertions, no skips**. The local socket tests required execution outside the socket-restricted sandbox; the first full sandbox run was blocked by the existing SMTP loopback test. New endpoint/CLI tests failed on missing routes/options before implementation, and six new IMAP protocol cases reproduced defects before fixes. The eight TLS integration cases passed against a disposable loopback server with generated certificates and synthetic credentials. No external mail provider was contacted.

`composer types:check`, `npm run types:check`, `npm run check -- --no-fmt`, scoped frontend/docs formatting and the production build pass. Pint passed using explicit changed-file paths because `--dirty` cannot run without valid Git metadata. Unscoped `npm run check` still reports **27 unrelated formatting violations** in agent skills and root configuration; the optional fontaine build warning also remains. Neither is hidden by a suppression or dependency change. The pre-existing NativePHP connection-result migration was applied successfully with `native:migrate`; this follow-up introduces no schema/dependency change.

Review found Inertia's successful HTTP submissions update form defaults automatically; the diagnostic explicitly keeps the password default empty and clears its data/DOM value, preventing reuse on later attempts. Actual browser/native interaction is not automated here. Mailbox discovery and background sync remain M4b; this deliverable verifies secure login only.

## Repository assessment — 2026-09-09

- PHP 8.5 environment; Laravel 13.31.0, NativePHP Desktop 2.3.0, Inertia Laravel 3.3.3, Fortify 1.39, Wayfinder 0.1.21. Composer manifest allows PHP 8.3, while Laravel 13 requires newer PHP; CI currently selects 8.3 and needs correction before production CI can be trusted.
- React 19, strict TypeScript, Tailwind 4 CSS-first theme, Vite 8/Vite Plus, React compiler, Radix components, Lucide, Sonner. Reuse components, appearance hook, Form Requests, typed route generation, and existing settings layouts.
- Fortify supports login and password reset; registration and verification are not enabled. Preserve this boundary. First-run desktop profile provisioning remains future work.
- Only User, settings controllers, Fortify reset action, framework cache/jobs/user migrations exist. No application services/jobs/events/listeners, mail providers, mail cache, search, drafts, attachments, or desktop integrations beyond the default window. The console route is the starter inspirational command.
- Browser development uses MySQL; tests use in-memory SQLite. NativePHP rewrites its own connection to local SQLite with WAL/busy timeout and redirects queue connections. Its default worker consumes `default`. Keep this infrastructure.
- Pest 5 + Laravel plugin, RefreshDatabase feature convention, Larastan level 7, Pint, `npm run check`, `npm run types:check`, `npm run build`. No configured application frontend test suite or browser runner. Baseline: 21 tests pass, 3 skip. Static/lint baselines are recorded below after execution.
- `.ai/rules` initially absent; no previous ADRs. Git commands report an invalid repository despite a `.git` entry, so changes are verified against a local pre-edit source snapshot, not Git history.
- No IMAP client, Gmail SDK, OAuth client, rich text editor, or HTML sanitizer is installed. Laravel's existing HTTP client and Symfony Mailer may serve future adapters. No dependencies added in these increments.

## M1 — Account-scoped local mail domain

Objective: persistent accounts, mailboxes, threads, messages, bodies, recipients, attachment metadata, memberships and sync cursors.

Critical paths: account identity isolation, duplicate remote identities, IMAP UID epoch identity, cross-account foreign keys, dependent cache removal, opaque cursor precision, bodies excluded from list serialization.

Definition of Done review — implementation delivered; acceptance gates remain:

- [x] Reversible migrations, typed Eloquent relationships/casts, useful factories and opt-in sample seeder exist.
- [x] Behavioral persistence tests fail before implementation and pass afterward on SQLite.
- [x] Account ownership, uniqueness and cascade integrity are enforced by the database.
- [x] No password/token storage or external requests introduced.
- [ ] Global static/format acceptance remains blocked by the pre-existing issues listed below. Relevant tests, scoped Pint/formatting, TypeScript, lint and build pass.
- [x] NativePHP migration is exercised where practical; Windows packaging/runtime limitations are explicit.
- [x] ADR-001 and ADR-002 document storage/provider boundaries.

## M2 — Local mailbox and desktop shell

Objective: replace the dashboard placeholder with cache-backed account/folder navigation, a unified inbox, stable bounded message pages, metadata search and a safe reading pane. Reuse login/settings and theme behavior. Use Gmail's navigation/density/reading-pane patterns with original branding and no proprietary assets.

Critical paths: unauthenticated access, cross-user account/mailbox/message access, mailbox/account filter combinations, pagination with equal dates, search isolation, empty account state, HTML/body exclusion from list responses.

Definition of Done review — implementation delivered; acceptance gates remain:

- [x] Controller/Form Request scope and validate every read; no provider request is made.
- [x] Responsive React shell, account/folder navigation, search, pagination, reader, loading/empty states, theme support and clear unavailable-feature states exist.
- [x] HTTP tests protect ownership, bounded results, filtering and safe response shape.
- [ ] Global static/format acceptance remains blocked by the pre-existing issues listed below. All changed code passes its applicable checks.
- [x] Optional fixture seeding requires an explicit user ID and never runs automatically.
- [x] ADR-003 documents the temporary plain-text-only renderer.
- [ ] Windows resize/keyboard/rendering smoke test is blocked: this environment is Linux and has no browser runner. Native launch configuration is tested through a fake native HTTP boundary; actual rendering and packaging still require Windows.

## Next milestones

M3: platform-protected credential storage and account configuration, followed by provider connection tests. M4: IMAP discovery and bounded sync with UIDVALIDITY tests. Then SMTP, Gmail OAuth/API, secure HTML/attachments, threads, drafts, durable offline mutations, advanced local search, NativePHP integrations, productivity and hardening. Each begins with repository/ADR review and a new DoD. This ledger does not claim the full roadmap is implemented.

## Verification evidence — M1 and M2

- `php artisan test --compact`: **58 passed, 3 existing skips, 252 assertions** (61 tests total). Added 37 tests/cases across MailPersistenceTest, MailboxTest, MailDemoSeederTest and NativeWindowTest. The first persistence run failed on missing domain classes; the first mailbox run failed on missing props/ownership behavior. Malformed cursor and native launch regressions were observed failing before their fixes.
- `npm run types:check`: passed.
- `npm run check -- --no-fmt`: passed, no warnings/errors in 57 source files. Scoped `npm run check:fix -- resources/js/pages/mail resources/js/components/mail resources/js/types/mail.ts resources/js/app.tsx docs` passed formatting and lint.
- `npm run build`: passed. Existing optional `fontaine` font-fallback warning remains; bundled font files are emitted, and no dependency was added.
- `vendor/bin/pint --dirty --format agent`: unavailable because `.git` has no valid repository metadata. Ran Pint explicitly over every changed PHP file; passed.
- `composer types:check`: one **pre-existing** failure remains at `database/factories/UserFactory.php:49`: `withTwoFactor()` declares a static return type but has an empty body. The NativeAppServiceProvider return annotation discovered during baseline was fixed while updating native launch configuration. No new static-analysis errors remain.
- Unscoped `npm run check` is blocked by 26 pre-existing formatting violations in agent skills/configuration and related root files. These were not broadly rewritten. No lint suppressions or baselines were added.
- All three mail migrations applied successfully to the existing NativePHP SQLite and browser MySQL databases. MySQL metadata confirms all four provider ID columns use `varbinary(1020)` with no text collation. Automated persistence behavior is tested on SQLite; MySQL has migration/schema verification, not an isolated behavioral suite.
- Independent code review identified binary identity comparison and reader minimum-width issues; both fixed. Added starred/all views, backward pagination, literal wildcard search and malformed cursor coverage. Added a reverse membership index for message-to-folder lookups.
- Windows application launch, keyboard navigation, resizing, OS storage, restart, and installer behavior are **not verified** here. Do not mark either milestone fully accepted until its remaining gates are resolved.

## Trying the current increment

Opening the app now goes directly to Add your email on a fresh installation or to the cached inbox when accounts exist. NativePHP opens the launch route at 1440×900, minimum 800×600. There is no application login, registration, automatic user creation, or profile provisioning. Appearance and account management are available directly.

The optional command `php artisan mail:demo` adds two clearly marked sample accounts with eight cached messages to the active development database; no user ID is required. Repeated runs are harmless and existing non-demo accounts remain intact. Normal CLI uses MySQL; NativePHP uses a separate SQLite database. To preview in the NativePHP development database from Bash: `DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/nativephp.sqlite" php artisan mail:demo`. It never calls providers or runs automatically.

Gmail UI references reviewed: [inbox layouts](https://support.google.com/mail/answer/18522) and [reading pane](https://support.google.com/mail/answer/9499937). The implementation uses original Letter branding and existing icons/components.

Current functionality includes local mailbox browsing/search/pagination, plain-text reading, attachment metadata, account setup and protected credential references. IMAP/SMTP settings can be saved only when the Windows native cipher is available. A saved account can now be tested — a user-triggered "Test connection" action attempts a real IMAP login and SMTP handshake and records per-protocol status — but this does not create remote mailboxes or synchronize mail. Bounded mailbox discovery/sync, Gmail OAuth, sending, drafts, HTML rendering and attachment downloads remain future increments. Metadata search currently scans its scoped cache; FTS and large-mailbox profiling remain future work.

## M3 — Login-free startup and secure account configuration

User correction: application login is not part of this desktop product. ADR-004 supersedes the earlier decision to use authenticated application users. The M1/M2 records above are historical.

Objective: launch directly into email setup or the cached inbox, preserve existing mail, remove application authentication endpoints/UI, and save IMAP/SMTP settings and protected credential references.

Definition of Done review (scope recorded before implementation):

- [x] New installations show Add your email; returning installations open cached mail without a login/session dependency.
- [x] Migration preserves existing mail and legacy ownership metadata without requiring a User for new accounts.
- [x] Login, logout, password reset, profile and application security endpoints are unavailable; appearance remains available.
- [x] Loopback-only development access, NativePHP runtime gate and CSRF remain effective.
- [x] IMAP/SMTP form validates hostnames, ports, TLS modes, usernames and passwords; passwords are excluded from flashed input, Inertia props and logs.
- [x] Native platform encryption is behind a testable contract; no insecure fallback; failed storage rolls back account configuration.
- [x] Configured accounts are clearly distinguished from connected/synchronized accounts. Gmail OAuth is not misrepresented as implemented.
- [ ] Global format gate remains blocked by unrelated repository formatting; source formatting, tests, PHPStan, TypeScript, lint and build pass. See evidence below.
- [x] ADRs/shared rules reflect the corrected ownership and credential strategy; Windows runtime limitations are explicit.

- [ ] Windows acceptance: native encryption/decryption, app restart with saved credentials, loss of OS access, main-window resizing and keyboard navigation require a Windows runtime. This Linux environment cannot verify them. M3 is implemented but not fully accepted until these checks pass.

## Verification evidence — M3

- The initial new tests failed on the retained login/user dependency and absent account-configuration classes. The Inertia recording regression separately failed because it attempted to persist an entry, then passed after recording was disabled.
- Full PHP regression suite: `php artisan test --compact` passed **90 tests, 444 assertions, no skips**. Targeted tests cover first/repeat launch, absent legacy auth endpoints, legacy migration/data preservation, account selection, CSRF, native secret gate, loopback/hostname rejection, account validation, password whitespace, ciphertext binding/rotation/corruption, rollback, and secret-free responses/session data. No real mail provider calls are made.
- PHPStan now passes with zero errors. Removed the obsolete empty two-factor UserFactory method while removing application authentication; this resolves the previous static-analysis blocker.
- TypeScript, application lint, scoped frontend/docs formatting, explicit-path Pint and production build pass. `pint --dirty` remains unavailable because Git metadata is invalid. Unscoped `npm run check` reports 26 pre-existing formatting violations in agent instructions and root configuration files; no application source violation is reported. No dependencies or lint suppressions were added.
- Both forward migrations applied successfully to browser MySQL and NativePHP SQLite. MySQL schema confirms nullable legacy_user_id with no user foreign key. A separate in-memory SQLite upgrade test proves account/message/body preservation and removes the old user-deletion cascade. Native SQLite was backed up before applying the upgrade. Ownership rollback intentionally fails with recovery instructions rather than inventing user mappings; use a pre-migration backup for an ownership rollback.
- Independent review found the Inertia request recorder leakage described in ADR-002; fixed by disabling both server recording and client hooks. No other critical/important issue was reported.
- HTTP tests and frontend compilation are verified; an extra live HTTP smoke check could not run because no application server was listening at the configured localhost:8000. No browser automation runner is installed. Actual Windows encryption and UI verification remain blocked as listed above.

## M4a — Provider connection testing

Objective: given a saved account, actually attempt an IMAP login and an SMTP handshake using the stored configuration and decrypted credentials, classify success/failure without leaking provider or credential text, and record per-protocol and aggregate status. Bounded mailbox discovery/sync (LIST, SELECT, UID SEARCH/FETCH, UIDVALIDITY cursors, background sync jobs) is explicitly out of scope and deferred to M4b.

Critical paths: no IMAP client library installed anywhere in the dependency tree; SMTP reuses Symfony Mailer's `EsmtpTransport` (already a transitive dependency of `laravel/framework`, now formalized as direct); credential-storage failure must leave the account row untouched; connection parameters are read only from the persisted account, never from the request body; failure messages must never surface raw server/exception text that could echo credentials.

Definition of Done review — implementation delivered; acceptance gates remain:

- [x] A minimal raw-socket IMAP client (CAPABILITY/LOGIN/LOGOUT only) exists behind a fakeable transport seam; no third-party IMAP package was added.
- [x] SMTP connection testing reuses `Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport`; STARTTLS is required, never optional, when the account is configured for it.
- [x] Both protocol testers are contracts (`ImapConnectionTester`, `SmtpConnectionTester`) bound in the container and substituted with fakes in every Feature test; no test opens a socket to a real external host.
- [x] Failure results carry only a fixed `ConnectionFailureReason`-derived summary; raw provider/exception text is never returned, flashed, or logged.
- [x] The connection-test route reads host/port/credentials only from the persisted account; a crafted request body cannot redirect the test elsewhere.
- [x] `mail_accounts` gains `imap_status`, `smtp_status`, `last_connection_tested_at`; a credential-storage failure leaves all three untouched.
- [ ] Global static/format acceptance remains blocked by the pre-existing issues listed below. Relevant tests, scoped Pint, PHPStan, TypeScript, lint and build pass.
- [x] ADR-005 documents the raw-socket-vs-library decision, the SMTP reuse, and the synchronous-not-queued choice for this increment.

- [ ] Windows acceptance: this increment introduces no new platform gate (connection testing has none, unlike ADR-002's credential boundary), but it has only been run against fakes/local sockets on Linux; a real provider round trip on Windows is not verified here.

## Verification evidence — M4a

- Full PHP regression suite: `php artisan test --compact` passed **110 tests, 512 assertions, no skips** (up from 90/444 after M3). New coverage: `tests/Unit/RawImapClientTest.php` (implicit-TLS and STARTTLS success sequences including the post-STARTTLS `CAPABILITY` re-issue, tagged `NO`/`BAD` handling, missing-STARTTLS refusal, read timeout — all against an in-memory scripted socket, no real I/O), `tests/Unit/EsmtpConnectionTesterTest.php` (a real connection-refused round trip against a closed local port, to prove the classification wiring end to end without any external host), and `tests/Feature/MailAccountConnectionTest.php` (success, per-protocol failure identification, credential-storage-unavailable leaves the row untouched, nonexistent account 404s, request body cannot override the tested host/port, repeated tests keep only the latest result, secrets never appear in the response/session/devtools recorder, and the account-creation flash copy no longer claims testing is unavailable).
- The first IMAP unit test run failed on a test-file quoting bug (single-quoted `\r\n` literals not being interpreted as CRLF bytes), not the implementation; fixed by using double-quoted strings for scripted protocol responses.
- `vendor/bin/phpstan analyse` (Larastan level 7): first run reported eight `property.notFound` errors on `MailAccount`'s `imap_*`/`smtp_*` columns — the first code in the application to access them as object properties rather than through mass assignment or an explicit column allowlist. Fixed with `@property` PHPDoc annotations on `MailAccount`, the same pattern already used on `MailMessage`. Passes with zero errors afterward.
- `npm run types:check`: passed. Scoped `npm run check:fix -- resources/js/pages/accounts resources/js/types/mail.ts resources/js/routes/accounts` and the new ADR file: passed formatting and lint. `npm run build`: passed; the pre-existing optional `fontaine` warning remains, no dependency was added for it.
- `vendor/bin/pint --format agent` was run explicitly over every new/changed PHP file (`--dirty` remains unavailable: this working directory has no `.git` repository at all, not just invalid metadata). Two files needed formatting fixes (import ordering, brace/operator spacing); both applied cleanly with no behavior change.
- `composer.json` gained one direct requirement, `symfony/mailer` (flagged to and approved by the user before editing): the package was already installed transitively via `laravel/framework`; `composer.lock`'s content-hash was refreshed with `composer update symfony/mailer --no-install`, which reported "Nothing to modify in lock file" — no new package was downloaded.
- The new migration (`imap_status`, `smtp_status`, `last_connection_tested_at` on `mail_accounts`) applied successfully to the active development database.
- Real provider round trips (an actual IMAP/SMTP server on the far end) and any Windows-specific behavior are **not exercised** here — all network-facing tests use fakes or a same-process closed local port. Do not consider provider interoperability proven until this has been tried against a real mailbox.

Next coherent increment (M4b): bounded IMAP mailbox discovery and sync — LIST, SELECT/EXAMINE, UID SEARCH/FETCH, UIDVALIDITY-aware cursors, and background execution via NativePHP's queue worker. The raw IMAP client and its fakeable transport seam from M4a are the foundation that increment extends.
