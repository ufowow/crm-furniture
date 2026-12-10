<?php

namespace App\Services\Telegram;

use App\Models\Notification;
use App\Models\Tenant;
use App\Support\TenantSettings;
use Illuminate\Support\Facades\Lang;

/**
 * The HTML text of a notification (spec §15.7): the template comes from
 * `lang/ru/notifications.php` by the event code, the names of the concepts
 («заказ», «изделие») are substituted from the terminology of the
 * workspace, every substituted value is escaped — parse_mode HTML breaks on
 * raw «<» of the user data.
 */
class MessageRenderer
{
    public function __construct(protected TenantSettings $settings) {}

    public function render(Notification $notification): string
    {
        $tenant = $notification->tenant;
        $payload = $notification->payload ?? [];
        $financial = (bool) ($payload[Notification::PAYLOAD_FINANCIAL] ?? false);
        unset($payload[Notification::PAYLOAD_FINANCIAL]);

        $key = 'notifications.'.$notification->event_code;

        if (! Lang::has($key)) {
            return $notification->event_code;
        }

        $text = __($key, $this->params($tenant, $payload));

        if ($financial && Lang::has($key.'_financial')) {
            $text .= "\n".__($key.'_financial', $this->params($tenant, $payload));
        }

        $url = is_string($payload['url'] ?? null) ? $payload['url'] : null;

        if ($url !== null && $url !== '') {
            $text .= "\n".__('notifications.open', ['url' => $this->escape($url)]);
        }

        return $text;
    }

    /**
     * The payload for the template: everything is escaped (the lists line by
     * line), plus the terminology of the workspace.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    protected function params(Tenant $tenant, array $payload): array
    {
        $params = [];

        foreach ($payload as $key => $value) {
            $params[$key] = is_array($value)
                ? implode("\n", array_map(fn ($line) => $this->escape((string) $line), $value))
                : $this->escape((string) $value);
        }

        return $params + [
            'term' => $this->escape($tenant->term('order', 'Заказ')),
            'product_term' => $this->escape($tenant->term('product', 'Изделие')),
        ];
    }

    protected function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
