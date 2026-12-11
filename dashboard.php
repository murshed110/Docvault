<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_auth();

$currentUser = Auth::user();
$userId = Auth::id();
if ($currentUser === null || $userId === null) {
    redirect('login.php');
}

/** Format byte counts into a compact human-readable size. */
function dv_dashboard_format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    $unitIndex = 0;
    while ($value >= 1024 && $unitIndex < count($units) - 1) {
        $value /= 1024;
        $unitIndex++;
    }
    return number_format($value, $value >= 10 ? 0 : 1) . ' ' . $units[$unitIndex];
}

/** Format a MySQL DATE or TIMESTAMP string safely for display. */
function dv_dashboard_format_datetime(?string $value, string $format = 'M j, Y'): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($value))->format($format);
    } catch (Throwable $e) {
        return $value;
    }
}

/**
 * Determine document expiry badge metadata using the same date boundaries as SQL counts.
 *
 * @return array{class: string, icon: string, label: string}
 */
function dv_dashboard_expiry_badge(?string $expiryDate, string $today, string $warningEnd): array
{
    if ($expiryDate === null || $expiryDate === '') {
        return ['class' => 'dv-badge-valid', 'icon' => 'bi-check-circle-fill', 'label' => 'Valid'];
    }
    if ($expiryDate < $today) {
        return ['class' => 'dv-badge-expired', 'icon' => 'bi-exclamation-octagon-fill', 'label' => 'Expired'];
    }
    if ($expiryDate <= $warningEnd) {
        return ['class' => 'dv-badge-soon', 'icon' => 'bi-clock-fill', 'label' => 'Expiring soon'];
    }
    return ['class' => 'dv-badge-valid', 'icon' => 'bi-check-circle-fill', 'label' => 'Valid'];
}

/**
 * Map a document_activity action string to an icon, label, and accent class.
 *
 * @return array{label: string, icon: string, iconClass: string}
 */
function dv_dashboard_activity_meta(string $action): array
{
    return match (strtolower(trim($action))) {
        'upload'   => ['label' => 'Uploaded document',   'icon' => 'bi-cloud-arrow-up', 'iconClass' => 'dv-activity-icon-ok'],
        'update'   => ['label' => 'Updated document',    'icon' => 'bi-pencil-square',  'iconClass' => ''],
        'download' => ['label' => 'Downloaded document', 'icon' => 'bi-download',       'iconClass' => ''],
        'delete'   => ['label' => 'Deleted document',    'icon' => 'bi-trash',          'iconClass' => 'dv-activity-icon-bad'],
        default    => ['label' => ucfirst($action !== '' ? $action : 'Activity'), 'icon' => 'bi-clock-history', 'iconClass' => ''],
    };
}

$warningDays = max(0, (int) config('expiry_warning_days', 30));
$todayDate = new DateTimeImmutable('today');
$today = $todayDate->format('Y-m-d');
$warningEnd = $todayDate->modify('+' . $warningDays . ' days')->format('Y-m-d');

$pdo = Database::connection();

$docStatsStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_documents,
        COALESCE(SUM(CASE WHEN expiry_date IS NULL OR expiry_date > :warn_end_valid THEN 1 ELSE 0 END), 0) AS valid_documents,
        COALESCE(SUM(CASE WHEN expiry_date IS NOT NULL AND expiry_date >= :today_soon AND expiry_date <= :warn_end_soon THEN 1 ELSE 0 END), 0) AS expiring_soon_documents,
        COALESCE(SUM(CASE WHEN expiry_date IS NOT NULL AND expiry_date < :today_expired THEN 1 ELSE 0 END), 0) AS expired_documents
     FROM documents
     WHERE user_id = :user_id'
);
$docStatsStmt->bindValue(':warn_end_valid', $warningEnd);
$docStatsStmt->bindValue(':today_soon', $today);
$docStatsStmt->bindValue(':warn_end_soon', $warningEnd);
$docStatsStmt->bindValue(':today_expired', $today);
$docStatsStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
$docStatsStmt->execute();
$docStats = $docStatsStmt->fetch() ?: [];

$totalDocuments = (int) ($docStats['total_documents'] ?? 0);
$validDocuments = (int) ($docStats['valid_documents'] ?? 0);
$expiringSoonDocuments = (int) ($docStats['expiring_soon_documents'] ?? 0);
$expiredDocuments = (int) ($docStats['expired_documents'] ?? 0);

$catStmt = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE user_id = :user_id');
$catStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
$catStmt->execute();
$totalCategories = (int) $catStmt->fetchColumn();

$notifStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND status = :status'
);
$notifStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
$notifStmt->bindValue(':status', 'unread');
$notifStmt->execute();
$unreadNotifications = (int) $notifStmt->fetchColumn();

$recentDocsStmt = $pdo->prepare(
    'SELECT d.id, d.title, d.person_name, d.original_filename, d.file_type, d.file_size,
            d.expiry_date, d.created_at, c.name AS category_name
     FROM documents d
     LEFT JOIN categories c ON c.id = d.category_id AND c.user_id = d.user_id
     WHERE d.user_id = :user_id
     ORDER BY d.created_at DESC, d.id DESC
     LIMIT 5'
);
$recentDocsStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
$recentDocsStmt->execute();
$recentDocuments = $recentDocsStmt->fetchAll();

$activityStmt = $pdo->prepare(
    'SELECT a.id, a.document_id, a.action, a.details, a.created_at, d.title AS document_title
     FROM document_activity a
     LEFT JOIN documents d ON d.id = a.document_id AND d.user_id = a.user_id
     WHERE a.user_id = :user_id
     ORDER BY a.created_at DESC, a.id DESC
     LIMIT 6'
);
$activityStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
$activityStmt->execute();
$recentActivity = $activityStmt->fetchAll();

$hasDocumentViewPage = is_file(BASE_PATH . '/documents/view.php');

$pageTitle = 'Dashboard';
$layout = 'app';
$activeNav = 'dashboard';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">Welcome back, <?= e($currentUser['name']) ?></h1>
    <p class="dv-page-subtitle">Here is an overview of your private document vault and renewal status.</p>
  </div>
  <div class="dv-page-actions">
    <a class="btn btn-primary" href="<?= e(url('documents/add.php')) ?>">
      <i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>Upload document
    </a>
    <a class="btn btn-outline-primary" href="<?= e(url('categories/index.php')) ?>">
      <i class="bi bi-tags me-1" aria-hidden="true"></i>Categories
    </a>
  </div>
</div>

<?php if ($expiredDocuments > 0 || $expiringSoonDocuments > 0 || $unreadNotifications > 0): ?>
  <div class="dv-alert-banner" role="status">
    <div class="dv-alert-banner-text">
      <i class="bi bi-bell-fill" aria-hidden="true"></i>
      <span>
        <?php
        $parts = [];
        if ($expiredDocuments > 0) {
            $parts[] = $expiredDocuments . ' expired ' . ($expiredDocuments === 1 ? 'document' : 'documents');
        }
        if ($expiringSoonDocuments > 0) {
            $parts[] = $expiringSoonDocuments . ' expiring within ' . $warningDays . ' days';
        }
        if ($unreadNotifications > 0) {
            $parts[] = $unreadNotifications . ' unread ' . ($unreadNotifications === 1 ? 'notification' : 'notifications');
        }
        echo e('Attention needed: ' . implode(', ', $parts) . '.');
        ?>
      </span>
    </div>
    <?php
    $reviewUrl = $expiredDocuments > 0
        ? 'documents/index.php?status=expired'
        : ($expiringSoonDocuments > 0 ? 'documents/index.php?status=expiring_soon' : 'documents/index.php');
    ?>
    <a class="btn btn-sm btn-outline-primary" href="<?= e(url($reviewUrl)) ?>">Review documents</a>
  </div>
<?php endif; ?>

<section aria-label="Vault summary" class="mb-4">
  <div class="row g-3">
    <div class="col-12 col-sm-6 col-lg-4">
      <a class="dv-card dv-stat-card" href="<?= e(url('documents/index.php')) ?>">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Total documents</span>
          <span class="dv-stat-icon"><i class="bi bi-folder2-open" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $totalDocuments) ?></div>
          <div class="dv-stat-meta">Stored privately in your vault</div>
        </div>
      </a>
    </div>

    <div class="col-12 col-sm-6 col-lg-4">
      <a class="dv-card dv-stat-card" href="<?= e(url('documents/index.php?status=valid')) ?>">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Valid documents</span>
          <span class="dv-stat-icon dv-stat-icon-ok"><i class="bi bi-check-circle-fill" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $validDocuments) ?></div>
          <div class="dv-stat-meta">No expiry or beyond <?= e((string) $warningDays) ?> days</div>
        </div>
      </a>
    </div>

    <div class="col-12 col-sm-6 col-lg-4">
      <a class="dv-card dv-stat-card" href="<?= e(url('documents/index.php?status=expiring_soon')) ?>">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Expiring soon</span>
          <span class="dv-stat-icon dv-stat-icon-soon"><i class="bi bi-clock-fill" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $expiringSoonDocuments) ?></div>
          <div class="dv-stat-meta">Within the next <?= e((string) $warningDays) ?> days</div>
        </div>
      </a>
    </div>

    <div class="col-12 col-sm-6 col-lg-4">
      <a class="dv-card dv-stat-card" href="<?= e(url('documents/index.php?status=expired')) ?>">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Expired documents</span>
          <span class="dv-stat-icon dv-stat-icon-bad"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $expiredDocuments) ?></div>
          <div class="dv-stat-meta">Past expiry date</div>
        </div>
      </a>
    </div>

    <div class="col-12 col-sm-6 col-lg-4">
      <a class="dv-card dv-stat-card" href="<?= e(url('categories/index.php')) ?>">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Total categories</span>
          <span class="dv-stat-icon"><i class="bi bi-tags" aria-hidden="true"></i></span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $totalCategories) ?></div>
          <div class="dv-stat-meta">Organise household paperwork</div>
        </div>
      </a>
    </div>

    <div class="col-12 col-sm-6 col-lg-4">
      <a class="dv-card dv-stat-card" href="<?= e(url('notifications.php')) ?>">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Unread notifications</span>
          <span class="dv-stat-icon <?= $unreadNotifications > 0 ? 'dv-stat-icon-soon' : '' ?>">
            <i class="bi bi-bell" aria-hidden="true"></i>
          </span>
        </div>
        <div>
          <div class="dv-stat-value"><?= e((string) $unreadNotifications) ?></div>
          <div class="dv-stat-meta"><?= $unreadNotifications === 0 ? 'All caught up' : 'Pending expiry alerts' ?></div>
        </div>
      </a>
    </div>
  </div>
</section>

<div class="row g-4">
  <section class="col-12 col-xl-7" aria-labelledby="recent-docs-heading">
    <div class="dv-card h-100">
      <div class="dv-card-header dv-card-header-row">
        <h2 class="h6 m-0" id="recent-docs-heading">Recent documents</h2>
        <a class="dv-card-header-link" href="<?= e(url('documents/index.php')) ?>">View all</a>
      </div>

      <?php if ($recentDocuments === []): ?>
        <div class="dv-empty">
          <i class="bi bi-folder2-open" aria-hidden="true"></i>
          <p class="fw-semibold mb-1 text-body">No documents uploaded yet</p>
          <p class="mb-3">Add your first ID, policy, or certificate to start tracking expiry dates.</p>
          <div class="d-flex flex-wrap justify-content-center gap-2">
            <a class="btn btn-primary btn-sm" href="<?= e(url('documents/add.php')) ?>">
              <i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>Upload document
            </a>
            <a class="btn btn-outline-primary btn-sm" href="<?= e(url('categories/index.php')) ?>">
              <i class="bi bi-tags me-1" aria-hidden="true"></i>Create category
            </a>
          </div>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table dv-table align-middle">
            <thead>
              <tr>
                <th scope="col">Document</th>
                <th scope="col">Category</th>
                <th scope="col">Expiry</th>
                <th scope="col">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($recentDocuments as $doc): ?>
                <?php
                $badge = dv_dashboard_expiry_badge(
                    $doc['expiry_date'] !== null ? (string) $doc['expiry_date'] : null,
                    $today,
                    $warningEnd
                );
                $expiryDisplay = $doc['expiry_date'] !== null && $doc['expiry_date'] !== ''
                    ? dv_dashboard_format_datetime((string) $doc['expiry_date'], 'M j, Y')
                    : 'No expiry';
                $sizeDisplay = dv_dashboard_format_bytes((int) $doc['file_size']);
                $personName = trim((string) ($doc['person_name'] ?? ''));
                ?>
                <tr>
                  <td>
                    <?php if ($hasDocumentViewPage): ?>
                      <a class="dv-doc-title" href="<?= e(url('documents/view.php?id=' . (int) $doc['id'])) ?>">
                        <?= e($doc['title']) ?>
                      </a>
                    <?php else: ?>
                      <span class="dv-doc-title"><?= e($doc['title']) ?></span>
                    <?php endif; ?>
                    <div class="dv-doc-meta">
                      <?= $personName !== '' ? e($personName) . ' &middot; ' : '' ?>
                      <?= e($doc['original_filename']) ?> (<?= e($sizeDisplay) ?>)
                    </div>
                  </td>
                  <td>
                    <?php if ($doc['category_name'] !== null && $doc['category_name'] !== ''): ?>
                      <span class="dv-category-pill"><?= e($doc['category_name']) ?></span>
                    <?php else: ?>
                      <span class="dv-doc-meta">Uncategorised</span>
                    <?php endif; ?>
                  </td>
                  <td class="text-nowrap"><?= e($expiryDisplay) ?></td>
                  <td class="text-nowrap">
                    <span class="dv-badge <?= e($badge['class']) ?>">
                      <i class="bi <?= e($badge['icon']) ?>" aria-hidden="true"></i><?= e($badge['label']) ?>
                    </span>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <section class="col-12 col-xl-5" aria-labelledby="recent-activity-heading">
    <div class="dv-card h-100">
      <div class="dv-card-header dv-card-header-row">
        <h2 class="h6 m-0" id="recent-activity-heading">Recent activity</h2>
        <a class="dv-card-header-link" href="<?= e(url('documents/index.php')) ?>">My documents</a>
      </div>

      <?php if ($recentActivity === []): ?>
        <div class="dv-empty">
          <i class="bi bi-clock-history" aria-hidden="true"></i>
          <p class="fw-semibold mb-1 text-body">No activity recorded yet</p>
          <p class="mb-3">Uploads, updates, downloads, and deletions for your vault will appear here.</p>
          <a class="btn btn-outline-primary btn-sm" href="<?= e(url('documents/add.php')) ?>">
            <i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>Upload document
          </a>
        </div>
      <?php else: ?>
        <ul class="dv-activity-list">
          <?php foreach ($recentActivity as $item): ?>
            <?php
            $meta = dv_dashboard_activity_meta((string) $item['action']);
            $docTitle = trim((string) ($item['document_title'] ?? ''));
            $details = trim((string) ($item['details'] ?? ''));
            $subject = $docTitle !== '' ? $docTitle : ($details !== '' ? $details : 'Document');
            $timestamp = dv_dashboard_format_datetime((string) $item['created_at'], 'M j, Y, g:i A');
            ?>
            <li class="dv-activity-item">
              <span class="dv-activity-icon <?= e($meta['iconClass']) ?>">
                <i class="bi <?= e($meta['icon']) ?>" aria-hidden="true"></i>
              </span>
              <div class="dv-activity-body">
                <div class="dv-activity-title">
                  <?= e($meta['label']) ?>: <strong><?= e($subject) ?></strong>
                </div>
                <div class="dv-activity-meta">
                  <?php if ($docTitle !== '' && $details !== '' && $details !== $docTitle): ?>
                    <?= e($details) ?> &middot;
                  <?php endif; ?>
                  <?= e($timestamp) ?>
                </div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
