<?php

namespace Database\Factories;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    /**
     * Define the model's default state. The tariff of the tests is the top
     * one: the workspaces of the tests have several members and roles of
     * their own — the limits of «Старт» would break every scenario (see
     * DECISIONS). The production default is «starter» (migration).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'plan' => 'ceh',
            'settings' => [],
        ];
    }
}
