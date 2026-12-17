<?php

// Page components live in resources/js/pages (lower case, see resources/js/app.ts). Inertia's default js/Pages is
// only found on a case-insensitive disk (macOS), so every assertInertia(...->component(...)) failed on Linux (CI).
// The package's other options are merged in (one level deep), so `testing` is given whole.
return [

    'page_paths' => [
        resource_path('js/pages'),
    ],

    'testing' => [
        'ensure_pages_exist' => true,
        'page_paths' => [
            resource_path('js/pages'),
        ],
        'page_extensions' => ['js', 'jsx', 'svelte', 'ts', 'tsx', 'vue'],
    ],

];
