<?php
declare(strict_types=1);

/** auth.php - route protection guards and safe intended-URL sanitization. */

function app_home_path(): string
{
    return is_file(BASE_PATH . '/dashboard.php') ? 'dashboard.php' : 'index.php';
}

function decode_url_safely(string $value): string
{
    $decoded = $value;
    for ($i = 0; $i < 4; $i++) {
        $next = rawurldecode($decoded);
        if ($next === $decoded) {
            break;
        }
        $decoded = $next;
    }
    return $decoded;
}

function sanitize_intended_url(?string $rawUrl): ?string
{
    if ($rawUrl === null) {
        return null;
    }

    $candidate = trim($rawUrl);
    if ($candidate === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $candidate) === 1) {
        return null;
    }

    if (str_starts_with($candidate, '//')) {
        return null;
    }

    $parts = parse_url($candidate);
    if ($parts === false) {
        return null;
    }

    if (isset($parts['scheme']) || isset($parts['host']) || isset($parts['user'])
        || isset($parts['pass']) || isset($parts['port'])) {
        return null;
    }

    $rawPath = $parts['path'] ?? '';
    $rawQuery = $parts['query'] ?? '';

    $decodedPath = decode_url_safely($rawPath);
    if ($decodedPath === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $decodedPath) === 1
        || str_contains($decodedPath, '//') || str_contains($decodedPath, '..')) {
        return null;
    }

    if ($rawQuery !== '') {
        $decodedQuery = decode_url_safely($rawQuery);
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $decodedQuery) === 1
            || str_contains($decodedQuery, '..')) {
            return null;
        }
    }

    $baseUrl = rtrim((string) config('base_url', ''), '/');

    if (str_starts_with($decodedPath, '/')) {
        if ($baseUrl !== '') {
            if (strcasecmp($decodedPath, $baseUrl) === 0) {
                $relativePath = 'index.php';
            } elseif (stripos($decodedPath, $baseUrl . '/') === 0) {
                $relativePath = substr($decodedPath, strlen($baseUrl) + 1);
            } else {
                return null;
            }
        } else {
            $relativePath = ltrim($decodedPath, '/');
        }
    } else {
        $relativePath = $decodedPath;
    }

    $relativePath = ltrim($relativePath, '/');
    if ($relativePath === '') {
        $relativePath = 'index.php';
    }

    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $relativePath) === 1
        || preg_match('#^[A-Za-z0-9_./-]+$#', $relativePath) !== 1
        || str_contains($relativePath, '..') || str_contains($relativePath, '//')) {
        return null;
    }

    if (preg_match('#^(login\.php|register\.php|logout\.php|google_login\.php|google_callback\.php)$#i', $relativePath) === 1) {
        return null;
    }

    return $rawQuery !== '' ? $relativePath . '?' . $rawQuery : $relativePath;
}

function require_auth(): void
{
    if (Auth::check()) {
        return;
    }

    $safeIntended = sanitize_intended_url($_SERVER['REQUEST_URI'] ?? null);
    if ($safeIntended !== null) {
        $_SESSION['intended_url'] = $safeIntended;
    } else {
        unset($_SESSION['intended_url']);
    }

    flash('warning', 'Please sign in to continue.');
    redirect('login.php');
}

function require_guest(): void
{
    if (Auth::check()) {
        redirect(app_home_path());
    }
}

function require_admin(): void
{
    require_auth();

    if (!Auth::isAdmin()) {
        flash('danger', 'You do not have permission to access that page.');
        redirect(app_home_path());
    }
}
