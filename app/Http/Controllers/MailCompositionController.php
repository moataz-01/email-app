<?php

namespace App\Http\Controllers;

use App\Actions\Mail\PrepareMailComposition;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MailCompositionController extends Controller
{
    public function show(Request $request, MailAccount $account, MailMessage $message, PrepareMailComposition $prepare): JsonResponse
    {
        abort_unless($message->mail_account_id === $account->id, 404);
        $data = $request->validate(['mode' => ['required', 'string', 'in:reply,reply_all,forward']]);

        return response()->json($prepare->handle($message, $data['mode']))
            ->header('Cache-Control', 'private, no-store');
    }
}
