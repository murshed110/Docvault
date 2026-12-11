<?php
declare(strict_types=1);

/**
 * Scheduled CLI job: generates 30-day, 7-day, 1-day, and expired document notifications.
 *
 * Run manually in XAMPP:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\DocVault\scripts\generate_expiry_notifications.php
 *
 * Schedule daily via Windows Task Scheduler (see README.md).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be executed from the command line.');
}

define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/includes/helpers.php';
require_once BASE_PATH . '/classes/Database.php';
require_once BASE_PATH . '/classes/Notification.php';

date_default_timezone_set((string) config('timezone', 'UTC'));
mb_internal_encoding('UTF-8');

try {
    $summary = Notification::generateExpiryNotifications();
    echo sprintf(
        "[%s] Expiry notifications processed — scanned: %d, created: %d, skipped (existing): %d\n",
        date('Y-m-d H:i:s'),
        $summary['scanned'],
        $summary['created'],
        $summary['skipped']
    );
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
