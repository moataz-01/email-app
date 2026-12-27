<?php

namespace App\Exceptions;

/**
 * The provider revoked the account's sign-in (for example, a changed password or removed app access).
 * Retrying cannot help; the user must sign in again.
 */
class MailSignInRequired extends MailAccessTokenUnavailable {}
