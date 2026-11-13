<?php

it('refuses to run against the in-memory fake Odoo', function () {
    config(['odoo.driver' => 'fake']);

    $this->artisan('odoo:uji-f0', ['--yakin' => true])
        ->expectsOutputToContain('ODOO_DRIVER masih "fake"')
        ->assertFailed();
});
