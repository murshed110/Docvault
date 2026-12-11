<?php
declare(strict_types=1);

/** Admin dashboard: system-wide counts and user role management (admin-only). */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_admin();

$actingAdminId = Auth::id();
if ($actingAdminId === null) {
    redirect('login.php');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed');
}

if ($method === 'POST') {
    if (!Csrf::validateRequest()) {
        flash('danger', 'Your session expired or the security token was invalid. Please try again.');
        redirect('admin/dashboard.php');
    }

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'update_role') {
        $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $newRole = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';

        if ($targetId === false) {
            flash('danger', 'That user account could not be found.');
            redirect('admin/dashboard.php');
        }

        $result = AdminDashboard::updateUserRole($actingAdminId, $targetId, $newRole);
        if ($result['ok']) {
            if ($result['status'] === 'unchanged') {
                flash('info', $result['name'] . ' already has the ' . $result['role'] . ' role.');
            } else {
                flash('success', 'Updated ' . $result['name'] . ' to ' . $result['role'] . '.');
            }
        } else {
            flash($result['status'] === 'self_protected' || $result['status'] === 'last_admin' ? 'warning' : 'danger', (string) $result['error']);
        }
        redirect('admin/dashboard.php');
    }

    flash('danger', 'Unknown action. Please try again.');
    redirect('admin/dashboard.php');
}

function dv_admin_format_date(string $value): string
{
    try {
        return (new DateTimeImmutable($value))->format('M j, Y');
    } catch (Throwable $e) {
        return '';
    }
}

$stats = AdminDashboard::systemStats();
$recentUsers = AdminDashboard::recentUsers(5);
$allUsers = AdminDashboard::allUsers();

$pageTitle = 'Admin Dashboard';
$layout = 'app';
$activeNav = 'admin';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">Admin dashboard</h1>
    <p class="dv-page-subtitle">System-wide overview and account role management. Private user documents remain strictly isolated.</p>
  </div>
  <div class="dv-page-actions">
    <a class="btn btn-primary" href="<?= e(url('admin/backups.php')) ?>">
      <i class="bi bi-archive me-1" aria-hidden="true"></i>Backup &amp; restore
    </a>
    <a class="btn btn-outline-primary" href="<?= e(url('dashboard.php')) ?>">
      <i class="bi bi-grid-1x2 me-1" aria-hidden="true"></i>My vault
    </a>
  </div>
</div>

<section aria-label="System statistics" class="mb-4">
  <div class="row g-3">
    <div class="col-12 col-sm-6 col-xl-3">
      <div class="dv-card dv-stat-card">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Registered users</span>
          <span class="dv-stat-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $stats['total_users']) ?></div>
          <div class="dv-stat-meta">Total DocVault accounts</div>
        </div>
      </div>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <div class="dv-card dv-stat-card">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Administrators</span>
          <span class="dv-stat-icon"><i class="bi bi-shield-check" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $stats['total_admins']) ?></div>
          <div class="dv-stat-meta">Accounts with admin access</div>
        </div>
      </div>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <div class="dv-card dv-stat-card">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Total documents</span>
          <span class="dv-stat-icon"><i class="bi bi-folder2-open" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $stats['total_documents']) ?></div>
          <div class="dv-stat-meta">Aggregate count across vaults</div>
        </div>
      </div>
    </div>

    <div class="col-12 col-sm-6 col-xl-3">
      <div class="dv-card dv-stat-card">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Total categories</span>
          <span class="dv-stat-icon"><i class="bi bi-tags" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $stats['total_categories']) ?></div>
          <div class="dv-stat-meta">Aggregate folders created</div>
        </div>
      </div>
    </div>
  </div>
</section>

<div class="row g-4">
  <section class="col-12 col-xl-4" aria-labelledby="recent-users-heading">
    <div class="dv-card h-100">
      <div class="dv-card-header dv-card-header-row">
        <h2 class="h6 m-0" id="recent-users-heading">Recently registered users</h2>
        <span class="dv-doc-meta">Latest <?= e((string) count($recentUsers)) ?></span>
      </div>

      <?php if ($recentUsers === []): ?>
        <div class="dv-empty">
          <i class="bi bi-people" aria-hidden="true"></i>
          <p class="fw-semibold mb-1 text-body">No users found</p>
          <p class="mb-0">Registered accounts will appear here.</p>
        </div>
      <?php else: ?>
        <ul class="dv-activity-list">
          <?php foreach ($recentUsers as $recent): ?>
            <li class="dv-activity-item">
              <span class="dv-activity-icon">
                <i class="bi <?= $recent['role'] === 'admin' ? 'bi-shield-check' : 'bi-person' ?>" aria-hidden="true"></i>
              </span>
              <div class="dv-activity-body">
                <div class="dv-activity-title">
                  <strong><?= e($recent['name']) ?></strong>
                  <span class="dv-filetype-badge ms-1"><?= e(strtoupper($recent['role'])) ?></span>
                </div>
                <div class="dv-activity-meta">
                  <?= e($recent['email']) ?> &middot; Joined <?= e(dv_admin_format_date($recent['created_at'])) ?>
                </div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>

  <section class="col-12 col-xl-8" aria-labelledby="user-management-heading">
    <div class="dv-card h-100">
      <div class="dv-card-header dv-card-header-row">
        <h2 class="h6 m-0" id="user-management-heading">User management</h2>
        <span class="dv-doc-meta"><?= e((string) count($allUsers)) ?> <?= count($allUsers) === 1 ? 'account' : 'accounts' ?></span>
      </div>

      <?php if ($allUsers === []): ?>
        <div class="dv-empty">
          <i class="bi bi-person-x" aria-hidden="true"></i>
          <p class="fw-semibold mb-1 text-body">No registered users</p>
          <p class="mb-0">Accounts created via registration will be listed here.</p>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table dv-table align-middle">
            <thead>
              <tr>
                <th scope="col">User</th>
                <th scope="col">Email</th>
                <th scope="col">Role</th>
                <th scope="col">Registered</th>
                <th scope="col" class="text-end">Access</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($allUsers as $u): ?>
                <?php $isSelf = $u['id'] === $actingAdminId; ?>
                <tr>
                  <td class="fw-semibold">
                    <?= e($u['name']) ?>
                    <?php if ($isSelf): ?>
                      <span class="dv-doc-meta fw-normal ms-1">(You)</span>
                    <?php endif; ?>
                  </td>
                  <td><?= e($u['email']) ?></td>
                  <td class="text-nowrap">
                    <span class="dv-filetype-badge"><?= e(strtoupper($u['role'])) ?></span>
                  </td>
                  <td class="text-nowrap"><?= e(dv_admin_format_date($u['created_at'])) ?></td>
                  <td class="text-end text-nowrap">
                    <?php if ($isSelf): ?>
                      <span class="dv-category-pill">
                        <i class="bi bi-lock-fill" aria-hidden="true"></i>Protected
                      </span>
                    <?php else: ?>
                      <?php $nextRole = $u['role'] === 'admin' ? 'user' : 'admin'; ?>
                      <form method="post" action="<?= e(url('admin/dashboard.php')) ?>" class="m-0 d-inline">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="action" value="update_role">
                        <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                        <input type="hidden" name="role" value="<?= e($nextRole) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-primary">
                          <?= $nextRole === 'admin' ? 'Make admin' : 'Set as user' ?>
                        </button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </section>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
