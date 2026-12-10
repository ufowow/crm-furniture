<?php

namespace Database\Factories;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Asset>
 */
class AssetFactory extends Factory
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
            'client_id' => null,
            'type' => Asset::TYPE_VEHICLE,
            'title' => fake()->unique()->words(2, true),
            'custom_fields' => [],
        ];
    }

    /**
     * A car of a client: the fields of the auto repair preset (spec §7).
     */
    public function vehicle(?Client $client = null): static
    {
        return $this->state(fn () => [
            'client_id' => $client?->id,
            'title' => fake()->unique()->randomElement(['Toyota Camry', 'Lada Vesta', 'Kia Rio']).' '.fake()->numberBetween(2008, 2020),
            'custom_fields' => [
                'plate_number' => fake()->unique()->randomLetter().fake()->numerify('###').fake()->randomLetter().fake()->randomNumber(2),
                'vin' => fake()->unique()->regexify('[A-HJ-NPR-Z0-9]{17}'),
                'mileage' => fake()->numberBetween(10_000, 250_000),
            ],
        ]);
    }
}
