<?php
declare(strict_types=1);

/** Edit document metadata: owner-only update of title, category, family member, expiry date, and notes. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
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

$rawId = $method === 'POST' ? ($_POST['id'] ?? null) : ($_GET['id'] ?? null);
$documentId = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($documentId === false) {
    flash('danger', 'That document could not be found.');
    redirect('documents/index.php');
}

$document = Document::findForUser($documentId, $userId);
if ($document === null) {
    flash('danger', 'That document could not be found.');
    redirect('documents/index.php');
}

$categories = Category::allForUser($userId);

$errors = [];
$old = [
    'title'       => (string) $document['title'],
    'category_id' => $document['category_id'] !== null ? (string) $document['category_id'] : '',
    'person_name' => (string) ($document['person_name'] ?? ''),
    'expiry_date' => (string) ($document['expiry_date'] ?? ''),
    'notes'       => (string) ($document['notes'] ?? ''),
];

if ($method === 'POST') {
    if (!Csrf::validateRequest()) {
        flash('danger', 'Your session expired or the security token was invalid. Please try again.');
        redirect('documents/edit.php?id=' . $documentId);
    }

    $old['title'] = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
    $old['category_id'] = is_string($_POST['category_id'] ?? null) ? trim($_POST['category_id']) : '';
    $old['person_name'] = is_string($_POST['person_name'] ?? null) ? trim($_POST['person_name']) : '';
    $old['expiry_date'] = is_string($_POST['expiry_date'] ?? null) ? trim($_POST['expiry_date']) : '';
    $old['notes'] = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';

    $result = Document::updateMetadata($userId, $documentId, $_POST);
    if ($result['ok']) {
        if ($result['status'] === 'unchanged') {
            flash('info', 'No changes were made to "' . $result['title'] . '".');
        } else {
            flash('success', 'Document "' . $result['title'] . '" was updated.');
        }
        redirect('documents/index.php');
    }

    if ($result['status'] === 'not_found') {
        flash('danger', 'That document could not be found.');
        redirect('documents/index.php');
    }

    $errors = $result['errors'];
    http_response_code(422);
}

function dv_edit_format_date(?string $value): string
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

$typeLabel = Document::fileTypeLabel((string) $document['file_type'], (string) $document['original_filename']);
$sizeDisplay = Document::formatBytes((int) $document['file_size']);

$pageTitle = 'Edit document';
$layout = 'app';
$activeNav = 'documents';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">Edit document</h1>
    <p class="dv-page-subtitle">Update details for this document. Your stored file remains unchanged.</p>
  </div>
  <div class="dv-page-actions">
    <a class="btn btn-outline-primary" href="<?= e(url('documents/index.php')) ?>">
      <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to my documents
    </a>
  </div>
</div>

<div class="row g-4">
  <section class="col-12 col-lg-8" aria-labelledby="edit-doc-heading">
    <div class="dv-card">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="edit-doc-heading">Document metadata</h2>
      </div>
      <div class="dv-card-body">
        <?php if (isset($errors['form'])): ?>
          <div class="alert alert-danger d-flex gap-2 align-items-start" role="alert">
            <i class="bi bi-exclamation-circle-fill mt-1" aria-hidden="true"></i>
            <span><?= e($errors['form']) ?></span>
          </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('documents/edit.php?id=' . $documentId)) ?>" novalidate>
          <?= Csrf::field() ?>
          <input type="hidden" name="id" value="<?= $documentId ?>">

          <div class="mb-3">
            <label class="form-label" for="title">Document name <span class="text-danger">*</span></label>
            <input type="text" class="form-control<?= isset($errors['title']) ? ' is-invalid' : '' ?>"
                   id="title" name="title" value="<?= e($old['title']) ?>"
                   maxlength="<?= Document::TITLE_MAX_LENGTH ?>"
                   <?= isset($errors['title']) ? 'aria-invalid="true" aria-describedby="title-error"' : '' ?> required>
            <?php if (isset($errors['title'])): ?>
              <div class="invalid-feedback" id="title-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['title']) ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-12 col-md-6">
              <label class="form-label" for="category_id">Category</label>
              <select class="form-select<?= isset($errors['category_id']) ? ' is-invalid' : '' ?>"
                      id="category_id" name="category_id"
                      <?= isset($errors['category_id']) ? 'aria-invalid="true" aria-describedby="category-error"' : '' ?>>
                <option value="">Uncategorised</option>
                <?php foreach ($categories as $cat): ?>
                  <option value="<?= $cat['id'] ?>"<?= $old['category_id'] === (string) $cat['id'] ? ' selected' : '' ?>>
                    <?= e($cat['name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <?php if (isset($errors['category_id'])): ?>
                <div class="invalid-feedback" id="category-error">
                  <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['category_id']) ?>
                </div>
              <?php endif; ?>
            </div>

            <div class="col-12 col-md-6">
              <label class="form-label" for="person_name">Family member <span class="text-body-secondary fw-normal">(optional)</span></label>
              <input type="text" class="form-control<?= isset($errors['person_name']) ? ' is-invalid' : '' ?>"
                     id="person_name" name="person_name" value="<?= e($old['person_name']) ?>"
                     maxlength="<?= Document::PERSON_MAX_LENGTH ?>" placeholder="e.g. Self, Spouse, Child"
                     <?= isset($errors['person_name']) ? 'aria-invalid="true" aria-describedby="person-error"' : '' ?>>
              <?php if (isset($errors['person_name'])): ?>
                <div class="invalid-feedback" id="person-error">
                  <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['person_name']) ?>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label" for="expiry_date">Expiry date <span class="text-body-secondary fw-normal">(optional)</span></label>
            <input type="date" class="form-control<?= isset($errors['expiry_date']) ? ' is-invalid' : '' ?>"
                   id="expiry_date" name="expiry_date" value="<?= e($old['expiry_date']) ?>"
                   <?= isset($errors['expiry_date']) ? 'aria-invalid="true" aria-describedby="expiry-error"' : '' ?>>
            <?php if (isset($errors['expiry_date'])): ?>
              <div class="invalid-feedback" id="expiry-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['expiry_date']) ?>
              </div>
            <?php else: ?>
              <div class="form-text">Clear the date if this document does not expire.</div>
            <?php endif; ?>
          </div>

          <div class="mb-4">
            <label class="form-label" for="notes">Notes <span class="text-body-secondary fw-normal">(optional)</span></label>
            <textarea class="form-control<?= isset($errors['notes']) ? ' is-invalid' : '' ?>"
                      id="notes" name="notes" rows="4" maxlength="<?= Document::NOTES_MAX_LENGTH ?>"
                      placeholder="Policy number, renewal instructions, or other helpful details..."
                      <?= isset($errors['notes']) ? 'aria-invalid="true" aria-describedby="notes-error"' : '' ?>><?= e($old['notes']) ?></textarea>
            <?php if (isset($errors['notes'])): ?>
              <div class="invalid-feedback" id="notes-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['notes']) ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-check2 me-1" aria-hidden="true"></i>Save changes
            </button>
            <a class="btn btn-outline-primary" href="<?= e(url('documents/index.php')) ?>">Cancel</a>
          </div>
        </form>
      </div>
    </div>
  </section>

  <aside class="col-12 col-lg-4" aria-labelledby="stored-file-heading">
    <div class="dv-card">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="stored-file-heading">Stored file</h2>
      </div>
      <div class="dv-card-body">
        <dl class="dv-profile-meta mb-3">
          <div>
            <dt>Original filename</dt>
            <dd><?= e($document['original_filename']) ?></dd>
          </div>
          <div>
            <dt>File type &amp; size</dt>
            <dd><span class="dv-filetype-badge me-1"><?= e($typeLabel) ?></span> <?= e($sizeDisplay) ?></dd>
          </div>
          <div>
            <dt>Uploaded</dt>
            <dd><?= e(dv_edit_format_date((string) $document['created_at'])) ?></dd>
          </div>
        </dl>
        <p class="dv-doc-meta mb-3">Editing metadata preserves the existing uploaded file without modifying or replacing it.</p>
        <a class="btn btn-outline-primary btn-sm w-100" href="<?= e(url('documents/download.php?id=' . $documentId)) ?>">
          <i class="bi bi-download me-1" aria-hidden="true"></i>Download file
        </a>
      </div>
    </div>
  </aside>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
