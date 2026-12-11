<?php
declare(strict_types=1);

/**
 * Authenticated JSON API endpoint for Notification Center actions:
 * - mark_read     (requires id)
 * - mark_all_read
 * - dismiss       (requires id)
 * - check_now     (generates expiry reminders for the signed-in user's own documents)
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

if (!Auth::check() || Auth::id() === null) {
    json_response(['success' => false, 'message' => 'Authentication required.'], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    json_response(['success' => false, 'message' => 'Method not allowed.'], 405);
}

if (!Csrf::validateRequest()) {
    json_response(['success' => false, 'message' => 'Your session expired or the security token was invalid. Please refresh and try again.'], 403);
}

$userId = (int) Auth::id();
$payload = $_POST;
if ($payload === []) {
    $raw = file_get_contents('php://input');
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}

$action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';

if ($action === 'mark_read') {
    $id = filter_var($payload['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        json_response(['success' => false, 'message' => 'Notification could not be found.'], 404);
    }

    $result = Notification::markAsRead($userId, $id);
    if (!$result['ok']) {
        json_response(['success' => false, 'message' => (string) $result['error']], 404);
    }

    json_response([
        'success'      => true,
        'status'       => $result['status'],
        'message'      => $result['status'] === 'already_read' ? 'Notification was already marked as read.' : 'Notification marked as read.',
        'unread_count' => Notification::unreadCountForUser($userId),
    ]);
}

if ($action === 'mark_all_read') {
    $result = Notification::markAllAsRead($userId);
    $count = $result['updated'];
    json_response([
        'success'      => true,
        'updated'      => $count,
        'message'      => $count > 0 ? 'Marked ' . $count . ' notification' . ($count === 1 ? '' : 's') . ' as read.' : 'All notifications are already read.',
        'unread_count' => Notification::unreadCountForUser($userId),
    ]);
}

if ($action === 'dismiss') {
    $id = filter_var($payload['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        json_response(['success' => false, 'message' => 'Notification could not be found.'], 404);
    }

    $result = Notification::dismiss($userId, $id);
    if (!$result['ok']) {
        json_response(['success' => false, 'message' => (string) $result['error']], 404);
    }

    json_response([
        'success'      => true,
        'status'       => $result['status'],
        'message'      => 'Notification dismissed.',
        'unread_count' => Notification::unreadCountForUser($userId),
    ]);
}

if ($action === 'check_now') {
    $summary = Notification::generateExpiryNotifications($userId);
    $created = $summary['created'];
    json_response([
        'success'      => true,
        'scanned'      => $summary['scanned'],
        'created'      => $created,
        'skipped'      => $summary['skipped'],
        'message'      => $created > 0
            ? 'Created ' . $created . ' new expiry reminder' . ($created === 1 ? '' : 's') . '.'
            : 'No new expiry reminders found.',
        'unread_count' => Notification::unreadCountForUser($userId),
    ]);
}

json_response(['success' => false, 'message' => 'Unknown notification action.'], 400);
