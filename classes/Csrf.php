<?php
declare(strict_types=1);

/**
 * Csrf - one secret token per session. Every form and every Fetch request that
 * changes data must send it back, otherwise PHP rejects the request.
 */
final class Csrf
{
    private const KEY = 'csrf_token';

    public static function token(): string
    {
        if (empty($_SESSION[self::KEY]) || !is_string($_SESSION[self::KEY])) {
            $_SESSION[self::KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::KEY];
    }

    /** Hidden input to place inside every POST form. */
    public static function field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . e(self::token()) . '">';
    }

    public static function validate(?string $token): bool
    {
        return $token !== null && $token !== '' && hash_equals(self::token(), $token);
    }

    /** Checks the token from a form field (POST) or from the X-CSRF-Token header (Fetch). */
    public static function validateRequest(): bool
    {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        return self::validate(is_string($token) ? $token : null);
    }

    /** Call after login so an old token cannot be reused. */
    public static function rotate(): void
    {
        unset($_SESSION[self::KEY]);
        self::token();
    }
}
