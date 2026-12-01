<?php

namespace Database\Factories;

use App\Models\MenuCategory;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MenuCategory> */
class MenuCategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'odoo_pos_category_id' => $this->faker->unique()->numberBetween(1, 99999),
            'name' => 'Steak',
            'sequence' => 1,
            'station' => 'dapur',
        ];
    }
}
