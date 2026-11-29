<?php
// All /api/v1/... requests land here (see .htaccess)

define('BRIGID_ROOT', dirname(__DIR__));

require __DIR__ . '/lib/env.php';
require __DIR__ . '/lib/response.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/request.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/ratelimit.php';
require __DIR__ . '/lib/router.php';
require __DIR__ . '/lib/paypal.php';
require __DIR__ . '/lib/gcal.php';

Env::load(BRIGID_ROOT . '/.env');
date_default_timezone_set(Env::get('APP_TIMEZONE', 'Asia/Manila'));

// PHP warnings break the json so we turn them into errors and send them as json
ini_set('display_errors', '0');
set_exception_handler(['Response', 'handleException']);
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

Auth::resumeSession();

$router = new Router();
foreach (glob(__DIR__ . '/routes/*.php') as $file) {
    require $file;
}

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
