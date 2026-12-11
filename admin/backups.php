<?php
declare(strict_types=1);

/** Administrator-only Backup & Restore Management Interface. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_admin();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed');
}

if ($method === 'POST') {
    if (!Csrf::validateRequest()) {
        flash('danger', 'Your session expired or the security token was invalid. Please try again.');
        redirect('admin/backups.php');
    }

    $action = is_string($_POST['action'] ?? null) ? trim($_POST['action']) : '';
    $file = is_string($_POST['file'] ?? null) ? trim($_POST['file']) : '';

    if (in_array($action, ['create_database', 'create_documents', 'create_complete'], true)) {
        $typeMap = [
            'create_database'  => 'database',
            'create_documents' => 'documents',
            'create_complete'  => 'complete',
        ];
        $res = BackupManager::createBackup($typeMap[$action]);
        if ($res['ok']) {
            flash(
                'success',
                ucfirst($res['type']) . ' backup created and verified: ' . $res['filename']
                . ' (' . Document::formatBytes($res['size']) . ').'
            );
        } else {
            flash('danger', (string) ($res['error'] ?? 'Could not create backup.'));
        }
        redirect('admin/backups.php');
    }

    if ($action === 'verify') {
        if (!BackupManager::isValidBackupFilename($file)) {
            flash('danger', 'Invalid backup filename.');
            redirect('admin/backups.php');
        }
        $res = BackupManager::verifyBackup($file);
        if ($res['ok']) {
            $count = is_array($res['manifest']) ? (int) ($res['manifest']['file_count'] ?? 0) : 0;
            flash('success', 'Integrity verified for ' . $file . ' (' . $count . ' files matched SHA-256 checksums).');
        } else {
            flash('danger', 'Verification failed for ' . $file . ': ' . (string) $res['error']);
        }
        redirect('admin/backups.php');
    }

    if ($action === 'delete') {
        if (!BackupManager::isValidBackupFilename($file)) {
            flash('danger', 'Invalid backup filename.');
            redirect('admin/backups.php');
        }
        $res = BackupManager::deleteBackup($file);
        if ($res['ok']) {
            flash('success', 'Backup ' . $file . ' was deleted.');
        } else {
            flash('danger', (string) ($res['error'] ?? 'Could not delete backup.'));
        }
        redirect('admin/backups.php');
    }

    if ($action === 'restore') {
        if (!BackupManager::isValidBackupFilename($file)) {
            flash('danger', 'Invalid backup filename.');
            redirect('admin/backups.php');
        }
        $confirmText = is_string($_POST['confirm_text'] ?? null) ? trim($_POST['confirm_text']) : '';
        $confirmCheck = ($_POST['confirm_ack'] ?? '') === '1';

        if ($confirmText !== 'RESTORE' || !$confirmCheck) {
            flash('warning', 'Restore cancelled. You must check the confirmation box and type RESTORE to proceed.');
            redirect('admin/backups.php');
        }

        $res = BackupManager::restoreBackup($file, true);
        if ($res['ok']) {
            $parts = [];
            if ($res['tables_restored'] > 0) {
                $parts[] = $res['rows_restored'] . ' database row' . ($res['rows_restored'] === 1 ? '' : 's') . ' across ' . $res['tables_restored'] . ' tables';
            }
            if ($res['files_restored'] > 0) {
                $parts[] = $res['files_restored'] . ' document file' . ($res['files_restored'] === 1 ? '' : 's');
            }
            $summary = $parts !== [] ? implode(' and ', $parts) : 'backup contents';
            flash(
                'success',
                'Restored ' . $summary . ' from ' . $file . '. Pre-restore safety backup saved: ' . $res['safety_backup'] . '.'
            );
        } else {
            flash('danger', (string) ($res['error'] ?? 'Restore failed.'));
        }
        redirect('admin/backups.php');
    }

    flash('danger', 'Unknown backup action.');
    redirect('admin/backups.php');
}

function dv_backup_type_label(string $type): string
{
    return match ($type) {
        'database'  => 'Database',
        'documents' => 'Documents',
        'complete'  => 'Complete',
        'safety'    => 'Safety',
        default     => ucfirst($type),
    };
}

function dv_backup_format_date(string $value): string
{
    try {
        return (new DateTimeImmutable($value))->format('M j, Y, g:i A');
    } catch (Throwable $e) {
        return $value;
    }
}

$backups = BackupManager::listBackups();
$totalBackupSize = 0;
foreach ($backups as $b) {
    $totalBackupSize += $b['size'];
}

$pageTitle = 'Backup & Restore';
$layout = 'app';
$activeNav = 'admin_backups';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">Backup &amp; restore</h1>
    <p class="dv-page-subtitle">Generate verified SHA-256 backups of the database and private document storage outside the webroot.</p>
  </div>
  <div class="dv-page-actions">
    <a class="btn btn-outline-primary" href="<?= e(url('admin/dashboard.php')) ?>">
      <i class="bi bi-bar-chart me-1" aria-hidden="true"></i>Admin dashboard
    </a>
  </div>
</div>

<!-- Backup generation cards -->
<section aria-label="Create backup" class="mb-4">
  <div class="row g-3">
    <div class="col-12 col-md-4">
      <div class="dv-card dv-stat-card">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Database backup</span>
          <span class="dv-stat-icon"><i class="bi bi-database-down" aria-hidden="true"></i></span>
        </div>
        <div>
          <p class="dv-stat-meta mb-3">Exports all 5 application tables as a verified JSON snapshot and SQL dump with SHA-256 manifest.</p>
          <form method="post" action="<?= e(url('admin/backups.php')) ?>" class="m-0">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="create_database">
            <button type="submit" class="btn btn-outline-primary btn-sm w-100">
              <i class="bi bi-database me-1" aria-hidden="true"></i>Generate database backup
            </button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-12 col-md-4">
      <div class="dv-card dv-stat-card">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Document backup</span>
          <span class="dv-stat-icon"><i class="bi bi-folder-symlink" aria-hidden="true"></i></span>
        </div>
        <div>
          <p class="dv-stat-meta mb-3">Archives the private document storage tree without modifying originals, preserving server filenames and checksums.</p>
          <form method="post" action="<?= e(url('admin/backups.php')) ?>" class="m-0">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="create_documents">
            <button type="submit" class="btn btn-outline-primary btn-sm w-100">
              <i class="bi bi-folder2-open me-1" aria-hidden="true"></i>Generate document backup
            </button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-12 col-md-4">
      <div class="dv-card dv-stat-card">
        <div class="dv-stat-top">
          <span class="dv-stat-label">Complete backup</span>
          <span class="dv-stat-icon dv-stat-icon-ok"><i class="bi bi-archive-fill" aria-hidden="true"></i></span>
        </div>
        <div>
          <p class="dv-stat-meta mb-3">Full point-in-time archive combining both the database and all private documents with integrity verification.</p>
          <form method="post" action="<?= e(url('admin/backups.php')) ?>" class="m-0">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="create_complete">
            <button type="submit" class="btn btn-primary btn-sm w-100">
              <i class="bi bi-shield-check me-1" aria-hidden="true"></i>Generate complete backup
            </button>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Available backups -->
<section class="dv-card mb-4" aria-labelledby="backups-list-heading">
  <div class="dv-card-header dv-card-header-row">
    <h2 class="h6 m-0" id="backups-list-heading">Available backups</h2>
    <span class="dv-doc-meta">
      <?= e((string) count($backups)) ?> <?= count($backups) === 1 ? 'archive' : 'archives' ?>
      &middot; <?= e(Document::formatBytes($totalBackupSize)) ?> total
    </span>
  </div>

  <?php if ($backups === []): ?>
    <div class="dv-empty">
      <i class="bi bi-archive" aria-hidden="true"></i>
      <p class="fw-semibold mb-1 text-body">No backups created yet</p>
      <p class="mb-0">Use the options above to generate your first verified database, document, or complete backup.</p>
    </div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table dv-table align-middle">
        <thead>
          <tr>
            <th scope="col">Backup archive</th>
            <th scope="col">Type</th>
            <th scope="col">Size</th>
            <th scope="col">Created</th>
            <th scope="col" class="text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($backups as $b): ?>
            <tr>
              <td>
                <div class="dv-doc-title"><?= e($b['filename']) ?></div>
                <?php if ($b['sha256'] !== ''): ?>
                  <div class="dv-doc-meta">SHA-256: <code><?= e(substr($b['sha256'], 0, 16)) ?>&hellip;</code></div>
                <?php endif; ?>
              </td>
              <td class="text-nowrap">
                <span class="dv-filetype-badge"><?= e(strtoupper(dv_backup_type_label($b['type']))) ?></span>
              </td>
              <td class="text-nowrap"><?= e(Document::formatBytes($b['size'])) ?></td>
              <td class="text-nowrap"><?= e(dv_backup_format_date($b['created_at'])) ?></td>
              <td class="text-end text-nowrap">
                <div class="dv-doc-actions">
                  <form method="post" action="<?= e(url('admin/backups.php')) ?>" class="m-0 d-inline">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="verify">
                    <input type="hidden" name="file" value="<?= e($b['filename']) ?>">
                    <button type="submit" class="btn btn-sm btn-outline-primary" title="Verify manifest and SHA-256 checksums">
                      <i class="bi bi-patch-check me-1" aria-hidden="true"></i>Verify
                    </button>
                  </form>
                  <a class="btn btn-sm btn-outline-primary"
                     href="<?= e(url('admin/backup_download.php?file=' . rawurlencode($b['filename']))) ?>">
                    <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                  </a>
                  <button type="button" class="btn btn-sm btn-outline-primary"
                          data-open-restore-modal
                          data-backup-file="<?= e($b['filename']) ?>"
                          data-backup-type="<?= e(dv_backup_type_label($b['type'])) ?>">
                    <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Restore
                  </button>
                  <form method="post" action="<?= e(url('admin/backups.php')) ?>" class="m-0 d-inline"
                        data-confirm-delete-backup data-backup-file="<?= e($b['filename']) ?>">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="file" value="<?= e($b['filename']) ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger">
                      <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete
                    </button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Restore safeguards note -->
<aside class="dv-card" aria-labelledby="restore-safeguards-heading">
  <div class="dv-card-header">
    <h2 class="h6 m-0" id="restore-safeguards-heading">Restore safeguards &amp; downtime notice</h2>
  </div>
  <div class="dv-card-body">
    <ul class="dv-upload-tips">
      <li><i class="bi bi-shield-check" aria-hidden="true"></i><span>Every archive is verified against its <code>manifest.json</code> and SHA-256 checksums before any restore begins. Corrupted or tampered archives are rejected.</span></li>
      <li><i class="bi bi-life-preserver" aria-hidden="true"></i><span>An automatic <strong>pre-restore safety backup</strong> (database + documents) is created immediately before overwriting existing data.</span></li>
      <li><i class="bi bi-lock" aria-hidden="true"></i><span>Restores strictly target the 5 DocVault tables via PDO prepared statements and the private document storage folder—application source code and configuration files are never overwritten.</span></li>
      <li><i class="bi bi-clock-history" aria-hidden="true"></i><span>Perform restores during a brief maintenance window while no users are actively uploading. Users may need to sign in again after a database restore.</span></li>
    </ul>
  </div>
</aside>

<!-- Restore Confirmation Modal -->
<div class="modal fade" id="restoreBackupModal" tabindex="-1" aria-labelledby="restoreBackupModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content dv-modal">
      <form method="post" action="<?= e(url('admin/backups.php')) ?>">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="restore">
        <input type="hidden" name="file" value="" data-restore-file-input>

        <div class="modal-header">
          <h2 class="modal-title h5" id="restoreBackupModalTitle">Confirm backup restore</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <p class="mb-2">You are about to restore <strong data-restore-file-label></strong> (<span data-restore-type-label></span>).</p>
          <p class="dv-doc-meta mb-3">A pre-restore safety backup will be created automatically before existing database records or stored files are overwritten.</p>

          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" value="1" id="confirmAck" name="confirm_ack" required>
            <label class="form-check-label" for="confirmAck">
              I understand this will overwrite current data with the selected backup.
            </label>
          </div>

          <div>
            <label class="form-label" for="confirmText">Type <code>RESTORE</code> to confirm</label>
            <input type="text" class="form-control" id="confirmText" name="confirm_text"
                   autocomplete="off" placeholder="RESTORE" required>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-danger">
            <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Restore backup
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteBackupModal" tabindex="-1" aria-labelledby="deleteBackupModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content dv-modal">
      <div class="modal-header">
        <h2 class="modal-title h5" id="deleteBackupModalTitle">Delete backup archive?</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="mb-0">The backup archive <strong data-delete-backup-label></strong> will be permanently deleted.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-danger" data-delete-backup-confirm>
          <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete backup
        </button>
      </div>
    </div>
  </div>
</div>
<?php
$extraScripts = <<<'HTML'
<script>
(() => {
  'use strict';
  if (!window.bootstrap) { return; }

  const restoreEl = document.getElementById('restoreBackupModal');
  if (restoreEl) {
    const restoreModal = bootstrap.Modal.getOrCreateInstance(restoreEl);
    const fileInput = restoreEl.querySelector('[data-restore-file-input]');
    const fileLabel = restoreEl.querySelector('[data-restore-file-label]');
    const typeLabel = restoreEl.querySelector('[data-restore-type-label]');
    const confirmInput = restoreEl.querySelector('#confirmText');
    const confirmAck = restoreEl.querySelector('#confirmAck');

    document.querySelectorAll('[data-open-restore-modal]').forEach((btn) => {
      btn.addEventListener('click', () => {
        if (fileInput) { fileInput.value = btn.dataset.backupFile || ''; }
        if (fileLabel) { fileLabel.textContent = btn.dataset.backupFile || ''; }
        if (typeLabel) { typeLabel.textContent = btn.dataset.backupType || ''; }
        if (confirmInput) { confirmInput.value = ''; }
        if (confirmAck) { confirmAck.checked = false; }
        restoreModal.show();
      });
    });
  }

  const deleteEl = document.getElementById('deleteBackupModal');
  if (deleteEl) {
    const deleteModal = bootstrap.Modal.getOrCreateInstance(deleteEl);
    const delLabel = deleteEl.querySelector('[data-delete-backup-label]');
    const delBtn = deleteEl.querySelector('[data-delete-backup-confirm]');
    let pendingForm = null;

    document.querySelectorAll('form[data-confirm-delete-backup]').forEach((form) => {
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        pendingForm = form;
        if (delLabel) { delLabel.textContent = form.dataset.backupFile || 'this backup'; }
        deleteModal.show();
      });
    });

    if (delBtn) {
      delBtn.addEventListener('click', () => {
        if (!pendingForm) { return; }
        delBtn.disabled = true;
        pendingForm.submit();
      });
    }

    deleteEl.addEventListener('hidden.bs.modal', () => {
      pendingForm = null;
      if (delBtn) { delBtn.disabled = false; }
    });
  }
})();
</script>
HTML;
require BASE_PATH . '/includes/footer.php';
