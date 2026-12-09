<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    /**
     * Fill the global permission catalog (spec §6.3), idempotently.
     */
    public function run(): void
    {
        foreach (PermissionCatalog::definitions() as $definition) {
            Permission::query()->updateOrCreate(
                ['code' => $definition['code']],
                $definition,
            );
        }
    }
}
