# Releasing Letter

This guide is for the owner of the project. It covers the one-time setup, how to release a version, and the acceptance checklist to go through before publishing one.

## One-time setup

Decide the first two before anyone installs Letter. Changing them later breaks updates or saved passwords for people who already have it.

1. **App ID.** A name of your own in reverse-domain form, such as `com.yourcompany.letter`. Set it as the repository variable `NATIVEPHP_APP_ID`. The release stops without it.
2. **Product name and signing identity.** The product name is `Letter` (`APP_NAME`). macOS ties saved passwords to the name and the signing certificate.
3. **Publisher details.** Replace every `[OWNER: …]` in `docs/site/index.html` and `docs/site/privacy.html`. Read the privacy policy as you do: you are the one making its promises. Optional repository variables: `NATIVEPHP_APP_AUTHOR`, `NATIVEPHP_APP_COPYRIGHT`, `NATIVEPHP_APP_WEBSITE`.
4. **Homepage.** In the repository settings, under Pages, choose "GitHub Actions" as the source. Then run the `pages` workflow by hand from the Actions tab. It refuses to publish while owner details are missing.

Variables and secrets go in the repository settings under "Secrets and variables", then "Actions". Enter them there yourself, and never in a chat, an issue or a file.

### Signing on macOS

Needs a paid Apple Developer account. macOS blocks unsigned downloads, and automatic updates on the Mac work only when signed.

1. Create a "Developer ID Application" certificate and export it with its private key as a `.p12` file.
2. Add the secrets `MAC_CERTIFICATE_P12_BASE64` (the file in base64), `MAC_CERTIFICATE_PASSWORD`, `NATIVEPHP_APPLE_ID`, `NATIVEPHP_APPLE_ID_PASS` (an app-specific password) and `NATIVEPHP_APPLE_TEAM_ID`.

### Signing on Windows

Without a signature, Windows SmartScreen warns people before they can run the installer.

- The workflow supports Microsoft's Azure Artifact Signing (formerly Trusted Signing). [Check first that your country and account type are accepted](https://learn.microsoft.com/azure/artifact-signing/quickstart), because public certificates are limited to certain countries. Add all seven `AZURE_*` and `NATIVEPHP_AZURE_*` secrets listed at the top of `.github/workflows/release.yml`.
- If you are not eligible, a code-signing certificate from a commercial authority also works, but the workflow needs a change for it.

### Sign in with Google and Microsoft

Without a client ID, that provider's button stays switched off, and Gmail or Outlook.com accounts cannot be added.

- **Google:** create an OAuth client of type "Desktop app". Set the variable `GOOGLE_OAUTH_CLIENT_ID` and the secret `GOOGLE_OAUTH_CLIENT_SECRET_DESKTOP`. Letter uses `https://mail.google.com/`, a restricted scope, so Google must verify the app before the public can use it. That needs the published homepage and privacy policy, and [may include a security assessment](https://developers.google.com/identity/protocols/oauth2/production-readiness/restricted-scope-verification). Until then only the test users you list can sign in. Start early, because the review takes time.
- **Microsoft:** register an app for personal and work accounts, with the platform "Mobile and desktop applications" and the redirect address `http://127.0.0.1`. Set the variable `MICROSOFT_OAUTH_CLIENT_ID`.

## Releasing a version

1. Write the release notes in `docs/releases/<version>.md`. The release stops without them.
2. Commit and push to `main`, and wait for the `tests` workflow to pass.
3. Create and push the tag, for example `v0.1.0`. Versions have three numbers and no suffix.
4. The `release` workflow runs the tests, builds both systems, checks the files and signatures, and creates a draft release. If anything fails, there is no draft.
5. Go through the checklist below with the files from the draft.
6. Publish the draft. Installed copies update the next time they start and quit.

If signing is not set up for both systems, the draft is titled "unsigned test build" and marked as a pre-release. Keep that mark: the updater ignores pre-releases, so nobody is moved to an unsigned version. An unsigned Mac build only proves that the build works: macOS may refuse to open it. An unsigned Windows build can be installed for testing after a SmartScreen warning.

A published version cannot be taken back from people who have installed it. To fix a mistake, release a higher version.

## Acceptance checklist

Use installers from the draft, not from your own build. Do the first table on Windows 11, on a Mac with Apple silicon and on an Intel Mac.

| Step                                                    | Expected result                                                                                 |
| ------------------------------------------------------- | ----------------------------------------------------------------------------------------------- |
| Download with a browser, then open the installer        | No security warning. The publisher shown is you                                                 |
| First start                                             | Letter opens on account setup within about 30 seconds                                           |
| Add an account, then quit and start again               | The account and its mail are still there, and syncing works without entering the password again |
| Send a message to yourself                              | It arrives, and a copy is in Sent                                                               |
| Star, move and delete a message                         | The change also shows in your provider's web mail after a sync                                  |
| Turn the network off, star a message, turn it on again  | The star reaches the server                                                                     |
| Open a newsletter                                       | It is readable, remote images are blocked until you allow them, and links open in your browser  |
| Leave Letter open and send yourself mail from elsewhere | One notification appears within about five minutes                                              |
| Start Letter while it is already running                | The open window comes to the front. No second window appears                                    |
| Uninstall, then reinstall                               | Your mail is still there                                                                        |

Do this table once, on either system.

| Account                                    | Check                                                                                                                |
| ------------------------------------------ | -------------------------------------------------------------------------------------------------------------------- |
| Gmail and Outlook.com                      | Sign in through the browser, sync, send. Sync again after more than an hour, when the first access token has expired |
| Yahoo and iCloud                           | Add with an app password, sync, send                                                                                 |
| A company or web-hosting mailbox over IMAP | Settings are found automatically, or can be typed in. Sync, send                                                     |
| A POP3 mailbox                             | Sync, send, and mail stays on the server by default                                                                  |

**Updates.** Install one version, publish a higher one, then start the installed version, wait for the "update ready" notification, quit and start again. The question mark at the top of the inbox shows the new version number, and your mail is still there. Do this on Windows and on a Mac before you announce Letter.
