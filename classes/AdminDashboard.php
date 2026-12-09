<?php
declare(strict_types=1);

/**
 * AdminDashboard - aggregate system statistics and safe user role management.
 *
 * Intentionally never queries or exposes passwords, password hashes,
 * private document titles, uploaded filenames, or file storage paths.
 */
final class AdminDashboard
{
    private function __construct()
    {
    }

    /**
     * @return array{total_users: int, total_admins: int, total_documents: int, total_categories: int}
     */
    public static function systemStats(): array
    {
        $pdo = Database::connection();

        $userStmt = $pdo->prepare(
            'SELECT
                COUNT(*) AS total_users,
                COALESCE(SUM(CASE WHEN role = :admin_role THEN 1 ELSE 0 END), 0) AS total_admins
             FROM users'
        );
        $userStmt->bindValue(':admin_role', 'admin');
        $userStmt->execute();
        $userRow = $userStmt->fetch() ?: [];

        $docStmt = $pdo->prepare('SELECT COUNT(*) FROM documents');
        $docStmt->execute();
        $totalDocuments = (int) $docStmt->fetchColumn();

        $catStmt = $pdo->prepare('SELECT COUNT(*) FROM categories');
        $catStmt->execute();
        $totalCategories = (int) $catStmt->fetchColumn();

        return [
            'total_users'      => (int) ($userRow['total_users'] ?? 0),
            'total_admins'     => (int) ($userRow['total_admins'] ?? 0),
            'total_documents'  => $totalDocuments,
            'total_categories' => $totalCategories,
        ];
    }

    /**
     * @return array<int, array{id: int, name: string, email: string, role: string, created_at: string}>
     */
    public static function recentUsers(int $limit = 5): array
    {
        $safeLimit = max(1, min(25, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT id, name, email, role, created_at
             FROM users
             ORDER BY created_at DESC, id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        return self::mapUserRows($stmt->fetchAll());
    }

    /**
     * @return array<int, array{id: int, name: string, email: string, role: string, created_at: string}>
     */
    public static function allUsers(): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, name, email, role, created_at
             FROM users
             ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute();

        return self::mapUserRows($stmt->fetchAll());
    }

    /**
     * Update another user's role ('user' or 'admin').
     * Strictly prevents administrators from modifying their own role or removing the last admin.
     *
     * @return array{ok: bool, status: string, error: ?string, name: string, role: string}
     */
    public static function updateUserRole(int $actingAdminId, int $targetUserId, string $rawRole): array
    {
        $newRole = strtolower(trim($rawRole));
        if ($newRole !== 'user' && $newRole !== 'admin') {
            return self::result(false, 'invalid_role', 'Please choose a valid role.', '', '');
        }

        if ($targetUserId <= 0) {
            return self::result(false, 'not_found', 'That user account could not be found.', '', '');
        }

        if ($targetUserId === $actingAdminId) {
            return self::result(
                false,
                'self_protected',
                'You cannot modify your own administrator role.',
                '',
                ''
            );
        }

        $pdo = Database::connection();
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT id, name, role FROM users WHERE id = :id FOR UPDATE');
            $stmt->bindValue(':id', $targetUserId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch();

            if ($row === false) {
                $pdo->commit();
                return self::result(false, 'not_found', 'That user account could not be found.', '', '');
            }

            $name = (string) $row['name'];
            $currentRole = (string) $row['role'];

            if ($currentRole === $newRole) {
                $pdo->commit();
                return self::result(true, 'unchanged', null, $name, $newRole);
            }

            if ($currentRole === 'admin' && $newRole === 'user') {
                $countStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role = :role');
                $countStmt->bindValue(':role', 'admin');
                $countStmt->execute();
                if ((int) $countStmt->fetchColumn() <= 1) {
                    $pdo->commit();
                    return self::result(
                        false,
                        'last_admin',
                        'Cannot remove the last remaining administrator.',
                        $name,
                        $currentRole
                    );
                }
            }

            $upd = $pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
            $upd->bindValue(':role', $newRole);
            $upd->bindValue(':id', $targetUserId, PDO::PARAM_INT);
            $upd->execute();

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::result(true, 'updated', null, $name, $newRole);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{id: int, name: string, email: string, role: string, created_at: string}>
     */
    private static function mapUserRows(array $rows): array
    {
        $users = [];
        foreach ($rows as $row) {
            $users[] = [
                'id'         => (int) $row['id'],
                'name'       => (string) $row['name'],
                'email'      => (string) $row['email'],
                'role'       => (string) $row['role'],
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $users;
    }

    /**
     * @return array{ok: bool, status: string, error: ?string, name: string, role: string}
     */
    private static function result(bool $ok, string $status, ?string $error, string $name, string $role): array
    {
        return ['ok' => $ok, 'status' => $status, 'error' => $error, 'name' => $name, 'role' => $role];
    }
}
