<?php

namespace Database\Seeders\Data;

/**
 * Local example menu: the Obonk part of the Obonk Solo e-menu 2025 (prices as printed, in thousands). Only for the
 * seeder, to see the guest pages with a real-looking menu. In production the menu is copied from Odoo.
 */
final class ObonkMenu
{
    /** [name, station] in menu order. */
    public const CATEGORIES = [
        ['Steak Wagyu & Import', 'dapur'],
        ['Steak Meltique', 'dapur'],
        ['Steak Lokal', 'dapur'],
        ['Fish', 'dapur'],
        ['Steak Goreng / Crispy', 'dapur'],
        ['Menu Nasi', 'dapur'],
        ['Snack & Menu Tambahan', 'dapur'],
        ['Shake & Float', 'bar'],
        ['Juice', 'bar'],
        ['Lain-lain', 'bar'],
    ];

    /** @return array<int, array{category: string, name: string, description: ?string, shown: int, options: array}> */
    public static function items(): array
    {
        $id = 100;
        $option = function (string $name, array $values) use (&$id) {
            return ['attribute_id' => crc32($name) % 1000, 'name' => $name, 'display_type' => 'radio', 'values' => array_map(function ($v) use (&$id) {
                [$label, $extra] = is_array($v) ? $v : [$v, 0];

                return ['id' => ++$id, 'name' => $label, 'price_extra' => round($extra / 1.1, 2), 'display_extra' => $extra];
            }, $values)];
        };
        $doneness = fn () => $option('Kematangan', ['Rare', 'Medium Rare', 'Medium', 'Medium Well', 'Well Done']);
        $sauce = fn () => $option('Saus', ['Barbeque', 'Mushroom', 'Blackpepper']);
        $size = fn (int $extra) => $option('Ukuran', ['Small', ['Reguler', $extra * 1000]]);
        $hotIced = fn () => $option('Penyajian', ['Es', 'Panas']);
        $steak = fn (array $more = []) => [...$more, $doneness(), $sauce()];

        $grilled = 'dibakar dengan pilihan cara memasak dan saus spesial.';
        $rows = [
            ['Steak Wagyu & Import', 'Sirloin Wagyu', 203, "Potongan daging sapi wagyu yang dikenal empuk dari bagian has luar, memiliki lemak menempel pada bagian dagingnya, {$grilled}", $steak()],
            ['Steak Wagyu & Import', 'Ribeye Wagyu', 203, "Potongan daging sapi wagyu yang dikenal empuk dari bagian rusuk/iga yang lembut berlemak dan lebih beraroma, {$grilled}", $steak()],
            ['Steak Wagyu & Import', 'Tenderloin Wagyu', 214, "Potongan daging sapi wagyu bagian has dalam yang memiliki tekstur lembut dan berlemak, {$grilled}", $steak()],
            ['Steak Wagyu & Import', 'Sirloin Import', 122, "Potongan daging sapi import bagian has luar yang memiliki tekstur juicy serta lemak yang menempel pada bagian daging, {$grilled}", $steak()],
            ['Steak Wagyu & Import', 'Tenderloin Import', 133, "Potongan daging sapi import bagian has dalam yang memiliki tekstur lembut dan sedikit lemak, {$grilled}", $steak()],
            ['Steak Meltique', 'Sirloin Meltique', 91, "Potongan daging sapi meltique dari bagian has luar, yang memiliki lemak menempel pada bagian dagingnya, {$grilled}", $steak([$size(23)])],
            ['Steak Meltique', 'Obonk Special Cut', 80, "Potongan daging sapi meltique khas Obonk yang memiliki tekstur empuk seperti tenderloin, {$grilled}", $steak([$size(18)])],
            ['Steak Meltique', 'Picanha Meltique', 68, "Potongan daging sapi meltique bagian rump cap yang sangat populer di Brazil, bentuknya seperti sirloin, {$grilled}", $steak([$size(12)])],
            ['Steak Meltique', 'Rib Eye Meltique', 112, "Potongan daging sapi meltique dari bagian rusuk/iga yang lembut berlemak dan lebih beraroma, {$grilled}", $steak()],
            ['Steak Lokal', 'Rib Lokal', 91, 'Potongan daging sapi lokal bertulang yang dibakar dengan saus barbeque spesial.', []],
            ['Steak Lokal', 'Tenderloin Lokal', 68, "Potongan daging has dalam yang biasa disebut tenderloin lokal, {$grilled}", $steak()],
            ['Steak Lokal', 'Chicken Breast', 51, 'Potongan daging ayam tidak bertulang pada bagian dada, dibakar dengan saus spesial pilihan.', [$sauce()]],
            ['Steak Lokal', 'Chicken Leg', 51, 'Potongan daging ayam tidak bertulang pada bagian paha, dibakar dengan saus spesial pilihan.', [$sauce()]],
            ['Steak Lokal', 'Mix Grill', 80, "Kombinasi beef steak dan chicken steak, {$grilled}", $steak()],
            ['Fish', 'Salmon', 98, 'Potongan daging ikan yang memiliki banyak protein berkualitas tinggi, dibakar dengan pilihan saus spesial.', [$sauce()]],
            ['Steak Goreng / Crispy', 'Big Beef Crispy', 45, null, []],
            ['Steak Goreng / Crispy', 'Big Chicken Crispy', 34, null, []],
            ['Steak Goreng / Crispy', 'Mixed Crispy', 41, null, []],
            ['Steak Goreng / Crispy', 'Chicken Cheese', 39, null, []],
            ['Steak Goreng / Crispy', 'Chicken Cordon Bleu', 43, null, []],
            ['Steak Goreng / Crispy', 'Beef Cordon Bleu', 51, null, []],
            ['Menu Nasi', 'Nasi Sapi Mongol', 45, 'Nasi mentega dengan potongan daging seikoro empuk dimasak dengan saus barbeque spesial.', []],
            ['Menu Nasi', 'Nasi Portugis', 45, 'Nasi mentega dengan potongan daging shortplate lembut dimasak dengan saus barbeque spesial.', []],
            ['Menu Nasi', 'Nasi Cream Sapi Spesial', 45, 'Nasi mentega dengan potongan daging shortplate lembut dimasak dengan cream cheese yang gurih.', []],
            ['Menu Nasi', 'Nasi Stroganof', 45, 'Nasi mentega dengan potongan daging sapi creamy khas Rusia disajikan dengan jamur dan paprika.', []],
            ['Menu Nasi', 'Nasi Ribs', 45, 'Nasi mentega dengan potongan iga sapi bersaus barbeque spesial disajikan dengan kol, wortel dan japanese mayo yang segar.', []],
            ['Menu Nasi', 'Nasi Kari Katsu', 45, 'Nasi kari ala Jepang dengan katsu ayam yang renyah.', []],
            ['Snack & Menu Tambahan', 'French Fries', 22, null, []],
            ['Snack & Menu Tambahan', 'Chicken Strips', 24, null, []],
            ['Snack & Menu Tambahan', 'Chicken Wings', 28, null, []],
            ['Snack & Menu Tambahan', 'Sweet Corn', 18, null, []],
            ['Snack & Menu Tambahan', 'Mix Veggie', 18, null, []],
            ['Snack & Menu Tambahan', 'Kentang Lokal', 22, null, []],
            ['Snack & Menu Tambahan', 'Mashed Potato', 22, null, []],
            ['Snack & Menu Tambahan', 'Sauce', 6, null, [$sauce()]],
            ['Snack & Menu Tambahan', 'Brown Sauce', 7, null, []],
            ['Snack & Menu Tambahan', 'Nasi', 6, null, []],
            ['Shake & Float', 'Milk Shake Special', 26, null, [$option('Rasa', ['Vanilla', 'Chocolate', 'Strawberry'])]],
            ['Shake & Float', 'Milk Shake', 20, null, [$option('Rasa', ['Vanilla', 'Chocolate', 'Strawberry'])]],
            ['Shake & Float', 'Avocado Float', 26, null, []],
            ['Shake & Float', 'Cappuccino Float', 20, null, []],
            ['Juice', 'Jus Jeruk', 20, null, []],
            ['Juice', 'Jus Jambu', 20, null, []],
            ['Juice', 'Jus Alpukat', 20, null, []],
            ['Juice', 'Jus Melon', 20, null, []],
            ['Juice', 'Jus Mangga', 20, null, []],
            ['Juice', 'Jus Strawberry', 20, null, []],
            ['Juice', 'Jus Sirsak', 20, null, []],
            ['Juice', 'Jus Durian', 26, null, []],
            ['Lain-lain', 'Squash', 20, null, [$option('Rasa', ['Lime', 'Orange'])]],
            ['Lain-lain', 'Soda Gembira', 20, null, []],
            ['Lain-lain', 'Jeruk', 14, null, [$hotIced()]],
            ['Lain-lain', 'Hot Chocolate', 14, null, [$hotIced()]],
            ['Lain-lain', 'Lime Tea', 14, null, [$hotIced()]],
            ['Lain-lain', 'Teh', 6, null, [$hotIced()]],
            ['Lain-lain', 'Air Mineral', 6, null, []],
        ];

        return array_map(fn ($r) => [
            'category' => $r[0], 'name' => $r[1], 'shown' => $r[2] * 1000, 'description' => $r[3], 'options' => $r[4],
        ], $rows);
    }
}
