<?php

namespace App\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\Support\TelegramClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Called by Telegram, off-browser: the secret header set with setWebhook is
 * the credential, so the route carries no session and no audience. The only
 * thing it acts on is `/start <token>` from the deep link a signed-in staff
 * member created in Auri.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramClient $client): Response
    {
        $secret = config('services.telegram.webhook_secret');

        abort_unless(filled($secret) && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $chatId = $request->input('message.chat.id');

        if ($chatId === null || ! preg_match('/^\/start\s+(\S+)$/', (string) $request->input('message.text'), $start)) {
            return response()->noContent();
        }

        $user = User::query()
            ->where('telegram_link_token', hash('sha256', $start[1]))
            ->where('telegram_link_expires_at', '>', now())
            ->first();

        if ($user === null) {
            $client->send($chatId, 'Der Link ist abgelaufen. Erstelle in Auri einen neuen.');

            return response()->noContent();
        }

        $user->forceFill([
            'telegram_chat_id' => $chatId,
            'telegram_username' => $request->input('message.from.username'),
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
        ])->save();

        $client->send($chatId, 'Verbunden mit Auri CRM.');

        return response()->noContent();
    }
}
