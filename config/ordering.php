<?php

// Guests ordering from the QR on their table (POS phase P2).
return [
    // When an outlet has a location, an order is taken only from a phone within this distance of it (meters).
    // Back office can choose another radius per outlet (outlets.order_radius_m).
    'radius_m' => (int) env('ORDER_RADIUS_M', 150),

    // A phone's reading is a circle; up to this much of its uncertainty counts in the guest's favour (meters).
    'accuracy_credit_m' => (int) env('ORDER_ACCURACY_CREDIT_M', 100),

    // Readings less precise than this (a laptop placed by its internet address) are refused (meters).
    'max_accuracy_m' => (int) env('ORDER_MAX_ACCURACY_M', 1000),

    // Dishes marked out at the kitchen or bar go on the table's bill in Odoo POS after this many seconds, so a wrong
    // tap can still be put back on the screen first.
    'bill_delay_seconds' => (int) env('ORDER_BILL_DELAY_SECONDS', 120),

    // Category photos on the guest menu (e-menu layout), kept by back office. Served by the app (/foto-menu), so the
    // disk stays private; the browser shrinks a photo before upload and the server refuses files above this size.
    'menu_photo_disk' => env('MENU_PHOTO_DISK', 'local'),
    'menu_photo_max_kb' => 4096,
];
