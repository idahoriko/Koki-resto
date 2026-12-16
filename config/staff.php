<?php

return [
    // Minutes a pairing code stays valid after back office creates it.
    'pairing_minutes' => (int) env('STAFF_PAIRING_MINUTES', 15),

    // Idle minutes before a staff member must enter the PIN again.
    'idle_minutes' => [
        'phone' => (int) env('STAFF_IDLE_MINUTES_PHONE', 720),
        'tablet' => (int) env('STAFF_IDLE_MINUTES_TABLET', 3),
        // The service station and the kitchen and bar screens stay open through a shift.
        'station' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
        'kitchen' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
        'bar' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
        'barista' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
        'pastry' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
        'cashier' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
        'pass' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
        'printer' => (int) env('STAFF_IDLE_MINUTES_STATION', 720),
    ],

    // Wrong PIN attempts allowed per staff member per device before a one-minute lock.
    'pin_attempts' => 5,

    'device_cookie' => 'koki_device',

    // How long the staff pass from a PIN sign-in stays good for inputs kept on the device without signal
    // (App\Staff\StaffPass). An input older than this cannot be sent and shows as failed on the device.
    'pass_hours' => (int) env('STAFF_PASS_HOURS', 72),

    // Delivery note and waste photos. Stored privately, then attached to the Odoo document by the push job.
    'photo_disk' => env('STAFF_PHOTO_DISK', 'local'),
    'photo_max_kb' => 8192,

    'waste_reasons' => [
        'Salah masak',
        'Kematangan dikembalikan',
        'Basi / busuk',
        'Kedaluwarsa',
        'Jatuh / tumpah',
        'Sisa prep',
    ],
];
