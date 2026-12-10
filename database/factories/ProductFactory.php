<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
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
            'description' => null,
            'photo_path' => null,
            'price_mode' => Product::PRICE_MODE_AUTO,
            'fixed_price' => null,
            'markup_percent' => null,
        ];
    }

    /**
     * A product with the fixed sale price (spec §4.2): the markup does not apply.
     */
    public function fixed(int $price): static
    {
        return $this->state(fn () => ['price_mode' => Product::PRICE_MODE_FIXED, 'fixed_price' => $price]);
    }
}
