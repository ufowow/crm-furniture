<?php

namespace App\Http\Controllers;

use App\Services\Telegram\UpdateHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * The webhook of the bot (spec §15.7): outside of the auth and the CSRF,
 * the secret of the header `X-Telegram-Bot-Api-Secret-Token` is checked on
 * every request. The answer is always 200 — Telegram retries the rest.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, UpdateHandler $handler): Response
    {
        $expected = (string) config('services.telegram.secret');

        abort_unless($expected !== '' && hash_equals($expected, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        try {
            $handler->handle((array) $request->json()->all());
        } catch (Throwable $error) {
            // The processing failed — Telegram does not retry the 200
            // answers, so the error goes to the log and the answer stays 200.
            report($error);
        }

        return response('OK', 200);
    }
}
