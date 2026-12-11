<?php
declare(strict_types=1);

/** Initiate Google OAuth 2.0 Authorization Code Flow with CSRF state and OIDC nonce. */
require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_guest();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit('Method not allowed');
}

if (!GoogleOAuth::isConfigured()) {
    flash('warning', 'Google Sign-In is not configured yet. Please sign in with your email and password.');
    redirect('login.php');
}

try {
    $authUrl = GoogleOAuth::startAuthorizationUrl();
} catch (Throwable $e) {
    error_log('DocVault Google OAuth start failed: ' . $e->getMessage());
    flash('danger', 'Could not start Google Sign-In. Please try again.');
    redirect('login.php');
}

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Location: ' . $authUrl, true, 302);
exit;
