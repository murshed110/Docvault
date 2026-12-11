<?php
declare(strict_types=1);

/** My documents: list, search, filter, sort, paginate, preview, edit, download, and delete user-owned documents. */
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

/**
 * Build a documents/index.php URL preserving active query parameters with optional overrides.
 *
 * @param array<string, string|int|null> $baseParams
 * @param array<string, string|int|null> $overrides
 */
function dv_docs_query_url(array $baseParams, array $overrides = []): string
{
    $merged = array_merge($baseParams, $overrides);
    $clean = [];
    foreach ($merged as $key => $val) {
        if ($val === null || $val === '') {
            continue;
        }
        if ($key === 'page' && (int) $val <= 1) {
            continue;
        }
        if ($key === 'sort' && $val === Document::DEFAULT_SORT) {
            continue;
        }
        if ($key === 'per_page' && (int) $val === Document::DEFAULT_PAGE_SIZE) {
            continue;
        }
        $clean[$key] = (string) $val;
    }
    $qs = http_build_query($clean);
    return url('documents/index.php' . ($qs !== '' ? '?' . $qs : ''));
}

/**
 * Compute windowed page numbers with null representing an ellipsis gap.
 *
 * @return array<int, int|null>
 */
function dv_docs_page_window(int $current, int $total): array
{
    if ($total <= 7) {
        return range(1, $total);
    }

    $pages = [1];
    $start = max(2, $current - 1);
    $end = min($total - 1, $current + 1);

    if ($start > 2) {
        $pages[] = null;
    }
    for ($p = $start; $p <= $end; $p++) {
        $pages[] = $p;
    }
    if ($end < $total - 1) {
        $pages[] = null;
    }
    $pages[] = $total;

    return $pages;
}

$categories = Category::allForUser($userId);
$categoryMap = [];
foreach ($categories as $cat) {
    $categoryMap[$cat['id']] = $cat['name'];
}
$personNames = Document::personNamesForUser($userId);
$sortOptions = Document::sortOptions();

$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$rawCategory = is_string($_GET['category'] ?? null) ? trim($_GET['category']) : '';
$selectedPerson = is_string($_GET['person'] ?? null) ? trim($_GET['person']) : '';
$rawStatus = is_string($_GET['status'] ?? null) ? strtolower(trim($_GET['status'])) : '';
$selectedStatus = in_array($rawStatus, ['valid', 'expiring_soon', 'expired'], true) ? $rawStatus : '';
$selectedSort = Document::normalizeSort(is_string($_GET['sort'] ?? null) ? $_GET['sort'] : null);
$selectedPerPage = Document::normalizePageSize($_GET['per_page'] ?? null);
$requestedPage = Document::normalizePage($_GET['page'] ?? null);

$selectedCategory = '';
$filterCategoryId = null;
$uncategorisedOnly = false;

if ($rawCategory === 'uncategorised') {
    $selectedCategory = 'uncategorised';
    $uncategorisedOnly = true;
} elseif ($rawCategory !== '') {
    $parsedCat = filter_var($rawCategory, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($parsedCat !== false && isset($categoryMap[$parsedCat])) {
        $selectedCategory = (string) $parsedCat;
        $filterCategoryId = $parsedCat;
    }
}

$hasFilters = $search !== '' || $selectedCategory !== '' || $selectedPerson !== '' || $selectedStatus !== '';
$hasToolbarOverrides = $hasFilters || $selectedSort !== Document::DEFAULT_SORT || $selectedPerPage !== Document::DEFAULT_PAGE_SIZE;

$totalDocumentCount = Document::countForUser($userId);
$pagination = Document::paginateForUser(
    $userId,
    $search,
    $filterCategoryId,
    $uncategorisedOnly,
    $selectedPerson !== '' ? $selectedPerson : null,
    $selectedStatus !== '' ? $selectedStatus : null,
    $selectedSort,
    $requestedPage,
    $selectedPerPage
);

$documents = $pagination['items'];
$matchingCount = $pagination['total'];
$currentPage = $pagination['page'];
$totalPages = $pagination['total_pages'];
$rangeFrom = $pagination['from'];
$rangeTo = $pagination['to'];

$baseQueryParams = [
    'q'        => $search,
    'category' => $selectedCategory,
    'person'   => $selectedPerson,
    'status'   => $selectedStatus,
    'sort'     => $selectedSort,
    'per_page' => $selectedPerPage,
];

$statusLabels = [
    'valid'         => 'Valid',
    'expiring_soon' => 'Expiring soon',
    'expired'       => 'Expired',
];

$activeChips = [];
if ($search !== '') {
    $activeChips[] = ['label' => 'Search: "' . $search . '"', 'remove_url' => dv_docs_query_url($baseQueryParams, ['q' => null, 'page' => 1])];
}
if ($selectedCategory !== '') {
    $catLabel = $selectedCategory === 'uncategorised' ? 'Uncategorised' : ($categoryMap[(int) $selectedCategory] ?? 'Category');
    $activeChips[] = ['label' => 'Category: ' . $catLabel, 'remove_url' => dv_docs_query_url($baseQueryParams, ['category' => null, 'page' => 1])];
}
if ($selectedPerson !== '') {
    $activeChips[] = ['label' => 'Member: ' . $selectedPerson, 'remove_url' => dv_docs_query_url($baseQueryParams, ['person' => null, 'page' => 1])];
}
if ($selectedStatus !== '') {
    $activeChips[] = ['label' => 'Status: ' . ($statusLabels[$selectedStatus] ?? $selectedStatus), 'remove_url' => dv_docs_query_url($baseQueryParams, ['status' => null, 'page' => 1])];
}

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
    <p class="dv-page-subtitle">Search, filter, sort, preview, and manage the files stored privately in your vault.</p>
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

<section class="dv-card mb-4" aria-label="Search, filter, and sort documents">
  <div class="dv-card-body">
    <form method="get" action="<?= e(url('documents/index.php')) ?>" class="row g-3 align-items-end">
      <div class="col-12 col-md-6 col-xl-4">
        <label class="form-label" for="doc-search">Search title or family member</label>
        <div class="input-group">
          <span class="input-group-text dv-input-addon"><i class="bi bi-search" aria-hidden="true"></i></span>
          <input type="search" class="form-control" id="doc-search" name="q"
                 value="<?= e($search) ?>" maxlength="<?= Document::TITLE_MAX_LENGTH ?>"
                 placeholder="e.g. Passport, Insurance, Spouse...">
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

      <div class="col-12 col-sm-6 col-md-4 col-xl-3">
        <label class="form-label" for="doc-status">Status</label>
        <select class="form-select" id="doc-status" name="status">
          <option value="">All statuses</option>
          <option value="valid"<?= $selectedStatus === 'valid' ? ' selected' : '' ?>>Valid</option>
          <option value="expiring_soon"<?= $selectedStatus === 'expiring_soon' ? ' selected' : '' ?>>Expiring soon</option>
          <option value="expired"<?= $selectedStatus === 'expired' ? ' selected' : '' ?>>Expired</option>
        </select>
      </div>

      <div class="col-12 col-sm-6 col-md-4 col-xl-4">
        <label class="form-label" for="doc-sort">Sort by</label>
        <select class="form-select" id="doc-sort" name="sort">
          <?php foreach ($sortOptions as $sortKey => $sortLabel): ?>
            <option value="<?= e($sortKey) ?>"<?= $selectedSort === $sortKey ? ' selected' : '' ?>>
              <?= e($sortLabel) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12 col-sm-6 col-md-4 col-xl-3">
        <label class="form-label" for="doc-per-page">Per page</label>
        <select class="form-select" id="doc-per-page" name="per_page">
          <?php foreach (Document::ALLOWED_PAGE_SIZES as $sizeOption): ?>
            <option value="<?= $sizeOption ?>"<?= $selectedPerPage === $sizeOption ? ' selected' : '' ?>>
              <?= e((string) $sizeOption) ?> documents
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12 col-md-8 col-xl-5 d-flex flex-wrap gap-2 justify-content-md-end">
        <button type="submit" class="btn btn-primary">
          <i class="bi bi-funnel me-1" aria-hidden="true"></i>Apply filters
        </button>
        <?php if ($hasToolbarOverrides): ?>
          <a class="btn btn-outline-primary" href="<?= e(url('documents/index.php')) ?>">
            <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Clear filters
          </a>
        <?php endif; ?>
      </div>
    </form>

    <?php if ($activeChips !== []): ?>
      <div class="dv-active-filters mt-3 pt-3" aria-label="Active filters">
        <span class="dv-doc-meta">Active:</span>
        <?php foreach ($activeChips as $chip): ?>
          <a class="dv-filter-chip" href="<?= e($chip['remove_url']) ?>" title="Remove filter">
            <span><?= e($chip['label']) ?></span>
            <i class="bi bi-x" aria-hidden="true"></i>
          </a>
        <?php endforeach; ?>
        <a class="dv-card-header-link ms-1" href="<?= e(url('documents/index.php')) ?>">Clear all</a>
      </div>
    <?php endif; ?>
  </div>
</section>

<section class="dv-card" aria-labelledby="documents-list-heading">
  <div class="dv-card-header dv-card-header-row">
    <h2 class="h6 m-0" id="documents-list-heading">Vault documents</h2>
    <span class="dv-doc-meta">
      <?php if ($matchingCount > 0): ?>
        Showing <?= e((string) $rangeFrom) ?>&ndash;<?= e((string) $rangeTo) ?> of <?= e((string) $matchingCount) ?>
        <?= $matchingCount === 1 ? 'document' : 'documents' ?>
      <?php else: ?>
        0 documents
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
      <p class="mb-3">Try adjusting your search query or clearing one of your active filters.</p>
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

    <?php if ($totalPages > 1): ?>
      <nav class="dv-pagination-bar" aria-label="Document pages">
        <span class="dv-doc-meta">
          Page <?= e((string) $currentPage) ?> of <?= e((string) $totalPages) ?>
        </span>
        <ul class="dv-pagination">
          <li>
            <?php if ($currentPage > 1): ?>
              <a class="dv-page-link" href="<?= e(dv_docs_query_url($baseQueryParams, ['page' => $currentPage - 1])) ?>" aria-label="Previous page">
                <i class="bi bi-chevron-left" aria-hidden="true"></i><span>Previous</span>
              </a>
            <?php else: ?>
              <span class="dv-page-link is-disabled" aria-disabled="true">
                <i class="bi bi-chevron-left" aria-hidden="true"></i><span>Previous</span>
              </span>
            <?php endif; ?>
          </li>

          <?php foreach (dv_docs_page_window($currentPage, $totalPages) as $pageNum): ?>
            <li>
              <?php if ($pageNum === null): ?>
                <span class="dv-page-ellipsis" aria-hidden="true">&hellip;</span>
              <?php elseif ($pageNum === $currentPage): ?>
                <span class="dv-page-link is-active" aria-current="page"><?= e((string) $pageNum) ?></span>
              <?php else: ?>
                <a class="dv-page-link" href="<?= e(dv_docs_query_url($baseQueryParams, ['page' => $pageNum])) ?>">
                  <?= e((string) $pageNum) ?>
                </a>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>

          <li>
            <?php if ($currentPage < $totalPages): ?>
              <a class="dv-page-link" href="<?= e(dv_docs_query_url($baseQueryParams, ['page' => $currentPage + 1])) ?>" aria-label="Next page">
                <span>Next</span><i class="bi bi-chevron-right" aria-hidden="true"></i>
              </a>
            <?php else: ?>
              <span class="dv-page-link is-disabled" aria-disabled="true">
                <span>Next</span><i class="bi bi-chevron-right" aria-hidden="true"></i>
              </span>
            <?php endif; ?>
          </li>
        </ul>
      </nav>
    <?php endif; ?>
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
