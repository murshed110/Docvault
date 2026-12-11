<?php
declare(strict_types=1);

/** sidebar.php - navigation for signed-in pages (included by header.php). */
$sidebarUnreadCount = 0;
if (is_array($currentUser) && !empty($currentUser['id']) && is_int($currentUser['id'])) {
    try {
        $sidebarUnreadCount = Notification::unreadCountForUser($currentUser['id']);
    } catch (Throwable $e) {
        $sidebarUnreadCount = 0;
    }
}
$nav = [
    ['key' => 'dashboard',     'label' => 'Dashboard',       'href' => 'dashboard.php',        'icon' => 'bi-grid-1x2'],
    ['key' => 'documents',     'label' => 'My documents',    'href' => 'documents/index.php',  'icon' => 'bi-folder2-open'],
    ['key' => 'upload',        'label' => 'Upload document', 'href' => 'documents/add.php',    'icon' => 'bi-cloud-arrow-up'],
    ['key' => 'categories',    'label' => 'Categories',      'href' => 'categories/index.php', 'icon' => 'bi-tags'],
    ['key' => 'notifications', 'label' => 'Notifications',   'href' => 'notifications.php',    'icon' => 'bi-bell', 'badge' => $sidebarUnreadCount],
    ['key' => 'profile',       'label' => 'Profile',         'href' => 'profile.php',          'icon' => 'bi-person-circle'],
];
if (($currentUser['role'] ?? '') === 'admin') {
    $nav[] = ['key' => 'admin',         'label' => 'Admin',   'href' => 'admin/dashboard.php', 'icon' => 'bi-bar-chart'];
    $nav[] = ['key' => 'admin_backups', 'label' => 'Backups', 'href' => 'admin/backups.php',   'icon' => 'bi-archive'];
}
?>
<aside class="dv-sidebar offcanvas-lg offcanvas-start" tabindex="-1" id="dvSidebar" aria-label="Sidebar">
  <div class="offcanvas-header d-lg-none">
    <span class="fw-semibold">Menu</span>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"
            data-bs-target="#dvSidebar" aria-label="Close menu"></button>
  </div>
  <div class="offcanvas-body d-flex flex-column">
    <div class="dv-sidebar-brand d-none d-lg-flex align-items-center justify-content-between gap-2">
      <a class="dv-brand" href="<?= e(url('dashboard.php')) ?>">
        <span class="dv-brand-mark"><i class="bi bi-safe2-fill" aria-hidden="true"></i></span><?= e(config('name')) ?>
      </a>
      <button type="button" class="dv-icon-btn dv-sidebar-collapse-btn" data-sidebar-toggle
              aria-controls="dvSidebar" aria-expanded="true" aria-label="Hide sidebar" title="Hide sidebar">
        <i class="bi bi-layout-sidebar-inset" aria-hidden="true"></i>
      </button>
    </div>

    <nav aria-label="Main">
      <ul class="dv-nav">
        <?php foreach ($nav as $item): ?>
          <li>
            <a href="<?= e(url($item['href'])) ?>"
               class="<?= $activeNav === $item['key'] ? 'active' : '' ?>"
               <?= $activeNav === $item['key'] ? 'aria-current="page"' : '' ?>>
              <i class="bi <?= e($item['icon']) ?>" aria-hidden="true"></i>
              <span><?= e($item['label']) ?></span>
              <?php if (array_key_exists('badge', $item)): ?>
                <span class="dv-nav-badge<?= (int) $item['badge'] === 0 ? ' d-none' : '' ?>" data-unread-badge>
                  <?= e((string) $item['badge']) ?>
                </span>
              <?php endif; ?>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    </nav>

    <div class="dv-sidebar-footer">
      <?php if ($currentUser): ?>
        <div class="dv-sidebar-user mb-3">
          <strong><?= e($currentUser['name'] ?? '') ?></strong>
          <?= e($currentUser['email'] ?? '') ?>
        </div>
      <?php endif; ?>
      <div class="d-flex align-items-center justify-content-between gap-2">
        <form method="post" action="<?= e(url('logout.php')) ?>" class="m-0">
          <?= Csrf::field() ?>
          <button type="submit" class="btn btn-link dv-logout text-decoration-none p-0 border-0"
                  style="color: rgba(255, 255, 255, 0.85);">
            <i class="bi bi-box-arrow-right me-1" aria-hidden="true"></i>Sign out
          </button>
        </form>
        <button type="button" class="dv-icon-btn d-none d-lg-inline-grid" data-theme-toggle
                aria-pressed="false" aria-label="Dark mode">
          <i class="bi bi-moon-stars" aria-hidden="true"></i>
        </button>
      </div>
    </div>
  </div>
</aside>
