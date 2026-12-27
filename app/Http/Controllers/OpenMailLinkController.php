<?php

namespace App\Http\Controllers;

use App\Http\Requests\OpenMailLinkRequest;
use Illuminate\Http\JsonResponse;
use Native\Desktop\Facades\Shell;

class OpenMailLinkController extends Controller
{
    /** Opens a link the user clicked in a message in their default browser or mail app, never inside Letter. */
    public function __invoke(OpenMailLinkRequest $request): JsonResponse
    {
        abort_unless(config('nativephp-internal.running'), 404);
        Shell::openExternal($request->validated('url'));

        return response()->json(['opened' => true])->header('Cache-Control', 'no-store, private');
    }
}
