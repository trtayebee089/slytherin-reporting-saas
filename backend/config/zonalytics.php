<?php

return [
    'auth' => [
        // Sanctum token lifetime in minutes (LoginRequest.remember = true / false)
        'token_ttl_remember' => (int) env('AUTH_TOKEN_TTL_REMEMBER', 60 * 24 * 7),
        'token_ttl_session' => (int) env('AUTH_TOKEN_TTL_SESSION', 60 * 12),
    ],

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    'password_reset_url' => env('PASSWORD_RESET_URL', 'http://localhost:3000/reset-password'),

    'reporting' => [
        // Fallback TACoS ceiling when a client has no monthly goal (fraction)
        'tacos_ceiling' => (float) env('REPORTING_TACOS_CEILING', 0.165),
        'margin_target' => 0.22,
        // Inventory planning
        'velocity_days' => 30,
        'lead_time_days' => 30,
        'target_cover_days' => 60,
        'restock_case_pack' => 12,
        // Launch curves
        'launch_curve_days' => 120,
        'recent_launch_days' => 200,
        // Forecast
        'forecast_horizon_days' => 90,
        'forecast_history_days' => 90,
        // Ad budget scenario inputs (documented assumptions, not fitted per client yet)
        'ad_sales_elasticity' => 0.58,
        'organic_halo' => 0.22,
        // Days of lag after which marketplace data counts as stale / outdated
        'stale_after_days' => 1,
        'outdated_after_days' => 3,
    ],

    'demo' => [
        'enabled' => (bool) env('SEED_DEMO_DATA', false),
    ],
];
