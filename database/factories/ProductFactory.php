<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'odoo_product_id' => $this->faker->unique()->numberBetween(1, 99999),
            'name' => 'Tenderloin',
            'uom' => 'kg',
            'unit_cost' => 185000,
            'category' => 'Daging',
        ];
    }
}
