<?php
declare(strict_types=1);

/** Small helper functions used on every page. */

/**
 * Read an environment variable across $_ENV, $_SERVER, and getenv().
 * Preserves an explicitly empty string (''); returns $default only when unset.
 */
function env_value(string $key, ?string $default = null): ?string
{
    if (array_key_exists($key, $_ENV) && $_ENV[$key] !== null && $_ENV[$key] !== false) {
        return (string) $_ENV[$key];
    }
    if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== null && $_SERVER[$key] !== false) {
        return (string) $_SERVER[$key];
    }
    $value = getenv($key);
    if ($value !== false) {
        return (string) $value;
    }
    return $default;
}

/** Parse a boolean environment variable safely. */
function env_bool(string $key, bool $default = false): bool
{
    $raw = env_value($key);
    if ($raw === null) {
        return $default;
    }

    $normalized = strtolower(trim($raw));
    if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
        return false;
    }
    return $default;
}

/** Parse an integer environment variable with an optional minimum bound. */
function env_int(string $key, int $default, ?int $min = null): int
{
    $raw = env_value($key);
    if ($raw === null) {
        return $default;
    }

    $parsed = filter_var(trim($raw), FILTER_VALIDATE_INT);
    if ($parsed === false) {
        return $default;
    }

    $value = (int) $parsed;
    if ($min !== null && $value < $min) {
        return $default;
    }
    return $value;
}

/**
 * Resolve active document storage driver:
 * - 'local' (default for XAMPP: private filesystem outside webroot)
 * - 'database' (opt-in for stateless serverless environments like Vercel + TiDB Cloud)
 *
 * Uses DOCVAULT_STORAGE_DRIVER (preferred; avoids colliding with Buildah's STORAGE_DRIVER
 * during container builds on Vercel), falling back to STORAGE_DRIVER for local overrides.
 */
function storage_driver(): string
{
    $raw = env_value('DOCVAULT_STORAGE_DRIVER');
    if ($raw === null || trim($raw) === '') {
        $raw = env_value('STORAGE_DRIVER', 'local');
    }
    $driver = strtolower(trim((string) $raw));
    return $driver === 'database' ? 'database' : 'local';
}

/**
 * Load application settings from config/app.php when present (local XAMPP),
 * or fall back to production environment variables when config/app.php is absent.
 *
 * @return array<string, mixed>
 */
function load_app_config(?string $configFile = null): array
{
    $file = $configFile ?? (BASE_PATH . '/config/app.php');
    if (is_file($file)) {
        $loaded = require $file;
        if (!is_array($loaded)) {
            throw new RuntimeException('Invalid configuration format in config/app.php.');
        }
        return $loaded;
    }

    $defaultTempRoot = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'docvault_storage';

    return [
        'name'                => env_value('APP_NAME', 'DocVault') ?: 'DocVault',
        'base_url'            => rtrim((string) env_value('APP_BASE_URL', ''), '/'),
        'debug'               => env_bool('APP_DEBUG', false),
        'timezone'            => env_value('APP_TIMEZONE', 'UTC') ?: 'UTC',
        'min_php'             => '8.0.0',
        'storage_path'        => env_value('STORAGE_PATH', $defaultTempRoot . DIRECTORY_SEPARATOR . 'uploads')
                                 ?: ($defaultTempRoot . DIRECTORY_SEPARATOR . 'uploads'),
        'backup_path'         => env_value('BACKUP_PATH', $defaultTempRoot . DIRECTORY_SEPARATOR . 'backups')
                                 ?: ($defaultTempRoot . DIRECTORY_SEPARATOR . 'backups'),
        'max_upload_bytes'    => env_int('MAX_UPLOAD_BYTES', 5 * 1024 * 1024, 1024),
        'allowed_types'       => [
            'pdf'  => 'application/pdf',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ],
        'per_page'            => env_int('PER_PAGE', 10, 1),
        'max_failed_logins'   => env_int('MAX_FAILED_LOGINS', 5, 1),
        'lockout_minutes'     => env_int('LOCKOUT_MINUTES', 15, 1),
        'expiry_warning_days' => env_int('EXPIRY_WARNING_DAYS', 30, 1),
    ];
}

/** Read a setting from config/app.php (or env fallback). Nested keys use dots: config('allowed_types.pdf'). */
function config(string $key, mixed $default = null): mixed
{
    static $settings = null;
    $settings ??= load_app_config();

    $value = $settings;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

/** Escape text before printing it in HTML (protects against XSS). */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Build a URL inside the app: url('dashboard.php') -> /docvault/dashboard.php */
function url(string $path = ''): string
{
    return rtrim((string) config('base_url', ''), '/') . '/' . ltrim($path, '/');
}

function redirect(string $path): void
{
    header('Location: ' . url($path));
    exit;
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    $cfVisitor = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
    if ($cfVisitor !== '' && stripos($cfVisitor, '"https"') !== false) {
        return true;
    }
    return false;
}

/** Queue a one-time message that is shown as a toast on the next page. */
function flash(string $type, string $message): void
{
    $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
}

/** @return array<int, array{type: string, message: string}> */
function pull_flashes(): array
{
    $flashes = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return is_array($flashes) ? $flashes : [];
}

/** Send a JSON answer and stop. Used by the api/ endpoints. */
function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}
