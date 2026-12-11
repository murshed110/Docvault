<?php
declare(strict_types=1);

/**
 * Handle Google OAuth 2.0 callback:
 * - Handle cancelled/error responses safely
 * - Validate and consume CSRF state & OIDC nonce
 * - Exchange authorization code for ID token server-side
 * - Cryptographically verify RS256 signature, issuer, audience, expiry, nonce, and verified email
 * - Link existing account or create a new user, regenerate session, and redirect to dashboard
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_guest();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Method not allowed');
}

if (!GoogleOAuth::isConfigured()) {
    flash('warning', 'Google Sign-In is not configured yet.');
    redirect('login.php');
}

// 1. Handle cancelled or errored OAuth consent cleanly
$oauthError = is_string($_GET['error'] ?? null) ? trim($_GET['error']) : '';
if ($oauthError !== '') {
    // Always consume any pending state so it cannot be reused
    GoogleOAuth::validateAndConsumeState(null);

    if ($oauthError === 'access_denied') {
        flash('info', 'Google sign-in was cancelled.');
    } else {
        flash('danger', 'Google sign-in could not be completed. Please try again.');
    }
    redirect('login.php');
}

// 2. Validate CSRF state (constant-time, single-use, 10-minute TTL)
$returnedState = is_string($_GET['state'] ?? null) ? $_GET['state'] : null;
$stateCheck = GoogleOAuth::validateAndConsumeState($returnedState);
if (!$stateCheck['ok']) {
    flash('danger', 'Your Google sign-in session expired or was invalid. Please try again.');
    redirect('login.php');
}

// 3. Validate authorization code presence
$code = is_string($_GET['code'] ?? null) ? trim($_GET['code']) : '';
if ($code === '') {
    flash('danger', 'Invalid response from Google. Please try again.');
    redirect('login.php');
}

// 4. Exchange code for ID token and verify cryptographically
try {
    $idToken = GoogleOAuth::exchangeCodeForIdToken($code);
    $identity = GoogleOAuth::verifyIdToken($idToken, $stateCheck['nonce']);
} catch (Throwable $e) {
    error_log('DocVault Google OAuth verification error: ' . $e->getMessage());
    flash('danger', 'Could not verify your Google sign-in. Please try again.');
    redirect('login.php');
}

// 5. Authenticate, safely link existing account, or create a new account
$loginResult = Auth::loginWithGoogle(
    $identity['google_id'],
    $identity['email'],
    $identity['name']
);

if (!$loginResult['ok']) {
    flash('danger', $loginResult['error'] ?? 'Could not sign in with Google.');
    redirect('login.php');
}

$rawIntended = isset($_SESSION['intended_url']) && is_string($_SESSION['intended_url'])
    ? $_SESSION['intended_url']
    : null;
unset($_SESSION['intended_url']);

$target = sanitize_intended_url($rawIntended) ?? app_home_path();
$userName = Auth::user()['name'] ?? '';

if ($loginResult['created']) {
    flash('success', 'Welcome to ' . config('name') . ($userName !== '' ? ', ' . $userName : '') . '! Your account is ready.');
} elseif ($loginResult['linked']) {
    flash('success', 'Google account linked. Welcome back' . ($userName !== '' ? ', ' . $userName : '') . '!');
} else {
    flash('success', 'Welcome back' . ($userName !== '' ? ', ' . $userName : '') . '!');
}

redirect($target);
