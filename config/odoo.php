<?php

return [
    // "fake" keeps everything in memory (local development and tests).
    // "json2" talks to Odoo 19+ over the JSON-2 API (staging and production run Odoo 20).
    // "jsonrpc" is the legacy API for Odoo 18 and older; Odoo removes it in version 22.
    'driver' => env('ODOO_DRIVER', 'fake'),

    'url' => env('ODOO_URL'),
    'database' => env('ODOO_DATABASE'),
    'username' => env('ODOO_USERNAME'), // jsonrpc only
    // API key of a dedicated integration (bot) user, never a person's password. Odoo 20 keys
    // expire after at most three months, so rotation is part of operations.
    'api_key' => env('ODOO_API_KEY'),
    'timeout' => (int) env('ODOO_TIMEOUT', 20),

    // API key of an Odoo administrator, only for the one-off master data import (php artisan odoo:impor-data-induk).
    // Make it for one day, keep it in the local .env only, and revoke it in Odoo after the import. The app never uses it.
    'admin_api_key' => env('ODOO_ADMIN_API_KEY'),

    // Field used to find a document we already created, so a retried job never duplicates it.
    // "origin" exists on stock.scrap and purchase.order in standard Odoo; switch to a custom
    // field (e.g. x_app_ref) once the resto_bridge module or Studio field exists.
    'ref_field' => env('ODOO_REF_FIELD', 'origin'),
    'ref_prefix' => 'APP:',

    // Waste above this value (IDR) is held for back office approval before it reaches Odoo.
    'waste_approval_threshold' => (int) env('WASTE_APPROVAL_THRESHOLD', 250000),

    // Waste above this value (IDR) needs a photo; it is attached to the scrap in Odoo.
    'waste_photo_threshold' => (int) env('WASTE_PHOTO_THRESHOLD', 100000),

    // A counted item differing more than this (percent of Odoo stock) is flagged for back office.
    'count_flag_percent' => (float) env('COUNT_FLAG_PERCENT', 5),
];
