<?php
declare(strict_types=1);

/** Notification Center: view, filter, mark as read, dismiss, and manually check expiry reminders. */
require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_auth();

$userId = Auth::id();
if ($userId === null) {
    redirect('login.php');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed');
}

// Graceful non-JS POST fallback (AJAX requests use api/notifications.php)
if ($method === 'POST') {
    if (!Csrf::validateRequest()) {
        flash('danger', 'Your session expired or the security token was invalid. Please try again.');
        redirect('notifications.php');
    }

    $action = is_string($_POST['action'] ?? null) ? trim($_POST['action']) : '';
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($action === 'mark_read') {
        $res = $id !== false ? Notification::markAsRead($userId, $id) : ['ok' => false, 'error' => 'Notification could not be found.'];
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Notification marked as read.' : (string) $res['error']);
    } elseif ($action === 'mark_all_read') {
        $res = Notification::markAllAsRead($userId);
        flash('success', $res['updated'] > 0 ? 'Marked ' . $res['updated'] . ' notification' . ($res['updated'] === 1 ? '' : 's') . ' as read.' : 'All notifications are already read.');
    } elseif ($action === 'dismiss') {
        $res = $id !== false ? Notification::dismiss($userId, $id) : ['ok' => false, 'error' => 'Notification could not be found.'];
        flash($res['ok'] ? 'success' : 'danger', $res['ok'] ? 'Notification dismissed.' : (string) $res['error']);
    } elseif ($action === 'check_now') {
        $summary = Notification::generateExpiryNotifications($userId);
        flash(
            $summary['created'] > 0 ? 'success' : 'info',
            $summary['created'] > 0
                ? 'Created ' . $summary['created'] . ' new expiry reminder' . ($summary['created'] === 1 ? '' : 's') . '.'
                : 'No new expiry reminders found.'
        );
    } else {
        flash('danger', 'Unknown action. Please try again.');
    }

    redirect('notifications.php');
}

function dv_notif_format_date(string $value, string $format = 'M j, Y, g:i A'): string
{
    try {
        return (new DateTimeImmutable($value))->format($format);
    } catch (Throwable $e) {
        return '';
    }
}

$rawFilter = is_string($_GET['filter'] ?? null) ? strtolower(trim($_GET['filter'])) : 'active';
$filter = in_array($rawFilter, ['active', 'unread', 'upcoming', 'expired'], true) ? $rawFilter : 'active';

$notifications = Notification::listForUser($userId, $filter);
$unreadCount = Notification::unreadCountForUser($userId);
$apiEndpoint = url('api/notifications.php');

$pageTitle = 'Notifications';
$layout = 'app';
$activeNav = 'notifications';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">
      Notifications
      <span class="dv-notif-header-pill<?= $unreadCount === 0 ? ' d-none' : '' ?>" data-unread-header-pill>
        <span data-unread-count><?= e((string) $unreadCount) ?></span> unread
      </span>
    </h1>
    <p class="dv-page-subtitle">Automatic 30-day, 7-day, 1-day, and expired document reminders for your vault.</p>
  </div>
  <div class="dv-page-actions">
    <form method="post" action="<?= e(url('notifications.php')) ?>" class="m-0" data-notif-form="check_now">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="check_now">
      <button type="submit" class="btn btn-outline-primary">
        <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Check for reminders
      </button>
    </form>
    <form method="post" action="<?= e(url('notifications.php')) ?>" class="m-0<?= $unreadCount === 0 ? ' d-none' : '' ?>"
          data-notif-form="mark_all_read" data-mark-all-wrap>
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="mark_all_read">
      <button type="submit" class="btn btn-primary">
        <i class="bi bi-check2-all me-1" aria-hidden="true"></i>Mark all as read
      </button>
    </form>
  </div>
</div>

<div class="dv-notif-tabs mb-3" role="navigation" aria-label="Filter notifications">
  <a href="<?= e(url('notifications.php')) ?>" class="dv-notif-tab<?= $filter === 'active' ? ' active' : '' ?>">All</a>
  <a href="<?= e(url('notifications.php?filter=unread')) ?>" class="dv-notif-tab<?= $filter === 'unread' ? ' active' : '' ?>">
    Unread <span class="dv-notif-tab-count" data-unread-count><?= e((string) $unreadCount) ?></span>
  </a>
  <a href="<?= e(url('notifications.php?filter=upcoming')) ?>" class="dv-notif-tab<?= $filter === 'upcoming' ? ' active' : '' ?>">Expiring soon</a>
  <a href="<?= e(url('notifications.php?filter=expired')) ?>" class="dv-notif-tab<?= $filter === 'expired' ? ' active' : '' ?>">Expired</a>
</div>

<section class="dv-card" aria-labelledby="notif-list-heading" data-notif-center data-api-url="<?= e($apiEndpoint) ?>" data-active-filter="<?= e($filter) ?>">
  <div class="dv-card-header dv-card-header-row">
    <h2 class="h6 m-0" id="notif-list-heading">
      <?= e(match ($filter) {
          'unread'   => 'Unread notifications',
          'upcoming' => 'Upcoming expiry reminders',
          'expired'  => 'Expired document alerts',
          default    => 'All notifications',
      }) ?>
    </h2>
    <span class="dv-doc-meta" data-shown-count>
      <?= e((string) count($notifications)) ?> <?= count($notifications) === 1 ? 'notification' : 'notifications' ?>
    </span>
  </div>

  <?php if ($notifications === []): ?>
    <div class="dv-empty" data-notif-empty>
      <i class="bi bi-bell-slash" aria-hidden="true"></i>
      <p class="fw-semibold mb-1 text-body">
        <?= e($filter === 'unread' ? 'You have no unread notifications' : 'No notifications to show') ?>
      </p>
      <p class="mb-3">
        <?= e($filter === 'unread'
            ? 'All your document reminders are caught up.'
            : 'Documents expiring within 30, 7, or 1 days—or already expired—will generate reminders here.') ?>
      </p>
      <a class="btn btn-outline-primary btn-sm" href="<?= e(url('documents/index.php')) ?>">
        <i class="bi bi-folder2-open me-1" aria-hidden="true"></i>View my documents
      </a>
    </div>
  <?php else: ?>
    <ul class="dv-notif-list" data-notif-list>
      <?php foreach ($notifications as $n): ?>
        <?php
        $isUnread = $n['status'] === 'unread';
        $isExpired = $n['type'] === 'expired';
        $badgeClass = $isExpired ? 'dv-badge-expired' : 'dv-badge-soon';
        $badgeIcon = $isExpired ? 'bi-exclamation-octagon-fill' : 'bi-clock-fill';
        $badgeText = $isExpired
            ? 'Expired'
            : ($n['reminder_days'] > 0 ? $n['reminder_days'] . '-day reminder' : 'Expiring soon');
        ?>
        <li class="dv-notif-item<?= $isUnread ? ' is-unread' : '' ?>" data-notif-item="<?= $n['id'] ?>" data-notif-status="<?= e($n['status']) ?>">
          <span class="dv-notif-icon <?= $isExpired ? 'dv-stat-icon-bad' : 'dv-stat-icon-soon' ?>">
            <i class="bi <?= e($badgeIcon) ?>" aria-hidden="true"></i>
          </span>

          <div class="dv-notif-body">
            <div class="dv-notif-top">
              <span class="dv-notif-title">
                <?php if ($isUnread): ?>
                  <span class="dv-unread-dot" aria-label="Unread" data-unread-dot></span>
                <?php endif; ?>
                <?= e($n['title']) ?>
              </span>
              <span class="dv-badge <?= e($badgeClass) ?>">
                <i class="bi <?= e($badgeIcon) ?>" aria-hidden="true"></i><?= e($badgeText) ?>
              </span>
              <span class="dv-notif-status-label" data-status-label><?= $isUnread ? 'Unread' : 'Read' ?></span>
            </div>

            <p class="dv-notif-message mb-1"><?= e($n['message']) ?></p>

            <div class="dv-notif-meta">
              <a href="<?= e(url('documents/view.php?id=' . $n['document_id'])) ?>" class="dv-notif-doc-link">
                <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= e($n['document_title']) ?>
              </a>
              <?php if ($n['person_name'] !== null && $n['person_name'] !== ''): ?>
                &middot; <?= e($n['person_name']) ?>
              <?php endif; ?>
              &middot; <?= e(dv_notif_format_date($n['created_at'])) ?>
            </div>
          </div>

          <div class="dv-notif-actions">
            <?php if ($isUnread): ?>
              <form method="post" action="<?= e(url('notifications.php')) ?>" class="m-0" data-notif-form="mark_read" data-notif-id="<?= $n['id'] ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="mark_read">
                <input type="hidden" name="id" value="<?= $n['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary">
                  <i class="bi bi-check2 me-1" aria-hidden="true"></i>Mark read
                </button>
              </form>
            <?php endif; ?>
            <form method="post" action="<?= e(url('notifications.php')) ?>" class="m-0" data-notif-form="dismiss" data-notif-id="<?= $n['id'] ?>">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="dismiss">
              <input type="hidden" name="id" value="<?= $n['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-secondary" aria-label="Dismiss notification">
                <i class="bi bi-x-lg me-1" aria-hidden="true"></i>Dismiss
              </button>
            </form>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php
$extraScripts = <<<'HTML'
<script>
(() => {
  'use strict';

  const center = document.querySelector('[data-notif-center]');
  if (!center || !window.DocVault) { return; }

  const apiUrl = center.dataset.apiUrl;
  const activeFilter = center.dataset.activeFilter || 'active';

  function syncUnreadCounters(count) {
    const num = Math.max(0, Number(count) || 0);
    document.querySelectorAll('[data-unread-count]').forEach((el) => {
      el.textContent = String(num);
    });
    document.querySelectorAll('[data-unread-badge]').forEach((el) => {
      el.textContent = String(num);
      el.classList.toggle('d-none', num === 0);
    });
    const pill = document.querySelector('[data-unread-header-pill]');
    if (pill) { pill.classList.toggle('d-none', num === 0); }
    const markAllWrap = document.querySelector('[data-mark-all-wrap]');
    if (markAllWrap) { markAllWrap.classList.toggle('d-none', num === 0); }
  }

  function syncShownCount() {
    const list = center.querySelector('[data-notif-list]');
    const countEl = center.querySelector('[data-shown-count]');
    if (!list || !countEl) { return; }
    const remaining = list.querySelectorAll('[data-notif-item]').length;
    countEl.textContent = remaining + (remaining === 1 ? ' notification' : ' notifications');
    if (remaining === 0) {
      list.remove();
      const empty = document.createElement('div');
      empty.className = 'dv-empty';
      empty.innerHTML = '<i class="bi bi-bell-slash" aria-hidden="true"></i>'
        + '<p class="fw-semibold mb-1 text-body">All caught up</p>'
        + '<p class="mb-0">No notifications remain in this view.</p>';
      center.appendChild(empty);
    }
  }

  document.querySelectorAll('form[data-notif-form]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const action = form.dataset.notifForm;
      const btn = form.querySelector('button[type="submit"]');
      const payload = { action };
      if (form.dataset.notifId) {
        payload.id = Number(form.dataset.notifId);
      }

      if (btn) { btn.disabled = true; btn.classList.add('dv-btn-loading'); }
      try {
        const data = await DocVault.fetch(apiUrl, { method: 'POST', body: payload });
        syncUnreadCounters(data.unread_count);
        DocVault.toast(data.message || 'Updated.', 'success');

        if (action === 'mark_read') {
          const item = form.closest('[data-notif-item]');
          if (item) {
            if (activeFilter === 'unread') {
              item.remove();
              syncShownCount();
            } else {
              item.classList.remove('is-unread');
              item.dataset.notifStatus = 'read';
              item.querySelector('[data-unread-dot]')?.remove();
              const label = item.querySelector('[data-status-label]');
              if (label) { label.textContent = 'Read'; }
              form.remove();
            }
          }
        } else if (action === 'mark_all_read') {
          center.querySelectorAll('[data-notif-item].is-unread').forEach((item) => {
            if (activeFilter === 'unread') {
              item.remove();
            } else {
              item.classList.remove('is-unread');
              item.dataset.notifStatus = 'read';
              item.querySelector('[data-unread-dot]')?.remove();
              const label = item.querySelector('[data-status-label]');
              if (label) { label.textContent = 'Read'; }
              item.querySelector('form[data-notif-form="mark_read"]')?.remove();
            }
          });
          syncShownCount();
        } else if (action === 'dismiss') {
          const item = form.closest('[data-notif-item]');
          if (item) {
            item.remove();
            syncShownCount();
          }
        } else if (action === 'check_now' && Number(data.created) > 0) {
          window.location.reload();
        }
      } catch (err) {
        DocVault.toast(err.message || 'Action failed.', 'danger');
      } finally {
        if (btn) { btn.disabled = false; btn.classList.remove('dv-btn-loading'); }
      }
    });
  });
})();
</script>
HTML;
require BASE_PATH . '/includes/footer.php';
