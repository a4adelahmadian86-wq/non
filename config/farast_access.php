<?php

$productionDefault = env('APP_ENV', 'production') === 'production';

return [
    // Temporary launch guard: only the configured main administrator may hold
    // an authenticated web session until the owner explicitly opens access.
    'single_admin_mode' => filter_var(
        env('FARAST_SINGLE_ADMIN_MODE', $productionDefault),
        FILTER_VALIDATE_BOOLEAN,
    ),

    // Reuse the existing bootstrap administrator identity; never hard-code a
    // personal phone number in source control.
    'main_admin_mobile' => preg_replace('/\\D+/', '', (string) env('ADMIN_MOBILE', '')),
];
