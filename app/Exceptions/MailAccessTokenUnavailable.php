<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A signed-in account has no usable access token right now. The message is safe to show the user.
 */
class MailAccessTokenUnavailable extends RuntimeException implements ShouldntReport {}
