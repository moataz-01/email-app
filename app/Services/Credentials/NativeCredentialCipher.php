<?php

namespace App\Services\Credentials;

use App\Contracts\CredentialCipher;
use App\Exceptions\CredentialStorageUnavailable;
use Native\Desktop\System;
use Throwable;

class NativeCredentialCipher implements CredentialCipher
{
    /**
     * Electron safeStorage uses DPAPI on Windows and the Keychain on macOS.
     * Linux may silently fall back to its insecure basic_text backend.
     */
    private const PROTECTED_PLATFORMS = ['Windows', 'Darwin'];

    public function __construct(private System $system, private string $osFamily = PHP_OS_FAMILY) {}

    public function available(): bool
    {
        if (! config('nativephp-internal.running') || ! in_array($this->osFamily, self::PROTECTED_PLATFORMS, true)) {
            return false;
        }

        try {
            return $this->system->canEncrypt();
        } catch (Throwable) {
            return false;
        }
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        if (! $this->available()) {
            throw new CredentialStorageUnavailable;
        }

        try {
            $encrypted = $this->system->encrypt($plaintext);
            if (! is_string($encrypted) || $encrypted === '' || hash_equals($plaintext, $encrypted)) {
                throw new CredentialStorageUnavailable;
            }

            return $encrypted;
        } catch (Throwable) {
            throw new CredentialStorageUnavailable;
        }
    }

    public function decrypt(#[\SensitiveParameter] string $ciphertext): string
    {
        if (! $this->available()) {
            throw new CredentialStorageUnavailable;
        }

        try {
            $decrypted = $this->system->decrypt($ciphertext);
            if (! is_string($decrypted) || $decrypted === '') {
                throw new CredentialStorageUnavailable;
            }

            return $decrypted;
        } catch (Throwable) {
            throw new CredentialStorageUnavailable;
        }
    }
}
