<?php

namespace App\Providers;

use App\Models\Document;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Telegram\HttpTelegramTransport;
use App\Services\Telegram\TelegramTransport;
use App\Support\PermissionCatalog;
use App\Support\TenantContext;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);

        // The transport of Telegram (spec §15.7): the Bot API over the Http
        // facade. The tests replace the binding with a fake — the same
        // pattern as CostingStrategy.
        $this->app->singleton(TelegramTransport::class, HttpTelegramTransport::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(Gate $gate): void
    {
        $this->registerPermissions($gate);
    }

    /**
     * One ability per catalog code. Scope semantics (spec §6.2):
     * - 'all' — always allowed;
     * - 'own' — only for records where the user is creator, assignee or responsible;
     * - not granted — denied. The owner role is always allowed (Gate::before).
     */
    protected function registerPermissions(Gate $gate): void
    {
        $gate->before(function (User $user, string $ability): ?bool {
            if (! PermissionCatalog::exists($ability)) {
                return null;
            }

            return $user->isOwner() ? true : null;
        });

        foreach (PermissionCatalog::codes() as $code) {
            $gate->define($code, function (User $user, ?Model $record = null) use ($code): bool {
                $role = self::roleOf($user);

                return match ($role?->scopeFor($code)) {
                    Permission::SCOPE_ALL => true,
                    Permission::SCOPE_OWN => $record !== null && self::recordBelongsTo($record, $user),
                    default => false,
                };
            });
        }

        // The role list is also needed on the employees screen (spec §6.5), where users.manage is enough.
        $gate->define('roles.list', function (User $user): bool {
            $role = self::roleOf($user);

            return $role !== null
                && ($role->scopeFor('roles.manage') !== null || $role->scopeFor('users.manage') !== null);
        });
    }

    /**
     * Role of the user in the active workspace (spec: one role per user per workspace).
     */
    protected static function roleOf(User $user): ?Role
    {
        return app(TenantContext::class)->role() ?? $user->currentRole();
    }

    /**
     * Generic 'own' scope check: the record references the user via
     * created_by, assignee_id or user_id — the user is its creator, assignee
     * or responsible one (spec §6.2). An order can have a different creator
     * and assignee, so any match counts.
     */
    public static function recordBelongsTo(Model $record, User $user): bool
    {
        foreach (['created_by', 'assignee_id', 'user_id'] as $column) {
            $value = $record->getAttribute($column);

            if ($value !== null && (int) $value === (int) $user->getKey()) {
                return true;
            }
        }

        // A document has no user columns of its own — it belongs to the user
        // through its order (creator or assignee, the 'own' scope of
        // documents.view, spec §6.3).
        $order = $record instanceof Document ? $record->order()->first() : null;

        return $order !== null && self::recordBelongsTo($order, $user);
    }
}
