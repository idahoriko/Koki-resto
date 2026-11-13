<?php

// Odoo 12 that Obonk uses today. Read-only source for moving master data to Odoo 20 (F0).
// Odoo 12 has no API keys: use a dedicated read-only user and its password, never admin.
return [
    'url' => env('ODOO12_URL'),
    'database' => env('ODOO12_DATABASE'),
    'username' => env('ODOO12_USERNAME'),
    'password' => env('ODOO12_PASSWORD'),
    'timeout' => (int) env('ODOO12_TIMEOUT', 60),
];
