<?php
declare(strict_types=1);

/**
 * bootstrap.php - the first file every page includes:
 *     require_once __DIR__ . '/includes/bootstrap.php';
 * It loads settings, the class autoloader, safe error handling,
 * hardened sessions and basic security headers.
 */

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/includes/helpers.php';

// Load classes/Name.php automatically when a class is first used.
spl_autoload_register(static function (string $class): void {
    $file = BASE_PATH . '/classes/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

date_default_timezone_set((string) config('timezone', 'UTC'));
mb_internal_encoding('UTF-8');

// Errors: always logged, only shown on screen while debugging.
error_reporting(E_ALL);
ini_set('display_errors', config('debug') ? '1' : '0');
ini_set('log_errors', '1');

// Sessions: cookie only, HttpOnly, SameSite, and Secure when running on HTTPS.
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('docvault_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => rtrim((string) config('base_url', ''), '/') . '/',
    'secure'   => is_https(),
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (session_status() === PHP_SESSION_NONE) {
    $sessionDriver = strtolower(trim((string) env_value('SESSION_DRIVER', 'file')));
    if ($sessionDriver === 'database') {
        $defaultLifetime = (int) ini_get('session.gc_maxlifetime');
        if ($defaultLifetime < 60) {
            $defaultLifetime = 1440;
        }
        $sessionLifetime = env_int('SESSION_LIFETIME', $defaultLifetime, 60);
        ini_set('session.gc_maxlifetime', (string) $sessionLifetime);
        session_set_save_handler(new DbSessionHandler(Database::connection(), $sessionLifetime), true);
    }
    session_start();
}

// Basic security headers.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
if (is_https() && !config('debug')) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
