<?php

namespace App\Http\Controllers;

use App\Actions\Mail\DiscoverMailSettings;
use App\Http\Requests\DiscoverMailSettingsRequest;
use Illuminate\Http\JsonResponse;

class MailSettingsDiscoveryController extends Controller
{
    public function store(DiscoverMailSettingsRequest $request, DiscoverMailSettings $discover): JsonResponse
    {
        $settings = $discover->handle($request->validated('email'));

        return response()->json(['settings' => $settings?->toArray()])
            ->header('Cache-Control', 'no-store, private');
    }
}
