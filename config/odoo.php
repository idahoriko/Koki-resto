<?php

return [
    // "fake" keeps everything in memory (local development and tests). "jsonrpc" talks to a real Odoo.
    'driver' => env('ODOO_DRIVER', 'fake'),

    'url' => env('ODOO_URL'),
    'database' => env('ODOO_DATABASE'),
    'username' => env('ODOO_USERNAME'),
    // Use an API key for a dedicated integration user, never a person's password.
    'api_key' => env('ODOO_API_KEY'),
    'timeout' => (int) env('ODOO_TIMEOUT', 20),

    // Field used to find a document we already created, so a retried job never duplicates it.
    // "origin" exists on stock.scrap and purchase.order in standard Odoo; switch to a custom
    // field (e.g. x_app_ref) once the resto_bridge module or Studio field exists.
    'ref_field' => env('ODOO_REF_FIELD', 'origin'),
    'ref_prefix' => 'APP:',

    // Waste above this value (IDR) is held for back office approval before it reaches Odoo.
    'waste_approval_threshold' => (int) env('WASTE_APPROVAL_THRESHOLD', 250000),
];
