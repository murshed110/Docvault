<?php
declare(strict_types=1);

/** Category management: list, add, rename and delete the signed-in user's categories. */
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

/** Format a stored timestamp for display. */
function dv_categories_format_date(string $value): string
{
    try {
        return (new DateTimeImmutable($value))->format('M j, Y');
    } catch (Throwable $e) {
        return '';
    }
}

// Form state used when a submission fails validation and the page is re-rendered.
$addError = null;
$addOld = '';
$editId = null;
$editError = null;
$editOld = '';

if ($method === 'POST') {
    if (!Csrf::validateRequest()) {
        flash('danger', 'Your session expired or the form was invalid. Please try again.');
        redirect('categories/index.php');
    }

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $rawName = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($action === 'create') {
        $result = Category::create($userId, $rawName);
        if ($result['ok']) {
            flash('success', 'Category "' . $result['name'] . '" was added.');
            redirect('categories/index.php');
        }
        $addError = $result['error'];
        $addOld = $rawName;
        http_response_code(422);
    } elseif ($action === 'rename' || $action === 'delete') {
        if ($id === false) {
            flash('danger', 'That category could not be found.');
            redirect('categories/index.php');
        }

        if ($action === 'rename') {
            $result = Category::rename($userId, $id, $rawName);
            if ($result['status'] === 'renamed') {
                flash('success', 'Category renamed to "' . $result['name'] . '".');
                redirect('categories/index.php');
            }
            if ($result['status'] === 'unchanged') {
                flash('info', 'No changes were made to "' . $result['name'] . '".');
                redirect('categories/index.php');
            }
            if ($result['status'] === 'not_found') {
                flash('danger', (string) $result['error']);
                redirect('categories/index.php');
            }
            $editId = $id;
            $editError = $result['error'];
            $editOld = $rawName;
            http_response_code(422);
        } else {
            $result = Category::delete($userId, $id);
            if ($result['ok']) {
                flash('success', 'Category "' . $result['name'] . '" was deleted.');
            } else {
                flash($result['status'] === 'in_use' ? 'warning' : 'danger', (string) $result['error']);
            }
            redirect('categories/index.php');
        }
    } else {
        flash('danger', 'Unknown action. Please try again.');
        redirect('categories/index.php');
    }
}

$categories = Category::allForUser($userId);
$categoryCount = count($categories);
$filedDocuments = array_sum(array_column($categories, 'document_count'));

$pageTitle = 'Categories';
$layout = 'app';
$activeNav = 'categories';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">Categories</h1>
    <p class="dv-page-subtitle">Group your documents into folders such as Identity, Insurance or Medical. Only you can see your categories.</p>
  </div>
</div>

<div class="row g-4">
  <section class="col-12 col-lg-4" aria-labelledby="add-category-heading">
    <div class="dv-card">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="add-category-heading">Add a category</h2>
      </div>
      <div class="dv-card-body">
        <form method="post" action="<?= e(url('categories/index.php')) ?>" novalidate>
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="create">

          <div class="mb-3">
            <label class="form-label" for="category-name">Category name</label>
            <input type="text" class="form-control<?= $addError !== null ? ' is-invalid' : '' ?>"
                   id="category-name" name="name" value="<?= e($addOld) ?>"
                   maxlength="<?= Category::NAME_MAX_LENGTH ?>" placeholder="e.g. Insurance" autocomplete="off"
                   aria-describedby="category-name-help<?= $addError !== null ? ' category-name-error' : '' ?>"
                   <?= $addError !== null ? 'aria-invalid="true" autofocus' : '' ?> required>
            <?php if ($addError !== null): ?>
              <div class="invalid-feedback" id="category-name-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($addError) ?>
              </div>
            <?php endif; ?>
            <div class="form-text" id="category-name-help">Up to <?= Category::NAME_MAX_LENGTH ?> characters. Each name must be unique.</div>
          </div>

          <button type="submit" class="btn btn-primary w-100">
            <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add category
          </button>
        </form>
      </div>
    </div>
  </section>

  <section class="col-12 col-lg-8" aria-labelledby="category-list-heading">
    <div class="dv-card">
      <div class="dv-card-header dv-card-header-row">
        <h2 class="h6 m-0" id="category-list-heading">Your categories</h2>
        <span class="dv-doc-meta">
          <?= e((string) $categoryCount) ?> <?= $categoryCount === 1 ? 'category' : 'categories' ?>
          &middot; <?= e((string) $filedDocuments) ?> <?= $filedDocuments === 1 ? 'document' : 'documents' ?> filed
        </span>
      </div>

      <?php if ($categories === []): ?>
        <div class="dv-empty">
          <i class="bi bi-tags" aria-hidden="true"></i>
          <p class="fw-semibold mb-1 text-body">No categories yet</p>
          <p class="mb-0">Use the form to create your first category, then file documents into it when you upload them.</p>
        </div>
      <?php else: ?>
        <ul class="dv-cat-list">
          <?php foreach ($categories as $category): ?>
            <?php
            $catId = $category['id'];
            $docCount = $category['document_count'];
            $isEditing = $editId === $catId;
            $panelId = 'cat-edit-' . $catId;
            $inputId = 'cat-name-' . $catId;
            ?>
            <li class="dv-cat-item">
              <div class="dv-cat-row">
                <span class="dv-cat-icon"><i class="bi bi-folder2" aria-hidden="true"></i></span>
                <div class="dv-cat-body">
                  <div class="dv-cat-name"><?= e($category['name']) ?></div>
                  <div class="dv-cat-meta" id="cat-meta-<?= $catId ?>">
                    <?= e((string) $docCount) ?> <?= $docCount === 1 ? 'document' : 'documents' ?>
                    <?php $created = dv_categories_format_date($category['created_at']); ?>
                    <?php if ($created !== ''): ?>&middot; Created <?= e($created) ?><?php endif; ?>
                    <?php if ($docCount > 0): ?>
                      <span class="dv-cat-lock"><i class="bi bi-lock-fill" aria-hidden="true"></i>In use, cannot be deleted</span>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="dv-cat-actions">
                  <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse"
                          data-bs-target="#<?= e($panelId) ?>" aria-controls="<?= e($panelId) ?>"
                          aria-expanded="<?= $isEditing ? 'true' : 'false' ?>">
                    <i class="bi bi-pencil me-1" aria-hidden="true"></i>Rename
                  </button>
                  <?php if ($docCount === 0): ?>
                    <form method="post" action="<?= e(url('categories/index.php')) ?>" class="m-0"
                          data-confirm-delete data-category-name="<?= e($category['name']) ?>">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= $catId ?>">
                      <button type="submit" class="btn btn-sm btn-outline-danger"
                              aria-label="Delete category <?= e($category['name']) ?>">
                        <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete
                      </button>
                    </form>
                  <?php else: ?>
                    <button type="button" class="btn btn-sm btn-outline-danger" disabled
                            aria-describedby="cat-meta-<?= $catId ?>"
                            title="Move or delete the documents in this category first">
                      <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete
                    </button>
                  <?php endif; ?>
                </div>
              </div>

              <div class="collapse dv-cat-edit-panel<?= $isEditing ? ' show' : '' ?>" id="<?= e($panelId) ?>">
                <form method="post" action="<?= e(url('categories/index.php')) ?>" class="dv-cat-edit" novalidate>
                  <?= Csrf::field() ?>
                  <input type="hidden" name="action" value="rename">
                  <input type="hidden" name="id" value="<?= $catId ?>">
                  <label class="form-label small" for="<?= e($inputId) ?>">New name for "<?= e($category['name']) ?>"</label>
                  <div class="input-group has-validation">
                    <input type="text" class="form-control<?= $isEditing && $editError !== null ? ' is-invalid' : '' ?>"
                           id="<?= e($inputId) ?>" name="name"
                           value="<?= e($isEditing ? $editOld : $category['name']) ?>"
                           maxlength="<?= Category::NAME_MAX_LENGTH ?>" autocomplete="off"
                           <?= $isEditing && $editError !== null ? 'aria-invalid="true" aria-describedby="' . e($inputId) . '-error" autofocus' : '' ?> required>
                    <button type="submit" class="btn btn-primary">Save</button>
                    <button type="button" class="btn btn-outline-primary" data-bs-toggle="collapse"
                            data-bs-target="#<?= e($panelId) ?>" aria-controls="<?= e($panelId) ?>">Cancel</button>
                    <?php if ($isEditing && $editError !== null): ?>
                      <div class="invalid-feedback" id="<?= e($inputId) ?>-error">
                        <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($editError) ?>
                      </div>
                    <?php endif; ?>
                  </div>
                </form>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>
</div>

<div class="modal fade" id="deleteCategoryModal" tabindex="-1" aria-labelledby="deleteCategoryModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content dv-modal">
      <div class="modal-header">
        <h2 class="modal-title h5" id="deleteCategoryModalTitle">Delete category?</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="mb-0">The category <strong data-delete-category-name></strong> will be permanently deleted. This cannot be undone.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-danger" data-delete-category-confirm>
          <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete category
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

  // Focus the rename field when its panel opens.
  document.querySelectorAll('.dv-cat-edit-panel').forEach((panel) => {
    panel.addEventListener('shown.bs.collapse', () => {
      const input = panel.querySelector('input[name="name"]');
      if (input) { input.focus(); input.select(); }
    });
  });

  // Ask for confirmation before deleting. Without JavaScript the form still posts normally.
  const modalEl = document.getElementById('deleteCategoryModal');
  if (!modalEl || !window.bootstrap) { return; }
  const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
  const nameEl = modalEl.querySelector('[data-delete-category-name]');
  const confirmBtn = modalEl.querySelector('[data-delete-category-confirm]');
  let pendingForm = null;

  document.querySelectorAll('form[data-confirm-delete]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      pendingForm = form;
      nameEl.textContent = form.dataset.categoryName || 'this category';
      modal.show();
    });
  });

  confirmBtn.addEventListener('click', () => {
    if (!pendingForm) { return; }
    confirmBtn.disabled = true;
    pendingForm.submit(); // form.submit() does not fire the submit event again
  });

  modalEl.addEventListener('hidden.bs.modal', () => {
    pendingForm = null;
    confirmBtn.disabled = false;
  });
})();
</script>
HTML;
require BASE_PATH . '/includes/footer.php';
