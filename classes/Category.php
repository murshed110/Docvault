<?php
declare(strict_types=1);

/**
 * Category - user-owned document categories.
 *
 * Every query is scoped by the owner's user ID, so a user can never read,
 * rename or delete another user's category, even by guessing an ID.
 *
 * Mutating methods return a result array:
 *   ok     bool         whether the change was applied
 *   status string       created | renamed | unchanged | deleted |
 *                       invalid | duplicate | not_found | in_use
 *   error  string|null  user-facing message when ok is false
 *   name   string       the normalised (or stored) category name
 */
final class Category
{
    public const NAME_MAX_LENGTH = 100;

    private function __construct()
    {
    }

    /**
     * All categories owned by the user, with the number of documents in each.
     *
     * @return array<int, array{id: int, name: string, created_at: string, document_count: int}>
     */
    public static function allForUser(int $userId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT c.id, c.name, c.created_at, COUNT(d.id) AS document_count
             FROM categories c
             LEFT JOIN documents d ON d.category_id = c.id AND d.user_id = c.user_id
             WHERE c.user_id = :user_id
             GROUP BY c.id, c.name, c.created_at
             ORDER BY c.name ASC, c.id ASC'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $categories = [];
        foreach ($stmt->fetchAll() as $row) {
            $categories[] = [
                'id'             => (int) $row['id'],
                'name'           => (string) $row['name'],
                'created_at'     => (string) $row['created_at'],
                'document_count' => (int) $row['document_count'],
            ];
        }
        return $categories;
    }

    /**
     * @return array{id: int, name: string, created_at: string}|null
     */
    public static function findForUser(int $id, int $userId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, name, created_at FROM categories WHERE id = :id AND user_id = :user_id LIMIT 1'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * Trim, collapse internal whitespace and validate a submitted name.
     *
     * @return array{ok: bool, name: string, error: ?string}
     */
    public static function normalizeName(string $raw): array
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return ['ok' => false, 'name' => '', 'error' => 'Category name contains invalid characters.'];
        }

        $name = preg_replace('/[\s\p{Z}]+/u', ' ', $raw);
        $name = trim((string) $name);

        if ($name === '') {
            return ['ok' => false, 'name' => '', 'error' => 'Category name is required.'];
        }
        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return [
                'ok'    => false,
                'name'  => $name,
                'error' => 'Category name must be ' . self::NAME_MAX_LENGTH . ' characters or fewer.',
            ];
        }
        if (preg_match('/\p{Cc}/u', $name) === 1) {
            return ['ok' => false, 'name' => $name, 'error' => 'Category name contains invalid characters.'];
        }

        return ['ok' => true, 'name' => $name, 'error' => null];
    }

    /**
     * @return array{ok: bool, status: string, error: ?string, name: string}
     */
    public static function create(int $userId, string $rawName): array
    {
        $check = self::normalizeName($rawName);
        if (!$check['ok']) {
            return self::result(false, 'invalid', $check['error'], $check['name']);
        }
        $name = $check['name'];

        $pdo = Database::connection();
        if (self::nameExists($pdo, $userId, $name, null)) {
            return self::result(false, 'duplicate', self::duplicateMessage($name), $name);
        }

        try {
            $stmt = $pdo->prepare('INSERT INTO categories (user_id, name) VALUES (:user_id, :name)');
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':name', $name);
            $stmt->execute();
        } catch (PDOException $e) {
            if (self::driverCode($e) === 1062) {
                return self::result(false, 'duplicate', self::duplicateMessage($name), $name);
            }
            throw $e;
        }

        return self::result(true, 'created', null, $name);
    }

    /**
     * @return array{ok: bool, status: string, error: ?string, name: string}
     */
    public static function rename(int $userId, int $id, string $rawName): array
    {
        $category = self::findForUser($id, $userId);
        if ($category === null) {
            return self::result(false, 'not_found', 'That category could not be found.', '');
        }

        $check = self::normalizeName($rawName);
        if (!$check['ok']) {
            return self::result(false, 'invalid', $check['error'], $check['name']);
        }
        $name = $check['name'];

        if ($name === $category['name']) {
            return self::result(true, 'unchanged', null, $name);
        }

        $pdo = Database::connection();
        if (self::nameExists($pdo, $userId, $name, $id)) {
            return self::result(false, 'duplicate', self::duplicateMessage($name), $name);
        }

        try {
            $stmt = $pdo->prepare('UPDATE categories SET name = :name WHERE id = :id AND user_id = :user_id');
            $stmt->bindValue(':name', $name);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
        } catch (PDOException $e) {
            if (self::driverCode($e) === 1062) {
                return self::result(false, 'duplicate', self::duplicateMessage($name), $name);
            }
            throw $e;
        }

        return self::result(true, 'renamed', null, $name);
    }

    /**
     * Deletes an empty category. Categories that still hold documents are refused,
     * and the documents.category_id foreign key (ON DELETE RESTRICT) backs this up.
     *
     * @return array{ok: bool, status: string, error: ?string, name: string}
     */
    public static function delete(int $userId, int $id): array
    {
        $pdo = Database::connection();
        $name = '';

        try {
            $pdo->beginTransaction();

            // Lock the row so a document cannot be filed into it while we check.
            $find = $pdo->prepare(
                'SELECT id, name FROM categories WHERE id = :id AND user_id = :user_id FOR UPDATE'
            );
            $find->bindValue(':id', $id, PDO::PARAM_INT);
            $find->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $find->execute();
            $row = $find->fetch();

            if ($row === false) {
                $pdo->commit();
                return self::result(false, 'not_found', 'That category could not be found.', '');
            }
            $name = (string) $row['name'];

            $count = $pdo->prepare(
                'SELECT COUNT(*) FROM documents WHERE category_id = :id AND user_id = :user_id'
            );
            $count->bindValue(':id', $id, PDO::PARAM_INT);
            $count->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $count->execute();
            $documentCount = (int) $count->fetchColumn();

            if ($documentCount > 0) {
                $pdo->commit();
                return self::result(false, 'in_use', self::inUseMessage($name, $documentCount), $name);
            }

            $delete = $pdo->prepare('DELETE FROM categories WHERE id = :id AND user_id = :user_id');
            $delete->bindValue(':id', $id, PDO::PARAM_INT);
            $delete->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $delete->execute();

            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (self::driverCode($e) === 1451) {
                return self::result(false, 'in_use', self::inUseMessage($name, null), $name);
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::result(true, 'deleted', null, $name);
    }

    /** Case-insensitive check (the column collation is utf8mb4_unicode_ci). */
    private static function nameExists(PDO $pdo, int $userId, string $name, ?int $exceptId): bool
    {
        $sql = 'SELECT 1 FROM categories WHERE user_id = :user_id AND name = :name';
        if ($exceptId !== null) {
            $sql .= ' AND id <> :except_id';
        }
        $stmt = $pdo->prepare($sql . ' LIMIT 1');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':name', $name);
        if ($exceptId !== null) {
            $stmt->bindValue(':except_id', $exceptId, PDO::PARAM_INT);
        }
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    private static function duplicateMessage(string $name): string
    {
        return 'You already have a category named "' . $name . '".';
    }

    private static function inUseMessage(string $name, ?int $documentCount): string
    {
        $label = $name !== '' ? '"' . $name . '"' : 'This category';
        $what = $documentCount === null
            ? 'still contains documents'
            : 'still contains ' . $documentCount . ' document' . ($documentCount === 1 ? '' : 's');
        return $label . ' ' . $what . '. Move or delete those documents before deleting the category.';
    }

    private static function driverCode(PDOException $e): int
    {
        return (int) ($e->errorInfo[1] ?? 0);
    }

    /**
     * @return array{ok: bool, status: string, error: ?string, name: string}
     */
    private static function result(bool $ok, string $status, ?string $error, string $name): array
    {
        return ['ok' => $ok, 'status' => $status, 'error' => $error, 'name' => $name];
    }
}
