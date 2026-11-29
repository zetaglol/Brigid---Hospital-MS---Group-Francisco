<?php

/**
 * GET /api/v1/health -- checks if BRIGID runs and the db connects
 * Public so everyone can check their setup. No secrets shown here
 * Owner: Ezekiel
 */

$router->get('/health', function (Request $req) {
    DB::one('SELECT 1 AS ok');
    return [
        'status' => 'ok',
        'database' => 'connected',
        'env_file' => is_file(BRIGID_ROOT . '/.env') ? 'found' : 'missing: copy .env.example to .env',
        'google_calendar' => Env::has('GOOGLE_REFRESH_TOKEN') ? 'configured' : 'not configured yet',
        'paypal' => Env::has('PAYPAL_CLIENT_SECRET') ? 'configured' : 'not configured yet',
        'server_time' => date('c'),
    ];
}, public: true);
