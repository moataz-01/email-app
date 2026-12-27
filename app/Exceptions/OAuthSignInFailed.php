<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A sign-in that could not finish. The message is safe to show in the user's browser and in the app.
 */
class OAuthSignInFailed extends RuntimeException implements ShouldntReport {}
