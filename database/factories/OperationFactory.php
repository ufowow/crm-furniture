<?php

namespace Database\Factories;

use App\Models\Operation;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Operation>
 */
class OperationFactory extends Factory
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
            'unit' => 'изделие',
            'price' => 50000, // kopecks per unit
            'kind' => Operation::KIND_INTERNAL,
            'note' => null,
            'is_active' => true,
            'is_system' => false,
        ];
    }

    public function priced(int $price): static
    {
        return $this->state(fn () => ['price' => $price]);
    }

    public function external(): static
    {
        return $this->state(fn () => ['kind' => Operation::KIND_EXTERNAL, 'note' => 'Подрядчик']);
    }

    /**
     * The system operation «Работа» (addendum №1 §1.4).
     */
    public function work(int $price): static
    {
        return $this->state(fn () => [
            'name' => Operation::WORK_NAME,
            'unit' => Operation::WORK_UNIT,
            'price' => $price,
            'is_system' => true,
        ]);
    }
}
