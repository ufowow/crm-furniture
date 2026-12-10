<?php

namespace App\Console\Commands;

use App\Services\Telegram\UpdateHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * The long polling of the bot updates for the local development (spec §15.7
 * demands the webhook in production; see DECISIONS). The same UpdateHandler
 * processes the updates, the loop stops on Ctrl+C.
 */
class TelegramPollCommand extends Command
{
    protected $signature = 'telegram:poll {--timeout=25 : The long polling timeout in seconds}';

    protected $description = 'Fetch the Telegram updates by long polling (development only)';

    public function handle(UpdateHandler $handler): int
    {
        $token = (string) config('services.telegram.bot_token');

        if ($token === '') {
            $this->error('TELEGRAM_BOT_TOKEN is not configured.');

            return self::FAILURE;
        }

        $this->components->info('Polling Telegram updates, Ctrl+C stops.');

        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, function () {
                exit(self::SUCCESS);
            });
        }

        $offset = 0;

        while (true) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            $response = Http::asJson()
                ->timeout((int) $this->option('timeout') + 5)
                ->post('https://api.telegram.org/bot'.$token.'/getUpdates', [
                    'offset' => $offset,
                    'timeout' => (int) $this->option('timeout'),
                ]);

            foreach ((array) ($response->json('result') ?? []) as $update) {
                $offset = max($offset, (int) $update['update_id'] + 1);
                $handler->handle((array) $update);
            }
        }
    }
}
