<?php

namespace Database\Factories;

use App\Models\DiningTable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DiningTable> */
class DiningTableFactory extends Factory
{
    public function definition(): array
    {
        return [
            'odoo_table_id' => $this->faker->unique()->numberBetween(1, 99999),
            'odoo_floor_id' => 2,
            'floor_name' => 'Lantai 1',
            'number' => $this->faker->numberBetween(1, 30),
            'seats' => 4,
            'qr_code' => fn () => DiningTable::newQrCode(),
            'active' => true,
            'synced_at' => now(),
        ];
    }
}
