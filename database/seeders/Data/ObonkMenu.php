<?php

namespace Database\Seeders\Data;

/**
 * The Obonk Solo e-menu 2025 (Obonk and Senyawa) from database/data/menu-obonk-solo-2025.json, shaped as
 * `odoo:sinkron-menu` keeps menu items. The same file feeds the draft menu on Odoo 20 staging
 * (deploy/odoo-staging/menu-solo.py). Prices are before PB1, as printed and as in the Odoo 12 Solo pricelist.
 */
final class ObonkMenu
{
    public const FILE = 'data/menu-obonk-solo-2025.json';

    public static function data(): array
    {
        return json_decode(file_get_contents(database_path(self::FILE)), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array{name: string, station: string, brand: string}> in menu order */
    public static function categories(): array
    {
        return array_map(fn ($c) => ['name' => $c['name'], 'station' => $c['station'], 'brand' => $c['brand']], self::data()['categories']);
    }

    /**
     * The dishes in menu order; option values carry price_extra before PB1.
     *
     * @return list<array{category: string, name: string, description: ?string, price: int, options: array}>
     */
    public static function items(): array
    {
        $data = self::data();
        $valueId = 100;
        $items = [];
        foreach ($data['categories'] as $category) {
            foreach ($category['items'] as $item) {
                $options = array_map(function ($option) use ($data, &$valueId) {
                    $option = is_string($option) ? $data['options'][$option] : $option;

                    return [
                        'attribute_id' => crc32($option['name']) % 1000,
                        'name' => $option['name'],
                        'display_type' => empty($option['multi']) ? 'radio' : 'multi',
                        'values' => array_map(function ($value) use (&$valueId) {
                            [$name, $extra] = is_array($value) ? $value : [$value, 0];

                            return ['id' => ++$valueId, 'name' => $name, 'price_extra' => $extra];
                        }, $option['values']),
                    ];
                }, $item['options'] ?? []);

                $items[] = [
                    'category' => $category['name'],
                    'name' => $item['name'],
                    'description' => $item['description'] ?? null,
                    'price' => $item['price'],
                    'options' => $options,
                ];
            }
        }

        return $items;
    }
}
