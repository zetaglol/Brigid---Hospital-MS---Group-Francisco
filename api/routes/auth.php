<?php

/**
 * Accounts: login, logout, current user (FR-01).
 * Owner: Ezekiel
 */

// POST /api/v1/auth/login  {"email": "...", "password": "..."}
$router->post('/auth/login', function (Request $req) {
    $req->require(['email', 'password']);
    $user = Auth::login((string) $req->input('email'), (string) $req->input('password'));
    return ['user' => $user];
}, public: true);

// POST /api/v1/auth/logout -- public so it still works even when rate limited
$router->post('/auth/logout', function (Request $req) {
    Auth::logout();
    return ['logged_out' => true];
}, public: true);

// GET /api/v1/auth/me
$router->get('/auth/me', fn (Request $req) => ['user' => $req->user]);
