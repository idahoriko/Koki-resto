<?php

// The cashier address of one outlet never shows the tables of another tenant, even with the same Odoo table ids.

it('shows only the tables of the outlet behind the address', function () {
    $a = makeTenant('Obonk');
    $b = makeTenant('Resto Lain');
    $a['outlet']->forceFill(['pos_screen_token' => str_repeat('a', 40)])->save();
    makeDiningTable($a, ['number' => 1, 'odoo_table_id' => 7]);
    $tableB = makeDiningTable($b, ['number' => 9, 'odoo_table_id' => 7]);
    makeGuestOrder($b, $tableB, [['item_id' => makeMenuItem($b, ['options' => []])->id, 'qty' => 1]]);

    $this->getJson('/kasir/'.str_repeat('a', 40).'/meja')->assertOk()->assertExactJson(['tables' => []]);
});
