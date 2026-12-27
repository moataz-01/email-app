# ADR-002: Platform-protected credentials

## Status

Accepted; implemented in M3 for Windows and extended to macOS in M5. A packaged Windows build saved a password and read it back after a restart in M10. Acceptance on macOS is pending.

## Context

Desktop application keys distributed in an application bundle cannot protect user passwords effectively. Installed NativePHP Desktop 2.3 exposes `System::canEncrypt`, `encrypt`, and `decrypt`; its Electron bridge uses `safeStorage`.

## Decision

Use CredentialCipher backed by NativePHP System encryption and CredentialStore for persistence. Enable password entry only when NativePHP is running on Windows or macOS and canEncrypt succeeds. Electron safeStorage uses DPAPI on Windows and the Keychain on macOS. The browser and Linux fail closed, because Linux may select an insecure basic_text backend and NativePHP 2.3 does not expose which backend was chosen. Accounts will hold only an opaque credential reference, excluded from UI serialization. Ciphertext is stored separately in mail_credentials, uniquely bound to the account; its encrypted payload also carries the account ID. React never receives persisted secrets. Configuration and credential-reference writes share a transaction; encryption failure leaves no partial account. Check encryption availability and fail closed if the platform bridge cannot protect credentials; do not silently fall back to a bundled APP_KEY or plaintext. Mock the platform boundary in normal tests.

## Alternatives Considered

- Laravel encrypted casts using bundled APP_KEY: insufficient key separation for a distributed desktop client.
- New OS credential package: unnecessary until the installed bridge is evaluated on Windows.
- Plaintext development fallback: rejected.

## Consequences

The account form can save settings in the Windows and macOS runtimes; browser and Linux password entry remains disabled. Automated tests use a cipher fake to exercise persistence, replacement, corruption, account binding and rollback, and fake the native bridge to cover the platform policy. They do not prove real DPAPI or Keychain encryption, restart, or decryption behavior. On macOS the safeStorage key lives in a Keychain item named after the application and guarded by its code signature. Renaming or re-signing the app after release can trigger Keychain prompts or make saved passwords unreadable, so the product name and signing identity must be final before the first public build. Those acceptance checks remain outstanding on macOS. OS encryption protects storage, not malicious software running as the same OS user. Inertia DevTools recording and client hooks are explicitly disabled: its local defaults record request/response bodies and omit the new password fields and native process-secret header from redaction. Tests exercise an Inertia POST in the local environment to prevent this regression. Passwords are also excluded from trimming and session flash data.

Background workers must be tested for access to the NativePHP bridge. OAuth client registration, PKCE/state/callback validation, and token lifecycle are covered by ADR-007.
