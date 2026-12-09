<?php
declare(strict_types=1);

/**
 * Profile - handles authenticated account updates (name, email),
 * secure password changes, and persisted theme preferences.
 *
 * All operations strictly target the authenticated user's own ID.
 */
final class Profile
{
    public const NAME_MIN_LENGTH     = 2;
    public const NAME_MAX_LENGTH     = 100;
    public const EMAIL_MAX_LENGTH    = 150;
    public const PASSWORD_MIN_LENGTH = 8;

    private function __construct()
    {
    }

    /**
     * @return array{id: int, name: string, email: string, role: string, theme_preference: string, created_at: string, updated_at: string}|null
     */
    public static function findById(int $userId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, name, email, role, theme_preference, created_at, updated_at
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'id'               => (int) $row['id'],
            'name'             => (string) $row['name'],
            'email'            => (string) $row['email'],
            'role'             => (string) $row['role'],
            'theme_preference' => (string) $row['theme_preference'],
            'created_at'       => (string) $row['created_at'],
            'updated_at'       => (string) $row['updated_at'],
        ];
    }

    /**
     * Update the authenticated user's name and email address.
     *
     * @return array{ok: bool, status: string, errors: array<string, string>, name: string, email: string}
     */
    public static function updateDetails(int $userId, string $rawName, string $rawEmail): array
    {
        $current = self::findById($userId);
        if ($current === null) {
            return [
                'ok'     => false,
                'status' => 'not_found',
                'errors' => ['profile_form' => 'Account could not be found.'],
                'name'   => '',
                'email'  => '',
            ];
        }

        $errors = [];

        if (!mb_check_encoding($rawName, 'UTF-8')) {
            $errors['name'] = 'Full name contains invalid characters.';
            $name = '';
        } else {
            $name = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $rawName));
            if ($name === '') {
                $errors['name'] = 'Full name is required.';
            } elseif (mb_strlen($name) < self::NAME_MIN_LENGTH || mb_strlen($name) > self::NAME_MAX_LENGTH) {
                $errors['name'] = 'Full name must be between ' . self::NAME_MIN_LENGTH . ' and ' . self::NAME_MAX_LENGTH . ' characters.';
            } elseif (preg_match('/\p{Cc}/u', $name) === 1) {
                $errors['name'] = 'Full name contains invalid characters.';
            }
        }

        $email = mb_strtolower(trim($rawEmail));
        if ($email === '') {
            $errors['email'] = 'Email address is required.';
        } elseif (mb_strlen($email) > self::EMAIL_MAX_LENGTH || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid email address.';
        }

        if ($errors !== []) {
            return ['ok' => false, 'status' => 'invalid', 'errors' => $errors, 'name' => $name, 'email' => $email];
        }

        if ($name === $current['name'] && $email === $current['email']) {
            return ['ok' => true, 'status' => 'unchanged', 'errors' => [], 'name' => $name, 'email' => $email];
        }

        $pdo = Database::connection();

        if ($email !== $current['email']) {
            $dupStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
            $dupStmt->bindValue(':email', $email);
            $dupStmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $dupStmt->execute();
            if ($dupStmt->fetch() !== false) {
                return [
                    'ok'     => false,
                    'status' => 'duplicate',
                    'errors' => ['email' => 'An account with this email address already exists.'],
                    'name'   => $name,
                    'email'  => $email,
                ];
            }
        }

        try {
            $stmt = $pdo->prepare('UPDATE users SET name = :name, email = :email WHERE id = :id');
            $stmt->bindValue(':name', $name);
            $stmt->bindValue(':email', $email);
            $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $stmt->execute();
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return [
                    'ok'     => false,
                    'status' => 'duplicate',
                    'errors' => ['email' => 'An account with this email address already exists.'],
                    'name'   => $name,
                    'email'  => $email,
                ];
            }
            throw $e;
        }

        $emailChanged = $email !== $current['email'];
        if ($emailChanged && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            Csrf::rotate();
        }

        if (isset($_SESSION['user']) && is_array($_SESSION['user']) && (int) ($_SESSION['user']['id'] ?? 0) === $userId) {
            $_SESSION['user']['name'] = $name;
            $_SESSION['user']['email'] = $email;
        }

        return ['ok' => true, 'status' => 'updated', 'errors' => [], 'name' => $name, 'email' => $email];
    }

    /**
     * Verify current password, validate new password, hash and save,
     * then regenerate session ID and rotate CSRF token.
     *
     * @return array{ok: bool, status: string, errors: array<string, string>}
     */
    public static function changePassword(
        int $userId,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword
    ): array {
        $errors = [];

        if ($currentPassword === '') {
            $errors['current_password'] = 'Current password is required.';
        }

        if ($newPassword === '') {
            $errors['new_password'] = 'New password is required.';
        } elseif (mb_strlen($newPassword) < self::PASSWORD_MIN_LENGTH) {
            $errors['new_password'] = 'New password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters long.';
        } elseif (!preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
            $errors['new_password'] = 'New password must include at least one letter and one number.';
        }

        if ($confirmPassword === '') {
            $errors['new_password_confirm'] = 'Please confirm your new password.';
        } elseif ($newPassword !== $confirmPassword) {
            $errors['new_password_confirm'] = 'New passwords do not match.';
        }

        if ($errors !== []) {
            return ['ok' => false, 'status' => 'invalid', 'errors' => $errors];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT password FROM users WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        if ($row === false) {
            return ['ok' => false, 'status' => 'not_found', 'errors' => ['password_form' => 'Account could not be found.']];
        }

        $storedHash = (string) $row['password'];
        if (!password_verify($currentPassword, $storedHash)) {
            return [
                'ok'     => false,
                'status' => 'wrong_password',
                'errors' => ['current_password' => 'Current password is incorrect.'],
            ];
        }

        if (password_verify($newPassword, $storedHash)) {
            return [
                'ok'     => false,
                'status' => 'same_password',
                'errors' => ['new_password' => 'New password must be different from your current password.'],
            ];
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $upd = $pdo->prepare('UPDATE users SET password = :password WHERE id = :id');
        $upd->bindValue(':password', $newHash);
        $upd->bindValue(':id', $userId, PDO::PARAM_INT);
        $upd->execute();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            Csrf::rotate();
        }

        return ['ok' => true, 'status' => 'updated', 'errors' => []];
    }

    /**
     * Persist light/dark theme preference in users.theme_preference and sync session.
     *
     * @return array{ok: bool, status: string, error: ?string, theme: string}
     */
    public static function updateTheme(int $userId, string $rawTheme): array
    {
        $theme = strtolower(trim($rawTheme));
        if ($theme !== 'light' && $theme !== 'dark') {
            return ['ok' => false, 'status' => 'invalid', 'error' => 'Please choose either Light or Dark theme.', 'theme' => ''];
        }

        $stmt = Database::connection()->prepare('UPDATE users SET theme_preference = :theme WHERE id = :id');
        $stmt->bindValue(':theme', $theme);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        if (isset($_SESSION['user']) && is_array($_SESSION['user']) && (int) ($_SESSION['user']['id'] ?? 0) === $userId) {
            $_SESSION['user']['theme_preference'] = $theme;
        }

        return ['ok' => true, 'status' => 'updated', 'error' => null, 'theme' => $theme];
    }
}
