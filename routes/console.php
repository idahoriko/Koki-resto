<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Deliveries each outlet is waiting for. Needs the scheduler (cron: php artisan schedule:run every minute).
Schedule::command('odoo:sinkron-penerimaan')->everyFiveMinutes()->withoutOverlapping();

// Suppliers purchasing can choose when approving a request; they change rarely.
Schedule::command('odoo:sinkron-supplier')->hourly()->withoutOverlapping();

// Products, units and costs per outlet company for the staff screens.
Schedule::command('odoo:sinkron-produk')->hourly()->withoutOverlapping();

// Menu, prices and tables of each outlet's restaurant cashier, for the QR menu on the tables.
Schedule::command('odoo:sinkron-menu')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('odoo:cek-tagihan')->everyFifteenMinutes()->withoutOverlapping();
