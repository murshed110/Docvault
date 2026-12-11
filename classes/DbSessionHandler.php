<?php
declare(strict_types=1);

/**
 * DbSessionHandler - PDO-backed PHP session handler for stateless cloud deployments.
 *
 * Security & reliability properties:
 * - Stores only the SHA-256 hash of each session ID in the database so raw session
 *   cookies are never exposed even if the sessions table is read.
 * - Implements SessionUpdateTimestampHandlerInterface so PHP's session.use_strict_mode=1
 *   rejects unknown or expired session IDs (session fixation protection).
 * - Uses atomic INSERT ... ON DUPLICATE KEY UPDATE for safe concurrent requests across
 *   MariaDB, MySQL 8+, and TiDB Cloud Starter without relying on GET_LOCK().
 * - Enforces expiration on both read() and validateId() and supports gc().
 */
final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private PDO $pdo;
    private int $lifetime;

    public function __construct(PDO $pdo, int $lifetime = 1440)
    {
        $this->pdo = $pdo;
        $this->lifetime = max(60, $lifetime);
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function validateId(string $id): bool
    {
        $hashedId = $this->hashId($id);
        if ($hashedId === null) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM sessions WHERE id = :id AND expires_at > :now LIMIT 1'
            );
            $stmt->bindValue(':id', $hashedId, PDO::PARAM_STR);
            $stmt->bindValue(':now', time(), PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->fetchColumn() !== false;
        } catch (Throwable $e) {
            error_log('DocVault session validateId failed: ' . $e->getMessage());
            return false;
        }
    }

    public function read(string $id): string|false
    {
        $hashedId = $this->hashId($id);
        if ($hashedId === null) {
            return '';
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT payload FROM sessions WHERE id = :id AND expires_at > :now LIMIT 1'
            );
            $stmt->bindValue(':id', $hashedId, PDO::PARAM_STR);
            $stmt->bindValue(':now', time(), PDO::PARAM_INT);
            $stmt->execute();

            $payload = $stmt->fetchColumn();
            if ($payload === false || $payload === null) {
                return '';
            }

            return (string) $payload;
        } catch (Throwable $e) {
            error_log('DocVault session read failed: ' . $e->getMessage());
            return false;
        }
    }

    public function write(string $id, string $data): bool
    {
        $hashedId = $this->hashId($id);
        if ($hashedId === null) {
            return false;
        }

        $now = time();
        $expiresAt = $now + $this->lifetime;

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO sessions (id, payload, expires_at, updated_at)
                 VALUES (:id, :payload, :expires_at, :updated_at)
                 ON DUPLICATE KEY UPDATE
                     payload = VALUES(payload),
                     expires_at = VALUES(expires_at),
                     updated_at = VALUES(updated_at)'
            );
            $stmt->bindValue(':id', $hashedId, PDO::PARAM_STR);
            $stmt->bindValue(':payload', $data, PDO::PARAM_STR);
            $stmt->bindValue(':expires_at', $expiresAt, PDO::PARAM_INT);
            $stmt->bindValue(':updated_at', $now, PDO::PARAM_INT);

            return $stmt->execute();
        } catch (Throwable $e) {
            error_log('DocVault session write failed: ' . $e->getMessage());
            return false;
        }
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $hashedId = $this->hashId($id);
        if ($hashedId === null) {
            return false;
        }

        $now = time();
        $expiresAt = $now + $this->lifetime;

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE sessions
                 SET expires_at = :expires_at,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $stmt->bindValue(':expires_at', $expiresAt, PDO::PARAM_INT);
            $stmt->bindValue(':updated_at', $now, PDO::PARAM_INT);
            $stmt->bindValue(':id', $hashedId, PDO::PARAM_STR);
            $stmt->execute();

            if ($stmt->rowCount() > 0) {
                return true;
            }

            // Row may have been purged concurrently; fall back to atomic upsert.
            return $this->write($id, $data);
        } catch (Throwable $e) {
            error_log('DocVault session updateTimestamp failed: ' . $e->getMessage());
            return false;
        }
    }

    public function destroy(string $id): bool
    {
        $hashedId = $this->hashId($id);
        if ($hashedId === null) {
            return true;
        }

        try {
            $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE id = :id');
            $stmt->bindValue(':id', $hashedId, PDO::PARAM_STR);
            return $stmt->execute();
        } catch (Throwable $e) {
            error_log('DocVault session destroy failed: ' . $e->getMessage());
            return false;
        }
    }

    public function gc(int $max_lifetime): int|false
    {
        $now = time();

        try {
            $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= :now');
            $stmt->bindValue(':now', $now, PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->rowCount();
        } catch (Throwable $e) {
            error_log('DocVault session gc failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Validate raw PHP session ID and return its SHA-256 hex digest.
     * Returns null for empty or malformed IDs.
     */
    private function hashId(string $id): ?string
    {
        if ($id === '' || strlen($id) > 128 || !preg_match('/^[A-Za-z0-9,-]+$/', $id)) {
            return null;
        }

        return hash('sha256', $id);
    }
}
