<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\NotificationPref;
use App\Services\NotificationPrefsService;
use App\Services\Telegram\TelegramLinkService;
use App\Support\NotificationEvents;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The personal cabinet data (spec §15.4): the Telegram status with the fresh
 * link and the subscription mode of every event. The route is auth-only —
 * it is the profile of the user, no workspace right is needed; the modes
 * belong to the active workspace.
 */
class NotificationPrefsController extends Controller
{
    use ResolvesWorkspace;

    public function __construct(
        protected TenantContext $context,
        protected NotificationPrefsService $prefs,
        protected TelegramLinkService $links,
    ) {}

    /**
     * The data of the cabinet screen (spec §15.4): the chat is linked or not,
     * the subscription mode of every catalog event. The JSON answers the API,
     * the HTML answers the screen of the stage 8B (the link itself is issued
     * by POST /telegram/link — a page view does not burn tokens).
     */
    public function index(Request $request): JsonResponse|View
    {
        $user = $request->user();

        if (! $request->wantsJson()) {
            $tenant = $this->requireTenant();

            return view('notification-prefs.index', [
                'chatId' => $user->telegram_chat_id,
                'botConfigured' => (string) config('services.telegram.bot_username') !== '',
                'events' => NotificationEvents::all(),
                // The current mode of every event: the override or the default.
                'modes' => $this->prefs->allFor($user, $tenant),
                'canSeeAllJournal' => $user->can('users.manage'),
            ]);
        }

        $tenant = $this->context->tenant();

        return response()->json([
            'data' => [
                'telegram_chat_id' => $user->telegram_chat_id,
                'link_url' => $this->links->linkUrl($user),
                // The modes of the active workspace; null — none is selected.
                'modes' => $tenant === null ? null : $this->prefs->allFor($user, $tenant),
                'events' => collect(NotificationEvents::all())
                    ->map(fn (array $event): array => [
                        'label' => $event['label'],
                        'permissions' => $event['permissions'],
                        'mode' => $event['mode'],
                    ])
                    ->all(),
            ],
        ]);
    }

    /**
     * The mode of one event (the API: event_code+mode) or the mass save of
     * the screen (`prefs` = {event_code: mode}) — instant | digest | off
     * (spec §15.4). An unknown event or mode is rejected with 422.
     */
    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $tenant = $this->requireTenant();
        $user = $request->user();

        if ($request->has('prefs')) {
            foreach ($this->validatePrefs($request) as $code => $mode) {
                $this->prefs->set($user, $tenant, $code, $mode);
            }

            if ($request->wantsJson()) {
                return response()->json(['data' => ['saved' => true]]);
            }

            return redirect()->back()->with('success', __('Подписки сохранены.'));
        }

        $data = $request->validate([
            'event_code' => ['required', 'in:'.implode(',', array_keys(NotificationEvents::all()))],
            'mode' => ['required', 'in:'.implode(',', [
                NotificationPref::MODE_INSTANT,
                NotificationPref::MODE_DIGEST,
                NotificationPref::MODE_OFF,
            ])],
        ]);

        $this->prefs->set($user, $tenant, $data['event_code'], $data['mode']);

        if ($request->wantsJson()) {
            return response()->json(['data' => [
                'event_code' => $data['event_code'],
                'mode' => $data['mode'],
            ]]);
        }

        return redirect()->back()->with('success', __('Подписки сохранены.'));
    }

    /**
     * The mass format of the cabinet screen: the keys of `prefs` are the
     * catalog events, the values are the modes. Validation `prefs.*` covers
     * the modes, the keys are checked against the catalog by hand (a dot in
     * the event code does not pass through the rule syntax).
     *
     * @return array<string, string>
     */
    protected function validatePrefs(Request $request): array
    {
        $request->validate(['prefs' => ['required', 'array']]);

        $modes = [
            NotificationPref::MODE_INSTANT,
            NotificationPref::MODE_DIGEST,
            NotificationPref::MODE_OFF,
        ];

        $prefs = (array) $request->input('prefs');

        foreach ($prefs as $code => $mode) {
            if (! NotificationEvents::exists((string) $code) || ! in_array($mode, $modes, true)) {
                throw ValidationException::withMessages([
                    'prefs.'.$code => __('Неизвестное событие или режим подписки.'),
                ]);
            }
        }

        return $prefs;
    }
}
