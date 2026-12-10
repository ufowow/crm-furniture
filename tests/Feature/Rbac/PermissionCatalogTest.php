<?php

namespace Tests\Feature\Rbac;

use App\Models\Permission;
use App\Support\PermissionCatalog;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PermissionCatalogTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Catalog from spec §6.3: [code => supports_own_scope].
     *
     * @return array<string, bool>
     */
    private function expected(): array
    {
        return [
            'orders.view' => true,
            'orders.create' => false,
            'orders.edit' => true,
            'orders.delete' => false,
            'orders.change_status' => true,
            'orders.edit_fact' => false,
            'tasks.view' => true,
            'tasks.take' => true,
            'tasks.complete' => true,
            'tasks.assign' => false,
            'products.view' => false,
            'products.edit' => false,
            'products.view_cost' => false,
            'operations.view' => false,
            'operations.edit' => false,
            'stock.view' => false,
            'stock.edit' => false,
            'stock.receive' => false,
            'clients.view' => false,
            'clients.edit' => false,
            'documents.view' => true,
            'documents.generate' => false,
            'documents.send' => false,
            'finance.view_cost' => false,
            'finance.view_profit' => false,
            'finance.reports' => false,
            'settings.manage' => false,
            'roles.manage' => false,
            'users.manage' => false,
            'presets.manage' => false,
        ];
    }

    public function test_seeder_fills_the_whole_catalog(): void
    {
        $this->seed(PermissionSeeder::class);

        $this->assertSame(30, Permission::query()->count());

        $catalog = Permission::query()->pluck('supports_own_scope', 'code')->all();

        $expected = $this->expected();
        $this->assertSame(array_keys($expected), array_keys($catalog), 'Catalog codes must match spec §6.3');

        foreach ($expected as $code => $supportsOwnScope) {
            $this->assertSame($supportsOwnScope, (bool) $catalog[$code], "supports_own_scope mismatch for {$code}");
            $this->assertNotSame('', Permission::query()->find($code)->description);
            $this->assertArrayHasKey(Permission::query()->find($code)->module, PermissionCatalog::modules());
        }
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->seed(PermissionSeeder::class);

        $this->assertSame(30, Permission::query()->count());
    }

    public function test_catalog_supports_own_scope_only_where_spec_allows(): void
    {
        $ownCodes = array_keys(array_filter($this->expected()));

        $this->assertSame(
            ['orders.view', 'orders.edit', 'orders.change_status', 'tasks.view', 'tasks.take', 'tasks.complete', 'documents.view'],
            $ownCodes,
        );

        foreach (PermissionCatalog::codes() as $code) {
            $this->assertSame(
                in_array($code, $ownCodes, true),
                PermissionCatalog::supportsOwnScope($code),
            );
        }
    }
}
