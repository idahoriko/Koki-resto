<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Outlet> */
class OutletFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => 'Outlet '.$this->faker->unique()->city(),
            'brand' => 'Obonk',
            'odoo_company_id' => 24,
            'odoo_stock_location_id' => 8,
            'odoo_scrap_location_id' => 16,
        ];
    }
}
