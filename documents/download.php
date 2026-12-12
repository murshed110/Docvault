<?php
declare(strict_types=1);

/** Secure authenticated document download endpoint. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_auth();

$userId = Auth::id();
if ($userId === null) {
    redirect('login.php');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit('Method not allowed');
}

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false) {
    http_response_code(404);
    exit('Document not found.');
}

$result = Document::prepareDownload($userId, $id);
if (!$result['ok'] || $result['document'] === null) {
    http_response_code(404);
    exit('Document not found.');
}

$doc = $result['document'];
$fileData = $result['file_data'] ?? null;
$fullPath = $result['full_path'];

if (is_string($fileData)) {
    $fileSize = strlen($fileData);
} elseif (is_string($fullPath)) {
    $fileSize = @filesize($fullPath);
    if ($fileSize === false) {
        http_response_code(404);
        exit('Document not found.');
    }
} else {
    http_response_code(404);
    exit('Document not found.');
}

$downloadName = Document::safeDownloadFilename(
    (string) $doc['original_filename'],
    (string) $doc['stored_filename']
);
$asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $downloadName);
$asciiFallback = str_replace(['"', '\\'], '_', (string) $asciiFallback);
if ($asciiFallback === '') {
    $asciiFallback = basename((string) $doc['stored_filename']);
}

$allowedMimes = array_values(array_unique(Document::allowedTypes()));
$mime = (string) $doc['file_type'];
if (!in_array($mime, $allowedMimes, true)) {
    $mime = 'application/octet-stream';
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('Content-Length: ' . $fileSize);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

if ($method === 'GET') {
    if (is_string($fileData)) {
        echo $fileData;
    } elseif (is_string($fullPath)) {
        readfile($fullPath);
    }
}
exit;
