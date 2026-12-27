<?php

namespace App\Services\Mail\Imap\Exceptions;

/**
 * The server answered a command with NO: the connection is fine, but this change cannot be made,
 * for example because the message or folder no longer exists.
 */
class ImapCommandRejectedException extends ImapProtocolException {}
