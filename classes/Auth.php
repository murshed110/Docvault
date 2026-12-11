<?php
declare(strict_types=1);

/**
 * Auth - handles registration, login, session lifecycle,
 * and transactional brute-force lockout protection.
 */
final class Auth
{
    private const SESSION_KEY = 'user';

    /** Constant-time dummy bcrypt hash when an email is not found. */
    private const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    private function __construct()
    {
    }

    /**
     * @return array{id: int, name: string, email: string, role: string, theme_preference: string}|null
     */
    public static function user(): ?array
    {
        $user = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($user) || empty($user['id']) || !is_int($user['id'])) {
            return null;
        }
        return $user;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function id(): ?int
    {
        $user = self::user();
        return $user !== null ? $user['id'] : null;
    }

    public static function isAdmin(): bool
    {
        return (self::user()['role'] ?? '') === 'admin';
    }

    /**
     * @return array{ok: bool, errors: array<string, string>}
     */
    public static function register(string $name, string $email, string $password, string $passwordConfirm): array
    {
        $name = trim($name);
        $email = mb_strtolower(trim($email));
        $errors = [];

        if ($name === '') {
            $errors['name'] = 'Full name is required.';
        } elseif (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Full name must be between 2 and 100 characters.';
        }

        if ($email === '') {
            $errors['email'] = 'Email address is required.';
        } elseif (mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid email address.';
        }

        if ($password === '') {
            $errors['password'] = 'Password is required.';
        } elseif (mb_strlen($password) < 8) {
            $errors['password'] = 'Password must be at least 8 characters long.';
        } elseif (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $errors['password'] = 'Password must include at least one letter and one number.';
        }

        if ($passwordConfirm === '') {
            $errors['password_confirm'] = 'Please confirm your password.';
        } elseif ($password !== $passwordConfirm) {
            $errors['password_confirm'] = 'Passwords do not match.';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $pdo = Database::connection();

        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $checkStmt->execute(['email' => $email]);
        if ($checkStmt->fetch() !== false) {
            return [
                'ok'     => false,
                'errors' => ['email' => 'An account with this email address already exists.'],
            ];
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        try {
            $insertStmt = $pdo->prepare(
                'INSERT INTO users (name, email, password) VALUES (:name, :email, :password)'
            );
            $insertStmt->execute([
                'name'     => $name,
                'email'    => $email,
                'password' => $hash,
            ]);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return [
                    'ok'     => false,
                    'errors' => ['email' => 'An account with this email address already exists.'],
                ];
            }
            throw $e;
        }

        return ['ok' => true, 'errors' => []];
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public static function attempt(string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));

        if ($email === '' || $password === '') {
            return ['ok' => false, 'error' => 'Please enter both your email address and password.'];
        }

        $pdo = Database::connection();

        $stmt = $pdo->prepare(
            'SELECT id, name, email, password, role, theme_preference,
                    failed_attempts, locked_until,
                    TIMESTAMPDIFF(SECOND, NOW(), locked_until) AS lock_seconds_remaining
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        if ($user === false) {
            password_verify($password, self::DUMMY_HASH);
            return ['ok' => false, 'error' => 'Invalid email or password.'];
        }

        $secondsRemaining = (int) ($user['lock_seconds_remaining'] ?? 0);
        if ($user['locked_until'] !== null && $secondsRemaining > 0) {
            return [
                'ok'    => false,
                'error' => self::formatLockoutWaitMessage($secondsRemaining),
            ];
        }

        if (!password_verify($password, (string) $user['password'])) {
            return self::recordFailedAttempt($pdo, (int) $user['id']);
        }

        return self::completeSuccessfulLogin($pdo, $user);
    }

    /**
     * @param array<string, mixed> $user
     * @return array{ok: bool, error: ?string}
     */
    private static function completeSuccessfulLogin(PDO $pdo, array $user): array
    {
        $userId = (int) $user['id'];

        try {
            $pdo->beginTransaction();

            $lockStmt = $pdo->prepare(
                'SELECT failed_attempts, locked_until,
                        TIMESTAMPDIFF(SECOND, NOW(), locked_until) AS lock_seconds_remaining
                 FROM users
                 WHERE id = :id
                 FOR UPDATE'
            );
            $lockStmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $lockStmt->execute();
            $row = $lockStmt->fetch();

            if ($row === false) {
                $pdo->commit();
                return ['ok' => false, 'error' => 'Invalid email or password.'];
            }

            $secondsRemaining = (int) ($row['lock_seconds_remaining'] ?? 0);
            if ($row['locked_until'] !== null && $secondsRemaining > 0) {
                $pdo->commit();
                return [
                    'ok'    => false,
                    'error' => self::formatLockoutWaitMessage($secondsRemaining),
                ];
            }

            $resetStmt = $pdo->prepare(
                'UPDATE users
                 SET failed_attempts = 0,
                     locked_until = NULL
                 WHERE id = :id'
            );
            $resetStmt->bindValue(':id', $userId, PDO::PARAM_INT);
            $resetStmt->execute();

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        session_regenerate_id(true);
        Csrf::rotate();

        $_SESSION[self::SESSION_KEY] = [
            'id'               => $userId,
            'name'             => (string) $user['name'],
            'email'            => (string) $user['email'],
            'role'             => (string) $user['role'],
            'theme_preference' => (string) $user['theme_preference'],
        ];

        return ['ok' => true, 'error' => null];
    }

    private static function formatLockoutWaitMessage(int $secondsRemaining): string
    {
        $minutesRemaining = max(1, (int) ceil($secondsRemaining / 60));
        return 'Too many failed sign-in attempts. Please try again in '
            . $minutesRemaining . ' minute' . ($minutesRemaining === 1 ? '' : 's') . '.';
    }

    /**
     * @return array{ok: bool, error: string}
     */
    private static function recordFailedAttempt(PDO $pdo, int $userId): array
    {
        $maxAttempts = max(1, (int) config('max_failed_logins', 5));
        $lockMinutes = max(1, (int) config('lockout_minutes', 15));

        try {
            $pdo->beginTransaction();

            $lockStmt = $pdo->prepare(
                'SELECT failed_attempts, locked_until,
                        TIMESTAMPDIFF(SECOND, NOW(), locked_until) AS lock_seconds_remaining
                 FROM users
                 WHERE id = :id
                 FOR UPDATE'
            );
            $lockStmt->execute(['id' => $userId]);
            $row = $lockStmt->fetch();

            if ($row === false) {
                $pdo->commit();
                return ['ok' => false, 'error' => 'Invalid email or password.'];
            }

            $secondsRemaining = (int) ($row['lock_seconds_remaining'] ?? 0);
            if ($row['locked_until'] !== null && $secondsRemaining > 0) {
                $pdo->commit();
                return [
                    'ok'    => false,
                    'error' => self::formatLockoutWaitMessage($secondsRemaining),
                ];
            }

            $currentAttempts = ($row['locked_until'] !== null && $secondsRemaining <= 0)
                ? 0
                : (int) $row['failed_attempts'];

            $nextAttempts = $currentAttempts + 1;
            $shouldLock = $nextAttempts >= $maxAttempts;

            if ($shouldLock) {
                $updateStmt = $pdo->prepare(
                    'UPDATE users
                     SET failed_attempts = :attempts,
                         locked_until = TIMESTAMPADD(MINUTE, :lock_minutes, NOW())
                     WHERE id = :id'
                );
                $updateStmt->bindValue(':attempts', $nextAttempts, PDO::PARAM_INT);
                $updateStmt->bindValue(':lock_minutes', $lockMinutes, PDO::PARAM_INT);
                $updateStmt->bindValue(':id', $userId, PDO::PARAM_INT);
                $updateStmt->execute();
            } else {
                $updateStmt = $pdo->prepare(
                    'UPDATE users
                     SET failed_attempts = :attempts,
                         locked_until = NULL
                     WHERE id = :id'
                );
                $updateStmt->bindValue(':attempts', $nextAttempts, PDO::PARAM_INT);
                $updateStmt->bindValue(':id', $userId, PDO::PARAM_INT);
                $updateStmt->execute();
            }

            $pdo->commit();

            if ($shouldLock) {
                return [
                    'ok'    => false,
                    'error' => 'Too many failed sign-in attempts. Your account is locked for '
                        . $lockMinutes . ' minute' . ($lockMinutes === 1 ? '' : 's') . '.',
                ];
            }

            return ['ok' => false, 'error' => 'Invalid email or password.'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Authenticate or register a user using a cryptographically verified Google identity.
     *
     * Linking rules:
     * - Matches existing user by google_id first (when google_id column exists).
     * - Otherwise matches existing user by verified email and safely links google_id
     *   (rejecting if that email is already linked to a different Google subject).
     * - Creates a new user account with an unguessable random password hash when no match exists.
     * - Always regenerates the session ID and rotates the CSRF token on success.
     *
     * @return array{ok: bool, created: bool, linked: bool, error: ?string}
     */
    public static function loginWithGoogle(string $googleId, string $email, string $name): array
    {
        $googleId = trim($googleId);
        $email = mb_strtolower(trim($email));
        $name = mb_substr(trim($name), 0, 100);
        if (mb_strlen($name) < 2) {
            $name = 'DocVault User';
        }

        if ($googleId === '' || $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'created' => false, 'linked' => false, 'error' => 'Invalid Google account details.'];
        }

        $pdo = Database::connection();
        $hasGoogleIdCol = self::hasGoogleIdColumn($pdo);
        $created = false;
        $linked = false;

        try {
            $pdo->beginTransaction();

            $user = false;

            if ($hasGoogleIdCol) {
                $stmt = $pdo->prepare(
                    'SELECT id, name, email, role, theme_preference, google_id
                     FROM users
                     WHERE google_id = :google_id
                     LIMIT 1
                     FOR UPDATE'
                );
                $stmt->execute(['google_id' => $googleId]);
                $user = $stmt->fetch();
            }

            if ($user === false) {
                $cols = $hasGoogleIdCol
                    ? 'id, name, email, role, theme_preference, google_id'
                    : 'id, name, email, role, theme_preference';
                $stmt = $pdo->prepare(
                    "SELECT {$cols}
                     FROM users
                     WHERE email = :email
                     LIMIT 1
                     FOR UPDATE"
                );
                $stmt->execute(['email' => $email]);
                $user = $stmt->fetch();

                if ($user !== false && $hasGoogleIdCol) {
                    $existingGoogleId = isset($user['google_id']) && is_string($user['google_id'])
                        ? trim($user['google_id'])
                        : '';
                    if ($existingGoogleId !== '' && !hash_equals($existingGoogleId, $googleId)) {
                        $pdo->rollBack();
                        return [
                            'ok'      => false,
                            'created' => false,
                            'linked'  => false,
                            'error'   => 'This email address is already linked to a different Google account.',
                        ];
                    }
                    if ($existingGoogleId === '') {
                        $linkStmt = $pdo->prepare(
                            'UPDATE users
                             SET google_id = :google_id,
                                 failed_attempts = 0,
                                 locked_until = NULL
                             WHERE id = :id'
                        );
                        $linkStmt->bindValue(':google_id', $googleId, PDO::PARAM_STR);
                        $linkStmt->bindValue(':id', (int) $user['id'], PDO::PARAM_INT);
                        $linkStmt->execute();
                        $linked = true;
                    }
                }
            }

            if ($user === false) {
                $randomPasswordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
                if ($hasGoogleIdCol) {
                    $insertStmt = $pdo->prepare(
                        'INSERT INTO users (name, email, google_id, password)
                         VALUES (:name, :email, :google_id, :password)'
                    );
                    $insertStmt->execute([
                        'name'      => $name,
                        'email'     => $email,
                        'google_id' => $googleId,
                        'password'  => $randomPasswordHash,
                    ]);
                } else {
                    $insertStmt = $pdo->prepare(
                        'INSERT INTO users (name, email, password)
                         VALUES (:name, :email, :password)'
                    );
                    $insertStmt->execute([
                        'name'     => $name,
                        'email'    => $email,
                        'password' => $randomPasswordHash,
                    ]);
                }

                $newId = (int) $pdo->lastInsertId();
                $user = [
                    'id'               => $newId,
                    'name'             => $name,
                    'email'            => $email,
                    'role'             => 'user',
                    'theme_preference' => 'light',
                ];
                $created = true;
            } else {
                // Reset any stale failed password attempts on verified Google sign-in
                $resetStmt = $pdo->prepare(
                    'UPDATE users
                     SET failed_attempts = 0,
                         locked_until = NULL
                     WHERE id = :id'
                );
                $resetStmt->bindValue(':id', (int) $user['id'], PDO::PARAM_INT);
                $resetStmt->execute();
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('DocVault Google login DB error: ' . $e->getMessage());
            return [
                'ok'      => false,
                'created' => false,
                'linked'  => false,
                'error'   => 'Could not complete Google sign-in. Please try again.',
            ];
        }

        session_regenerate_id(true);
        Csrf::rotate();

        $_SESSION[self::SESSION_KEY] = [
            'id'               => (int) $user['id'],
            'name'             => (string) $user['name'],
            'email'            => (string) $user['email'],
            'role'             => (string) $user['role'],
            'theme_preference' => (string) $user['theme_preference'],
        ];

        return ['ok' => true, 'created' => $created, 'linked' => $linked, 'error' => null];
    }

    private static function hasGoogleIdColumn(PDO $pdo): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'google_id'");
            $cached = $stmt !== false && $stmt->fetch() !== false;
        } catch (Throwable $e) {
            $cached = false;
        }

        return $cached;
    }

    public static function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        session_start();
        session_regenerate_id(true);
        Csrf::rotate();
    }
}
