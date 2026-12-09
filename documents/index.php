<?php
declare(strict_types=1);

/** My documents: list, search, filter by category, download, and delete user-owned documents. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_auth();

$userId = Auth::id();
if ($userId === null) {
    redirect('login.php');
}

function dv_docs_format_date(?string $value, string $format = 'M j, Y'): string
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
 * @return array{class: string, icon: string, label: string}
 */
function dv_docs_expiry_badge(?string $expiryDate, string $today, string $warningEnd): array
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

$categories = Category::allForUser($userId);
$categoryIds = array_column($categories, 'id');
$personNames = Document::personNamesForUser($userId);

$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$rawCategory = is_string($_GET['category'] ?? null) ? trim($_GET['category']) : '';
$selectedPerson = is_string($_GET['person'] ?? null) ? trim($_GET['person']) : '';
$rawStatus = is_string($_GET['status'] ?? null) ? strtolower(trim($_GET['status'])) : '';
$selectedStatus = in_array($rawStatus, ['valid', 'expiring_soon', 'expired'], true) ? $rawStatus : '';

$selectedCategory = '';
$filterCategoryId = null;
$uncategorisedOnly = false;

if ($rawCategory === 'uncategorised') {
    $selectedCategory = 'uncategorised';
    $uncategorisedOnly = true;
} elseif ($rawCategory !== '') {
    $parsedCat = filter_var($rawCategory, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($parsedCat !== false && in_array($parsedCat, $categoryIds, true)) {
        $selectedCategory = (string) $parsedCat;
        $filterCategoryId = $parsedCat;
    }
}

$hasFilters = $search !== '' || $selectedCategory !== '' || $selectedPerson !== '' || $selectedStatus !== '';
$totalDocumentCount = Document::countForUser($userId);
$documents = Document::listForUser(
    $userId,
    $search,
    $filterCategoryId,
    $uncategorisedOnly,
    $selectedPerson !== '' ? $selectedPerson : null,
    $selectedStatus !== '' ? $selectedStatus : null
);
$shownCount = count($documents);

$warningDays = max(0, (int) config('expiry_warning_days', 30));
$todayDate = new DateTimeImmutable('today');
$today = $todayDate->format('Y-m-d');
$warningEnd = $todayDate->modify('+' . $warningDays . ' days')->format('Y-m-d');

$pageTitle = 'My documents';
$layout = 'app';
$activeNav = 'documents';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">My documents</h1>
    <p class="dv-page-subtitle">Search, filter, download, and manage the files stored privately in your vault.</p>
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

<section class="dv-card mb-4" aria-label="Search and filter documents">
  <div class="dv-card-body">
    <form method="get" action="<?= e(url('documents/index.php')) ?>" class="row g-3 align-items-end">
      <div class="col-12 col-md-6 col-xl-3">
        <label class="form-label" for="doc-search">Search by document name</label>
        <div class="input-group">
          <span class="input-group-text dv-input-addon"><i class="bi bi-search" aria-hidden="true"></i></span>
          <input type="search" class="form-control" id="doc-search" name="q"
                 value="<?= e($search) ?>" maxlength="<?= Document::TITLE_MAX_LENGTH ?>"
                 placeholder="e.g. Passport, Lease...">
        </div>
      </div>

      <div class="col-12 col-sm-6 col-md-6 col-xl-3">
        <label class="form-label" for="doc-category">Category</label>
        <select class="form-select" id="doc-category" name="category">
          <option value="">All categories</option>
          <option value="uncategorised"<?= $selectedCategory === 'uncategorised' ? ' selected' : '' ?>>Uncategorised</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= $cat['id'] ?>"<?= $selectedCategory === (string) $cat['id'] ? ' selected' : '' ?>>
              <?= e($cat['name']) ?> (<?= e((string) $cat['document_count']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12 col-sm-6 col-md-4 col-xl-2">
        <label class="form-label" for="doc-person">Family member</label>
        <select class="form-select" id="doc-person" name="person">
          <option value="">All members</option>
          <?php foreach ($personNames as $pName): ?>
            <option value="<?= e($pName) ?>"<?= $selectedPerson === $pName ? ' selected' : '' ?>>
              <?= e($pName) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12 col-sm-6 col-md-4 col-xl-2">
        <label class="form-label" for="doc-status">Status</label>
        <select class="form-select" id="doc-status" name="status">
          <option value="">All statuses</option>
          <option value="valid"<?= $selectedStatus === 'valid' ? ' selected' : '' ?>>Valid</option>
          <option value="expiring_soon"<?= $selectedStatus === 'expiring_soon' ? ' selected' : '' ?>>Expiring soon</option>
          <option value="expired"<?= $selectedStatus === 'expired' ? ' selected' : '' ?>>Expired</option>
        </select>
      </div>

      <div class="col-12 col-sm-6 col-md-4 col-xl-2 d-flex gap-2">
        <button type="submit" class="btn btn-primary flex-grow-1">
          <i class="bi bi-funnel me-1" aria-hidden="true"></i>Apply
        </button>
        <?php if ($hasFilters): ?>
          <a class="btn btn-outline-primary" href="<?= e(url('documents/index.php')) ?>">Reset</a>
        <?php endif; ?>
      </div>
    </form>
  </div>
</section>

<section class="dv-card" aria-labelledby="documents-list-heading">
  <div class="dv-card-header dv-card-header-row">
    <h2 class="h6 m-0" id="documents-list-heading">Vault documents</h2>
    <span class="dv-doc-meta">
      <?php if ($hasFilters): ?>
        Showing <?= e((string) $shownCount) ?> of <?= e((string) $totalDocumentCount) ?>
        <?= $totalDocumentCount === 1 ? 'document' : 'documents' ?>
      <?php else: ?>
        <?= e((string) $totalDocumentCount) ?> <?= $totalDocumentCount === 1 ? 'document' : 'documents' ?>
      <?php endif; ?>
    </span>
  </div>

  <?php if ($totalDocumentCount === 0): ?>
    <div class="dv-empty">
      <i class="bi bi-folder2-open" aria-hidden="true"></i>
      <p class="fw-semibold mb-1 text-body">Your vault has no documents yet</p>
      <p class="mb-3">Upload PDFs, images, or Word documents to keep important personal and family records safe.</p>
      <div class="d-flex flex-wrap justify-content-center gap-2">
        <a class="btn btn-primary btn-sm" href="<?= e(url('documents/add.php')) ?>">
          <i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>Upload your first document
        </a>
        <a class="btn btn-outline-primary btn-sm" href="<?= e(url('categories/index.php')) ?>">
          <i class="bi bi-tags me-1" aria-hidden="true"></i>Manage categories
        </a>
      </div>
    </div>
  <?php elseif ($documents === []): ?>
    <div class="dv-empty">
      <i class="bi bi-search" aria-hidden="true"></i>
      <p class="fw-semibold mb-1 text-body">No matching documents found</p>
      <p class="mb-3">Try a different document name or clear your active category filter.</p>
      <a class="btn btn-outline-primary btn-sm" href="<?= e(url('documents/index.php')) ?>">
        <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Clear filters
      </a>
    </div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table dv-table align-middle">
        <thead>
          <tr>
            <th scope="col">Document</th>
            <th scope="col">Category</th>
            <th scope="col">Type</th>
            <th scope="col">Size</th>
            <th scope="col">Uploaded</th>
            <th scope="col">Status</th>
            <th scope="col" class="text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($documents as $doc): ?>
            <?php
            $docId = (int) $doc['id'];
            $typeLabel = Document::fileTypeLabel((string) $doc['file_type'], (string) $doc['original_filename']);
            $sizeDisplay = Document::formatBytes((int) $doc['file_size']);
            $uploadedDisplay = dv_docs_format_date((string) $doc['created_at']);
            $personName = trim((string) ($doc['person_name'] ?? ''));
            $expiryDate = $doc['expiry_date'] !== null && $doc['expiry_date'] !== '' ? (string) $doc['expiry_date'] : null;
            $badge = dv_docs_expiry_badge($expiryDate, $today, $warningEnd);
            ?>
            <tr>
              <td>
                <a class="dv-doc-title" href="<?= e(url('documents/view.php?id=' . $docId)) ?>">
                  <?= e($doc['title']) ?>
                </a>
                <div class="dv-doc-meta">
                  <?= $personName !== '' ? e($personName) . ' &middot; ' : '' ?>
                  <?= e($doc['original_filename']) ?>
                </div>
              </td>
              <td>
                <?php if ($doc['category_name'] !== null && $doc['category_name'] !== ''): ?>
                  <span class="dv-category-pill"><?= e($doc['category_name']) ?></span>
                <?php else: ?>
                  <span class="dv-doc-meta">Uncategorised</span>
                <?php endif; ?>
              </td>
              <td class="text-nowrap">
                <span class="dv-filetype-badge"><?= e($typeLabel) ?></span>
              </td>
              <td class="text-nowrap"><?= e($sizeDisplay) ?></td>
              <td class="text-nowrap">
                <div><?= e($uploadedDisplay) ?></div>
                <?php if ($expiryDate !== null): ?>
                  <div class="dv-doc-meta">Exp: <?= e(dv_docs_format_date($expiryDate)) ?></div>
                <?php endif; ?>
              </td>
              <td class="text-nowrap">
                <span class="dv-badge <?= e($badge['class']) ?>">
                  <i class="bi <?= e($badge['icon']) ?>" aria-hidden="true"></i><?= e($badge['label']) ?>
                </span>
              </td>
              <td class="text-end text-nowrap">
                <div class="dv-doc-actions">
                  <a class="btn btn-sm btn-outline-primary"
                     href="<?= e(url('documents/view.php?id=' . $docId)) ?>"
                     aria-label="Preview <?= e($doc['title']) ?>">
                    <i class="bi bi-eye me-1" aria-hidden="true"></i>Preview
                  </a>
                  <a class="btn btn-sm btn-outline-primary"
                     href="<?= e(url('documents/edit.php?id=' . $docId)) ?>"
                     aria-label="Edit <?= e($doc['title']) ?>">
                    <i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit
                  </a>
                  <a class="btn btn-sm btn-outline-primary"
                     href="<?= e(url('documents/download.php?id=' . $docId)) ?>"
                     aria-label="Download <?= e($doc['title']) ?>">
                    <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                  </a>
                  <form method="post" action="<?= e(url('documents/delete.php')) ?>" class="m-0 d-inline"
                        data-confirm-delete-doc data-document-title="<?= e($doc['title']) ?>">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="id" value="<?= $docId ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger"
                            aria-label="Delete <?= e($doc['title']) ?>">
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

<div class="modal fade" id="deleteDocumentModal" tabindex="-1" aria-labelledby="deleteDocumentModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content dv-modal">
      <div class="modal-header">
        <h2 class="modal-title h5" id="deleteDocumentModalTitle">Delete document?</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="mb-0">The document <strong data-delete-doc-title></strong> and its stored file will be permanently deleted. Activity history will be kept.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-danger" data-delete-doc-confirm>
          <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete document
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

  const modalEl = document.getElementById('deleteDocumentModal');
  if (!modalEl || !window.bootstrap) { return; }
  const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
  const titleEl = modalEl.querySelector('[data-delete-doc-title]');
  const confirmBtn = modalEl.querySelector('[data-delete-doc-confirm]');
  let pendingForm = null;

  document.querySelectorAll('form[data-confirm-delete-doc]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      pendingForm = form;
      titleEl.textContent = form.dataset.documentTitle || 'this document';
      modal.show();
    });
  });

  confirmBtn.addEventListener('click', () => {
    if (!pendingForm) { return; }
    confirmBtn.disabled = true;
    pendingForm.submit();
  });

  modalEl.addEventListener('hidden.bs.modal', () => {
    pendingForm = null;
    confirmBtn.disabled = false;
  });
})();
</script>
HTML;
require BASE_PATH . '/includes/footer.php';
