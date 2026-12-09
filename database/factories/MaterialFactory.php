<?php

namespace Database\Factories;

use App\Models\Material;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Material>
 */
class MaterialFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->unique()->words(2, true),
            'unit' => 'шт',
            'price' => 100000, // kopecks
            'stock_qty' => 0,
            'min_stock_qty' => 0,
            'lot_size' => null,
        ];
    }

    public function priced(int $price): static
    {
        return $this->state(fn () => ['price' => $price]);
    }

    public function lowOnStock(): static
    {
        return $this->state(fn () => ['stock_qty' => 1, 'min_stock_qty' => 5]);
    }
}
