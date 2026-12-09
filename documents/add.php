<?php
declare(strict_types=1);

/** Upload document: validate metadata & file server-side, store outside webroot. */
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

$categories = Category::allForUser($userId);
$maxBytes = Document::maxUploadBytes();
$maxLabel = Document::formatBytes($maxBytes);

$errors = [];
$old = [
    'title'       => '',
    'category_id' => '',
    'person_name' => '',
    'expiry_date' => '',
    'notes'       => '',
];

if ($method === 'POST') {
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($_POST === [] && $_FILES === [] && $contentLength > 0) {
        $errors['document_file'] = 'The uploaded file exceeds the maximum allowed size of ' . $maxLabel . '.';
        http_response_code(422);
    } elseif (!Csrf::validateRequest()) {
        $errors['form'] = 'Your session expired or the form was invalid. Please try uploading again.';
        http_response_code(403);
    } else {
        $old['title'] = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $old['category_id'] = is_string($_POST['category_id'] ?? null) ? trim($_POST['category_id']) : '';
        $old['person_name'] = is_string($_POST['person_name'] ?? null) ? trim($_POST['person_name']) : '';
        $old['expiry_date'] = is_string($_POST['expiry_date'] ?? null) ? trim($_POST['expiry_date']) : '';
        $old['notes'] = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';

        $file = isset($_FILES['document_file']) && is_array($_FILES['document_file'])
            ? $_FILES['document_file']
            : null;

        $result = Document::upload($userId, $_POST, $file);
        if ($result['ok']) {
            flash('success', 'Document "' . $result['title'] . '" was uploaded successfully.');
            redirect('documents/index.php');
        }

        $errors = $result['errors'];
        http_response_code(422);
    }
}

$pageTitle = 'Upload document';
$layout = 'app';
$activeNav = 'upload';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">Upload document</h1>
    <p class="dv-page-subtitle">Add a personal or family document to your private vault. Files are stored securely outside the public web directory.</p>
  </div>
  <div class="dv-page-actions">
    <a class="btn btn-outline-primary" href="<?= e(url('documents/index.php')) ?>">
      <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to my documents
    </a>
  </div>
</div>

<div class="row g-4">
  <section class="col-12 col-lg-8" aria-labelledby="upload-form-heading">
    <div class="dv-card">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="upload-form-heading">Document details</h2>
      </div>
      <div class="dv-card-body">
        <?php if (isset($errors['form'])): ?>
          <div class="alert alert-danger d-flex gap-2 align-items-start" role="alert">
            <i class="bi bi-exclamation-circle-fill mt-1" aria-hidden="true"></i>
            <span><?= e($errors['form']) ?></span>
          </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('documents/add.php')) ?>" enctype="multipart/form-data" novalidate>
          <?= Csrf::field() ?>

          <div class="mb-3">
            <label class="form-label" for="title">Document name <span class="text-danger">*</span></label>
            <input type="text" class="form-control<?= isset($errors['title']) ? ' is-invalid' : '' ?>"
                   id="title" name="title" value="<?= e($old['title']) ?>"
                   maxlength="<?= Document::TITLE_MAX_LENGTH ?>" placeholder="e.g. Home Insurance Policy 2026"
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
              <?php elseif ($categories === []): ?>
                <div class="form-text">
                  No categories yet. <a href="<?= e(url('categories/index.php')) ?>">Create one</a> anytime.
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

          <div class="row g-3 mb-3">
            <div class="col-12 col-md-6">
              <label class="form-label" for="expiry_date">Expiry date <span class="text-body-secondary fw-normal">(optional)</span></label>
              <input type="date" class="form-control<?= isset($errors['expiry_date']) ? ' is-invalid' : '' ?>"
                     id="expiry_date" name="expiry_date" value="<?= e($old['expiry_date']) ?>"
                     <?= isset($errors['expiry_date']) ? 'aria-invalid="true" aria-describedby="expiry-error"' : '' ?>>
              <?php if (isset($errors['expiry_date'])): ?>
                <div class="invalid-feedback" id="expiry-error">
                  <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['expiry_date']) ?>
                </div>
              <?php else: ?>
                <div class="form-text">Leave blank if this document does not expire.</div>
              <?php endif; ?>
            </div>

            <div class="col-12 col-md-6">
              <label class="form-label" for="document_file">Document file <span class="text-danger">*</span></label>
              <input type="file" class="form-control<?= isset($errors['document_file']) ? ' is-invalid' : '' ?>"
                     id="document_file" name="document_file"
                     accept=".pdf,.jpg,.jpeg,.png,.docx"
                     aria-describedby="file-help<?= isset($errors['document_file']) ? ' file-error' : '' ?>"
                     <?= isset($errors['document_file']) ? 'aria-invalid="true"' : '' ?> required>
              <?php if (isset($errors['document_file'])): ?>
                <div class="invalid-feedback" id="file-error">
                  <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['document_file']) ?>
                </div>
              <?php endif; ?>
              <div class="form-text" id="file-help">PDF, JPG, JPEG, PNG, or DOCX up to <?= e($maxLabel) ?>.</div>
            </div>
          </div>

          <div class="mb-4">
            <label class="form-label" for="notes">Notes <span class="text-body-secondary fw-normal">(optional)</span></label>
            <textarea class="form-control<?= isset($errors['notes']) ? ' is-invalid' : '' ?>"
                      id="notes" name="notes" rows="3" maxlength="<?= Document::NOTES_MAX_LENGTH ?>"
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
              <i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>Upload document
            </button>
            <a class="btn btn-outline-primary" href="<?= e(url('documents/index.php')) ?>">Cancel</a>
          </div>
        </form>
      </div>
    </div>
  </section>

  <aside class="col-12 col-lg-4" aria-label="Upload guidelines">
    <div class="dv-card">
      <div class="dv-card-header">
        <h2 class="h6 m-0">Security &amp; file rules</h2>
      </div>
      <div class="dv-card-body">
        <ul class="dv-upload-tips">
          <li><i class="bi bi-shield-lock" aria-hidden="true"></i><span>Files are renamed with random server-side names and stored outside the public web folder.</span></li>
          <li><i class="bi bi-file-earmark-check" aria-hidden="true"></i><span>Supported formats: <strong>PDF, JPG, JPEG, PNG, DOCX</strong>.</span></li>
          <li><i class="bi bi-hdd" aria-hidden="true"></i><span>Maximum file size: <strong><?= e($maxLabel) ?></strong>. Empty files are rejected.</span></li>
          <li><i class="bi bi-person-lock" aria-hidden="true"></i><span>Only your account can view, download, or delete documents in your vault.</span></li>
        </ul>
      </div>
    </div>
  </aside>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
