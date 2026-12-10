<?php

namespace App\Http\Controllers;

use App\Services\Telegram\TelegramLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The linking of the bot from the cabinet (spec §15.5): the issue of a
 * one-time link and the unlinking. The screen is made in the stage 8B —
 * here are the data and the routes for it.
 */
class TelegramLinkController extends Controller
{
    public function __construct(protected TelegramLinkService $links) {}

    /**
     * The fresh one-time link (15 minutes). JSON for the cabinet, the
     * redirect back for the form.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $url = $this->links->linkUrl($request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => ['link_url' => $url]], $url === null ? 503 : 201);
        }

        return $url === null
            ? redirect()->back()->with('error', __('Telegram не настроен: укажите TELEGRAM_BOT_USERNAME.'))
            : redirect()->back()->with('telegram_link_url', $url);
    }

    public function destroy(Request $request): JsonResponse|RedirectResponse
    {
        $this->links->unlink($request->user());

        if ($request->wantsJson()) {
            return response()->json(['data' => ['linked' => false]]);
        }

        return redirect()->back()->with('success', __('Telegram отвязан.'));
    }
}
