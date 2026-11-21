<?php

return [
    // Minutes a pairing code stays valid after back office creates it.
    'pairing_minutes' => (int) env('STAFF_PAIRING_MINUTES', 15),

    // Idle minutes before a staff member must enter the PIN again.
    'idle_minutes' => [
        'phone' => (int) env('STAFF_IDLE_MINUTES_PHONE', 720),
        'tablet' => (int) env('STAFF_IDLE_MINUTES_TABLET', 3),
    ],

    // Wrong PIN attempts allowed per staff member per device before a one-minute lock.
    'pin_attempts' => 5,

    'device_cookie' => 'koki_device',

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
