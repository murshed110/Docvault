<?php
declare(strict_types=1);

/** Administrator-only secure backup archive download endpoint. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_admin();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit('Method not allowed');
}

$filename = is_string($_GET['file'] ?? null) ? trim($_GET['file']) : '';
$fullPath = BackupManager::resolveBackupPath($filename);
if ($fullPath === null) {
    http_response_code(404);
    exit('Backup file not found.');
}

$fileSize = @filesize($fullPath);
if ($fileSize === false) {
    http_response_code(404);
    exit('Backup file not found.');
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . $fileSize);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

if ($method === 'GET') {
    readfile($fullPath);
}
exit;
