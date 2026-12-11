<?php

return [
    'offline_enabled' => env('POS_OFFLINE_ENABLED', false),
    'max_catalog_age_minutes' => max(0, (int) env('POS_OFFLINE_MAX_CATALOG_AGE_MINUTES', 0)),
    'max_offline_authorization_minutes' => min(1440, max(1, (int) env('POS_OFFLINE_AUTHORIZATION_MINUTES', 480))),
];
