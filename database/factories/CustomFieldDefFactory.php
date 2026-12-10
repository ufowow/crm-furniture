<?php

namespace Database\Factories;

use App\Models\CustomFieldDef;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomFieldDef>
 */
class CustomFieldDefFactory extends Factory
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
            'entity' => CustomFieldDef::ENTITY_PRODUCT,
            'key' => fake()->unique()->slug(2),
            'label' => fake()->unique()->words(2, true),
            'type' => CustomFieldDef::TYPE_TEXT,
            'options' => null,
            'required' => false,
            'position' => 0,
            'is_active' => true,
        ];
    }
}
