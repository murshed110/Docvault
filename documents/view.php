<?php
declare(strict_types=1);

/**
 * Secure in-browser document preview page and inline file streaming endpoint.
 *
 * - GET documents/view.php?id=<id>        -> renders the responsive DocVault preview page
 * - GET documents/view.php?id=<id>&raw=1  -> streams inline-safe PDF/JPG/PNG with safe headers
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_auth();

$userId = Auth::id();
if ($userId === null) {
    redirect('login.php');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit('Method not allowed');
}

$isRaw = isset($_GET['raw']) && (string) $_GET['raw'] === '1';
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($id === false) {
    if ($isRaw) {
        http_response_code(404);
        exit('Document not found.');
    }
    flash('danger', 'That document could not be found.');
    redirect('documents/index.php');
}

$preview = Document::preparePreview($userId, $id);
$cleanupPreviewTemp = static function () use (&$preview): void {
    if (!empty($preview['is_temp']) && !empty($preview['full_path']) && is_string($preview['full_path']) && is_file($preview['full_path'])) {
        @unlink($preview['full_path']);
        $preview['full_path'] = null;
        $preview['is_temp'] = false;
    }
};
register_shutdown_function($cleanupPreviewTemp);

if ($preview['status'] === 'not_found' || $preview['document'] === null) {
    if ($isRaw) {
        http_response_code(404);
        exit('Document not found.');
    }
    flash('danger', 'That document could not be found.');
    redirect('documents/index.php');
}

$doc = $preview['document'];

// ---- Inline raw file streaming (PDF, JPG/JPEG, PNG only) ----
if ($isRaw) {
    if (!$preview['ok'] || $preview['full_path'] === null) {
        http_response_code($preview['status'] === 'missing_file' ? 404 : 415);
        exit('Preview is not available for this document.');
    }

    $mime = $preview['mime'];
    if (!Document::isInlinePreviewable($mime)) {
        http_response_code(415);
        exit('Inline preview is not supported for this file type.');
    }

    $fullPath = $preview['full_path'];
    $fileSize = @filesize($fullPath);
    if ($fileSize === false) {
        http_response_code(404);
        exit('Document not found.');
    }

    $displayName = Document::safeDownloadFilename(
        (string) $doc['original_filename'],
        (string) $doc['stored_filename']
    );
    $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $displayName);
    $asciiFallback = str_replace(['"', '\\'], '_', (string) $asciiFallback);
    if ($asciiFallback === '') {
        $asciiFallback = 'document';
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($displayName));
    header('Content-Length: ' . $fileSize);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self';");
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    try {
        if ($method === 'GET') {
            readfile($fullPath);
        }
    } finally {
        $cleanupPreviewTemp();
    }
    exit;
}

// ---- Preview page rendering ----
function dv_view_format_date(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($value))->format('M j, Y');
    } catch (Throwable $e) {
        return $value;
    }
}

/**
 * @return array{class: string, icon: string, label: string}
 */
function dv_view_expiry_badge(?string $expiryDate, string $today, string $warningEnd): array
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

$warningDays = max(0, (int) config('expiry_warning_days', 30));
$todayDate = new DateTimeImmutable('today');
$today = $todayDate->format('Y-m-d');
$warningEnd = $todayDate->modify('+' . $warningDays . ' days')->format('Y-m-d');

$expiryDate = $doc['expiry_date'] !== null && $doc['expiry_date'] !== '' ? (string) $doc['expiry_date'] : null;
$badge = dv_view_expiry_badge($expiryDate, $today, $warningEnd);
$typeLabel = Document::fileTypeLabel((string) $doc['file_type'], (string) $doc['original_filename']);
$sizeDisplay = Document::formatBytes((int) $doc['file_size']);
$personName = trim((string) ($doc['person_name'] ?? ''));
$notes = trim((string) ($doc['notes'] ?? ''));

$previewMode = 'unavailable';
$docxParagraphs = null;
if ($preview['ok'] && $preview['full_path'] !== null) {
    if ($preview['mime'] === 'application/pdf') {
        $previewMode = 'pdf';
    } elseif ($preview['mime'] === 'image/jpeg' || $preview['mime'] === 'image/png') {
        $previewMode = 'image';
    } elseif ($preview['mime'] === Document::DOCX_MIME) {
        try {
            $docxParagraphs = Document::extractDocxParagraphs($preview['full_path']);
        } finally {
            $cleanupPreviewTemp();
        }
        $previewMode = ($docxParagraphs !== null && $docxParagraphs !== []) ? 'docx_text' : 'docx_fallback';
    }
    $cleanupPreviewTemp();
} elseif ($preview['status'] === 'missing_file') {
    $previewMode = 'missing';
}

$rawUrl = url('documents/view.php?id=' . $id . '&raw=1');

$pageTitle = (string) $doc['title'];
$layout = 'app';
$activeNav = 'documents';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title"><?= e($doc['title']) ?></h1>
    <p class="dv-page-subtitle">
      <span class="dv-filetype-badge me-1"><?= e($typeLabel) ?></span>
      <?= e($sizeDisplay) ?>
      &middot; Uploaded <?= e(dv_view_format_date((string) $doc['created_at'])) ?>
      <?php if ($personName !== ''): ?>
        &middot; <?= e($personName) ?>
      <?php endif; ?>
    </p>
  </div>
  <div class="dv-page-actions">
    <a class="btn btn-outline-primary" href="<?= e(url('documents/index.php')) ?>">
      <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to documents
    </a>
    <a class="btn btn-outline-primary" href="<?= e(url('documents/edit.php?id=' . $id)) ?>">
      <i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit
    </a>
    <?php if ($previewMode !== 'missing'): ?>
      <a class="btn btn-primary" href="<?= e(url('documents/download.php?id=' . $id)) ?>">
        <i class="bi bi-download me-1" aria-hidden="true"></i>Download
      </a>
    <?php endif; ?>
  </div>
</div>

<div class="row g-4">
  <section class="col-12 col-xl-8" aria-labelledby="preview-panel-heading">
    <div class="dv-card">
      <div class="dv-card-header dv-card-header-row">
        <h2 class="h6 m-0" id="preview-panel-heading">Document preview</h2>
        <?php if ($previewMode === 'pdf' || $previewMode === 'image'): ?>
          <a class="dv-card-header-link" href="<?= e($rawUrl) ?>" target="_blank" rel="noopener">
            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open in new tab
          </a>
        <?php endif; ?>
      </div>

      <div class="dv-card-body">
        <?php if ($previewMode === 'pdf'): ?>
          <div class="dv-preview-frame-wrap">
            <iframe class="dv-preview-frame" src="<?= e($rawUrl) ?>" title="PDF preview of <?= e($doc['title']) ?>"></iframe>
          </div>
          <p class="dv-doc-meta mt-3 mb-0">
            If the PDF viewer does not appear in your browser, you can
            <a href="<?= e($rawUrl) ?>" target="_blank" rel="noopener">open it in a new tab</a>
            or <a href="<?= e(url('documents/download.php?id=' . $id)) ?>">download the file</a>.
          </p>
        <?php elseif ($previewMode === 'image'): ?>
          <div class="dv-preview-image-wrap">
            <img class="dv-preview-image" src="<?= e($rawUrl) ?>" alt="<?= e($doc['title']) ?>">
          </div>
        <?php elseif ($previewMode === 'docx_text'): ?>
          <div class="dv-preview-docx" tabindex="0" aria-label="Extracted text preview">
            <?php foreach ($docxParagraphs as $para): ?>
              <p><?= e($para) ?></p>
            <?php endforeach; ?>
          </div>
          <p class="dv-doc-meta mt-3 mb-0">
            <i class="bi bi-info-circle me-1" aria-hidden="true"></i>Text preview extracted safely from the DOCX file. Download the document to view full styling, tables, or images.
          </p>
        <?php elseif ($previewMode === 'docx_fallback'): ?>
          <div class="dv-empty">
            <i class="bi bi-file-earmark-word" aria-hidden="true"></i>
            <p class="fw-semibold mb-1 text-body">Inline preview is not available for this DOCX file</p>
            <p class="mb-3">No plain text could be extracted for browser preview. Download the file to open it in Microsoft Word or LibreOffice.</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('documents/download.php?id=' . $id)) ?>">
              <i class="bi bi-download me-1" aria-hidden="true"></i>Download document
            </a>
          </div>
        <?php elseif ($previewMode === 'missing'): ?>
          <div class="dv-empty">
            <i class="bi bi-file-earmark-x" aria-hidden="true"></i>
            <p class="fw-semibold mb-1 text-body">Stored file is missing</p>
            <p class="mb-3">The underlying file for this document could not be located in private storage.</p>
            <a class="btn btn-outline-primary btn-sm" href="<?= e(url('documents/index.php')) ?>">
              <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to documents
            </a>
          </div>
        <?php else: ?>
          <div class="dv-empty">
            <i class="bi bi-eye-slash" aria-hidden="true"></i>
            <p class="fw-semibold mb-1 text-body">Preview unavailable for this file</p>
            <p class="mb-3">This file cannot be previewed directly in the browser. You can still download it securely.</p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('documents/download.php?id=' . $id)) ?>">
              <i class="bi bi-download me-1" aria-hidden="true"></i>Download document
            </a>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <aside class="col-12 col-xl-4" aria-labelledby="doc-details-heading">
    <div class="dv-card">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="doc-details-heading">Document details</h2>
      </div>
      <div class="dv-card-body">
        <dl class="dv-profile-meta mb-0">
          <div>
            <dt>Status</dt>
            <dd>
              <span class="dv-badge <?= e($badge['class']) ?>">
                <i class="bi <?= e($badge['icon']) ?>" aria-hidden="true"></i><?= e($badge['label']) ?>
              </span>
            </dd>
          </div>
          <div>
            <dt>Category</dt>
            <dd>
              <?php if ($doc['category_name'] !== null && $doc['category_name'] !== ''): ?>
                <span class="dv-category-pill"><?= e($doc['category_name']) ?></span>
              <?php else: ?>
                <span class="dv-doc-meta">Uncategorised</span>
              <?php endif; ?>
            </dd>
          </div>
          <?php if ($personName !== ''): ?>
            <div>
              <dt>Family member</dt>
              <dd><?= e($personName) ?></dd>
            </div>
          <?php endif; ?>
          <div>
            <dt>Original filename</dt>
            <dd><?= e($doc['original_filename']) ?></dd>
          </div>
          <div>
            <dt>Expiry date</dt>
            <dd><?= $expiryDate !== null ? e(dv_view_format_date($expiryDate)) : '<span class="dv-doc-meta">No expiry</span>' ?></dd>
          </div>
          <?php if ($notes !== ''): ?>
            <div>
              <dt>Notes</dt>
              <dd class="dv-preview-notes"><?= nl2br(e($notes)) ?></dd>
            </div>
          <?php endif; ?>
        </dl>
      </div>
    </div>
  </aside>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
