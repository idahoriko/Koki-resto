<?php

namespace Database\Factories;

use App\Models\MenuItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MenuItem> */
class MenuItemFactory extends Factory
{
    /** Sirloin Wagyu at Rp 179.000 + PB1 10%, with doneness and sauce like the Odoo staging test menu. */
    public function definition(): array
    {
        $value = fn (int $id, string $name, int $extra = 0) => ['id' => $id, 'name' => $name, 'price_extra' => $extra, 'display_extra' => intdiv($extra * 11, 10)];

        return [
            'odoo_product_id' => $this->faker->unique()->numberBetween(1, 99999),
            'odoo_template_id' => $this->faker->numberBetween(1, 99999),
            'name' => 'Sirloin Wagyu',
            'price' => 179000,
            'display_price' => 196900,
            'taxes' => [['id' => 23, 'name' => 'PB1 10%', 'amount' => 10, 'included' => false]],
            'options' => [
                ['attribute_id' => 8, 'name' => 'Kematangan', 'display_type' => 'radio', 'values' => [
                    $value(16, 'Medium Rare'), $value(17, 'Medium'), $value(18, 'Well Done'),
                ]],
                ['attribute_id' => 9, 'name' => 'Saus', 'display_type' => 'radio', 'values' => [
                    $value(19, 'BBQ'), $value(20, 'Mushroom'), $value(21, 'Black Pepper', 5000),
                ]],
            ],
            'sequence' => 0,
            'active' => true,
            'synced_at' => now(),
        ];
    }
}
