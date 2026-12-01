<?php

// The table service report counts one tenant's orders only, and an outlet id from the browser cannot reach another
// tenant's outlet.

it('does not count another tenant\'s orders, even by outlet id', function () {
    $a = makeTenant('Obonk');
    $b = makeTenant('Resto Lain');
    makeGuestOrder($b, makeDiningTable($b), [['item_id' => makeMenuItem($b, ['options' => []])->id, 'qty' => 1]]);

    $this->actingAs($a['user'])->get('/layanan')->assertOk()
        ->assertInertia(fn ($page) => $page->where('report.orders.placed', 0)->has('report.list', 0)->has('outlets', 1));
    $this->actingAs($a['user'])->get("/layanan?outlet={$b['outlet']->id}")
        ->assertInertia(fn ($page) => $page->where('outlet', null)->where('report.orders.placed', 0));
    $this->actingAs($b['user'])->get('/layanan')
        ->assertInertia(fn ($page) => $page->where('report.orders.placed', 1));
});
