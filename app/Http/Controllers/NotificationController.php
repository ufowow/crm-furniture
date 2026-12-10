<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesWorkspace;
use App\Models\Notification;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The journal of the notifications (spec §15.7): why a message did not come
 * — the status, the time and the last error of every record. The personal
 * records are for everyone, the whole workspace — for the administrators
 * (`users.manage`).
 */
class NotificationController extends Controller
{
    use ResolvesWorkspace;

    public function __construct(protected TenantContext $context) {}

    public function index(Request $request): JsonResponse|View
    {
        $user = $request->user();
        $tenant = $this->requireTenant();

        $wholeWorkspace = $user->can('users.manage');

        $records = Notification::query()
            ->where('tenant_id', $tenant->id)
            ->when(! $wholeWorkspace, fn ($query) => $query->where('user_id', $user->id))
            // The name of the recipient — the column of the journal screen.
            ->with('user')
            ->latest('id')
            ->limit(50)
            ->get();

        if (! $request->wantsJson()) {
            return view('notifications.index', [
                'records' => $records,
                // The whole workspace instead of the own records only.
                'canSeeAll' => $wholeWorkspace,
            ]);
        }

        return response()->json([
            'data' => $records->map(fn (Notification $notification): array => [
                'id' => $notification->id,
                'user_id' => $notification->user_id,
                'event_code' => $notification->event_code,
                'status' => $notification->status,
                'scheduled_at' => $notification->scheduled_at?->toIso8601String(),
                'sent_at' => $notification->sent_at?->toIso8601String(),
                'attempts' => $notification->attempts,
                'last_error' => $notification->last_error,
            ])->all(),
        ]);
    }
}
