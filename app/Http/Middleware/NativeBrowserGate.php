<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Native\Desktop\Http\Middleware\PreventRegularBrowserAccess;
use Symfony\Component\HttpFoundation\Response;

/**
 * NativePHP's process-secret gate with one exception: the OAuth callback. The provider returns the user's own
 * browser to the app, and that browser cannot carry the app secret. The callback acts only on a single-use,
 * short-lived state that the app created, and the loopback/host checks in EnsureLocalWorkspace still apply.
 */
class NativeBrowserGate extends PreventRegularBrowserAccess
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->is('oauth/callback')) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
