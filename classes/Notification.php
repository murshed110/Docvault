<?php
declare(strict_types=1);

/**
 * Notification - manages automatic document expiry reminders (30, 7, 1 days and expired)
 * and user-scoped notification center operations.
 *
 * Every user-facing operation strictly enforces ownership via user_id.
 */
final class Notification
{
    /** Reminder thresholds in descending order (days before expiry). */
    public const REMINDER_INTERVALS = [30, 7, 1];

    private function __construct()
    {
    }

    /**
     * Generate expiry notifications for documents approaching expiry (30d, 7d, 1d)
     * or already expired. Safe to run repeatedly: duplicate prevention is enforced
     * by UNIQUE KEY uq_notifications_document_interval (document_id, type, reminder_days).
     *
     * @param int|null               $userId        Optional user ID to scope generation (null = all users, for CLI cron).
     * @param DateTimeImmutable|null $referenceDate Optional date override (defaults to today in app timezone).
     * @return array{scanned: int, created: int, skipped: int}
     */
    public static function generateExpiryNotifications(?int $userId = null, ?DateTimeImmutable $referenceDate = null): array
    {
        $pdo = Database::connection();
        $today = ($referenceDate ?? new DateTimeImmutable('today'))->setTime(0, 0, 0);
        $maxInterval = max(self::REMINDER_INTERVALS);
        $cutoffDate = $today->modify('+' . $maxInterval . ' days')->format('Y-m-d');

        $sql = 'SELECT id, user_id, title, expiry_date
                FROM documents
                WHERE expiry_date IS NOT NULL
                  AND expiry_date <= :cutoff_date';
        if ($userId !== null) {
            $sql .= ' AND user_id = :user_id';
        }
        $sql .= ' ORDER BY expiry_date ASC, id ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':cutoff_date', $cutoffDate);
        if ($userId !== null) {
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        }
        $stmt->execute();
        $docs = $stmt->fetchAll();

        $insertStmt = $pdo->prepare(
            'INSERT IGNORE INTO notifications (user_id, document_id, type, title, reminder_days, message, status)
             VALUES (:user_id, :document_id, :type, :title, :reminder_days, :message, :status)'
        );

        $scanned = 0;
        $created = 0;
        $skipped = 0;

        foreach ($docs as $doc) {
            $scanned++;
            $rawExpiry = trim((string) ($doc['expiry_date'] ?? ''));
            if ($rawExpiry === '') {
                continue;
            }

            $expiryDt = DateTimeImmutable::createFromFormat('!Y-m-d', $rawExpiry);
            if ($expiryDt === false) {
                continue;
            }

            $daysRemaining = (int) $today->diff($expiryDt)->format('%r%a');
            $docTitle = (string) $doc['title'];
            $formattedDate = $expiryDt->format('M j, Y');

            $spec = self::classifyReminder($daysRemaining, $docTitle, $formattedDate);
            if ($spec === null) {
                continue;
            }

            $insertStmt->bindValue(':user_id', (int) $doc['user_id'], PDO::PARAM_INT);
            $insertStmt->bindValue(':document_id', (int) $doc['id'], PDO::PARAM_INT);
            $insertStmt->bindValue(':type', $spec['type']);
            $insertStmt->bindValue(':title', mb_substr($spec['title'], 0, 150));
            $insertStmt->bindValue(':reminder_days', $spec['reminder_days'], PDO::PARAM_INT);
            $insertStmt->bindValue(':message', mb_substr($spec['message'], 0, 255));
            $insertStmt->bindValue(':status', 'unread');
            $insertStmt->execute();

            if ($insertStmt->rowCount() > 0) {
                $created++;
            } else {
                $skipped++;
            }
        }

        return [
            'scanned' => $scanned,
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * List non-dismissed notifications belonging only to the authenticated user.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listForUser(int $userId, string $filter = 'active'): array
    {
        $sql = 'SELECT n.id, n.document_id, n.type, n.title, n.reminder_days, n.message,
                       n.status, n.created_at, d.title AS document_title, d.expiry_date, d.person_name
                FROM notifications n
                INNER JOIN documents d ON d.id = n.document_id AND d.user_id = n.user_id
                WHERE n.user_id = :user_id';

        $normalized = strtolower(trim($filter));
        if ($normalized === 'unread') {
            $sql .= " AND n.status = 'unread'";
        } elseif ($normalized === 'expired') {
            $sql .= " AND n.status <> 'dismissed' AND n.type = 'expired'";
        } elseif ($normalized === 'upcoming') {
            $sql .= " AND n.status <> 'dismissed' AND n.type = 'expiring_soon'";
        } else {
            $sql .= " AND n.status <> 'dismissed'";
        }

        $sql .= " ORDER BY CASE WHEN n.status = 'unread' THEN 0 ELSE 1 END ASC, n.created_at DESC, n.id DESC";

        $stmt = Database::connection()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $type = (string) $row['type'];
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                $title = $type === 'expired' ? 'Document expired' : 'Document expiring soon';
            }
            $rows[] = [
                'id'             => (int) $row['id'],
                'document_id'    => (int) $row['document_id'],
                'type'           => $type,
                'title'          => $title,
                'reminder_days'  => (int) ($row['reminder_days'] ?? 0),
                'message'        => (string) $row['message'],
                'status'         => (string) $row['status'],
                'created_at'     => (string) $row['created_at'],
                'document_title' => (string) $row['document_title'],
                'expiry_date'    => $row['expiry_date'] !== null ? (string) $row['expiry_date'] : null,
                'person_name'    => $row['person_name'] !== null ? (string) $row['person_name'] : null,
            ];
        }

        return $rows;
    }

    public static function unreadCountForUser(int $userId): int
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND status = 'unread'"
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{ok: bool, status: string, error: ?string}
     */
    public static function markAsRead(int $userId, int $notificationId): array
    {
        if ($notificationId <= 0) {
            return ['ok' => false, 'status' => 'not_found', 'error' => 'Notification could not be found.'];
        }

        $pdo = Database::connection();
        $find = $pdo->prepare('SELECT id, status FROM notifications WHERE id = :id AND user_id = :user_id LIMIT 1');
        $find->bindValue(':id', $notificationId, PDO::PARAM_INT);
        $find->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $find->execute();
        $row = $find->fetch();

        if ($row === false || (string) $row['status'] === 'dismissed') {
            return ['ok' => false, 'status' => 'not_found', 'error' => 'Notification could not be found.'];
        }

        if ((string) $row['status'] === 'read') {
            return ['ok' => true, 'status' => 'already_read', 'error' => null];
        }

        $upd = $pdo->prepare("UPDATE notifications SET status = 'read' WHERE id = :id AND user_id = :user_id");
        $upd->bindValue(':id', $notificationId, PDO::PARAM_INT);
        $upd->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $upd->execute();

        return ['ok' => true, 'status' => 'read', 'error' => null];
    }

    /**
     * @return array{ok: bool, updated: int}
     */
    public static function markAllAsRead(int $userId): array
    {
        $stmt = Database::connection()->prepare(
            "UPDATE notifications SET status = 'read' WHERE user_id = :user_id AND status = 'unread'"
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return ['ok' => true, 'updated' => $stmt->rowCount()];
    }

    /**
     * @return array{ok: bool, status: string, error: ?string}
     */
    public static function dismiss(int $userId, int $notificationId): array
    {
        if ($notificationId <= 0) {
            return ['ok' => false, 'status' => 'not_found', 'error' => 'Notification could not be found.'];
        }

        $pdo = Database::connection();
        $find = $pdo->prepare('SELECT id, status FROM notifications WHERE id = :id AND user_id = :user_id LIMIT 1');
        $find->bindValue(':id', $notificationId, PDO::PARAM_INT);
        $find->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $find->execute();
        $row = $find->fetch();

        if ($row === false) {
            return ['ok' => false, 'status' => 'not_found', 'error' => 'Notification could not be found.'];
        }

        if ((string) $row['status'] === 'dismissed') {
            return ['ok' => true, 'status' => 'already_dismissed', 'error' => null];
        }

        $upd = $pdo->prepare("UPDATE notifications SET status = 'dismissed' WHERE id = :id AND user_id = :user_id");
        $upd->bindValue(':id', $notificationId, PDO::PARAM_INT);
        $upd->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $upd->execute();

        return ['ok' => true, 'status' => 'dismissed', 'error' => null];
    }

    /**
     * Map days remaining until expiry into the appropriate reminder interval bucket.
     *
     * @return array{type: string, reminder_days: int, title: string, message: string}|null
     */
    private static function classifyReminder(int $daysRemaining, string $docTitle, string $formattedDate): ?array
    {
        if ($daysRemaining < 0) {
            return [
                'type'          => 'expired',
                'reminder_days' => 0,
                'title'         => 'Document expired',
                'message'       => '"' . $docTitle . '" expired on ' . $formattedDate . '.',
            ];
        }

        if ($daysRemaining <= 1) {
            $when = $daysRemaining === 0 ? 'today' : 'tomorrow';
            return [
                'type'          => 'expiring_soon',
                'reminder_days' => 1,
                'title'         => $daysRemaining === 0 ? 'Expires today' : 'Expires tomorrow (1-day reminder)',
                'message'       => '"' . $docTitle . '" expires ' . $when . ' (' . $formattedDate . ').',
            ];
        }

        if ($daysRemaining <= 7) {
            return [
                'type'          => 'expiring_soon',
                'reminder_days' => 7,
                'title'         => 'Expiring within 7 days',
                'message'       => '"' . $docTitle . '" expires in ' . $daysRemaining . ' days (' . $formattedDate . ').',
            ];
        }

        if ($daysRemaining <= 30) {
            return [
                'type'          => 'expiring_soon',
                'reminder_days' => 30,
                'title'         => 'Expiring within 30 days',
                'message'       => '"' . $docTitle . '" expires in ' . $daysRemaining . ' days (' . $formattedDate . ').',
            ];
        }

        return null;
    }
}
