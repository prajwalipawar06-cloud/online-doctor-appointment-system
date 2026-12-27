<?php
/**
 * Application bootstrap: autoloading, error handling, session, base path.
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('MediBook needs PHP 8.1 or newer. Current version: ' . PHP_VERSION);
}

require_once dirname(__DIR__) . '/config.php';

mb_internal_encoding('UTF-8');
date_default_timezone_set(APP_TIMEZONE);
setlocale(LC_TIME, 'C');

/* ------------------------------------------------------------- Autoloader */
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, 4));
    $file     = APP_PATH . DIRECTORY_SEPARATOR . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once APP_PATH . '/helpers.php';

/* ----------------------------------------------------------- Error output */
error_reporting(E_ALL);
ini_set('display_errors', DEV_MODE ? '1' : '0');
ini_set('log_errors', '1');

/* ------------------------------------------------------------- Base path  */
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$basePath   = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
define('BASE_PATH', $basePath === '/' ? '' : $basePath);

/* ---------------------------------------------------------------- Session */
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_PATH === '' ? '/' : BASE_PATH,
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
} elseif (PHP_SAPI === 'cli' && session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_start();
}

require_once APP_PATH . '/Schema.php';
require_once APP_PATH . '/Auth.php';
require_once APP_PATH . '/Repo.php';
require_once APP_PATH . '/Router.php';
