<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_guest();

$errors = [];
$old = ['name' => '', 'email' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old['name'] = trim((string) ($_POST['name'] ?? ''));
    $old['email'] = trim((string) ($_POST['email'] ?? ''));

    if (!Csrf::validateRequest()) {
        $errors['form'] = 'Your session expired. Please submit the registration form again.';
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');
        $result = Auth::register($old['name'], $old['email'], $password, $passwordConfirm);

        if ($result['ok']) {
            flash('success', 'Account created successfully. Please sign in.');
            redirect('login.php');
        }
        $errors = $result['errors'];
    }
}

$pageTitle = 'Create Account';
$layout = 'public';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-register-layout dv-card">
  <aside class="dv-register-story" aria-label="About DocVault">
    <a class="dv-brand" href="<?= e(url('index.php')) ?>">
      <span class="dv-brand-mark"><i class="bi bi-safe2-fill" aria-hidden="true"></i></span><?= e(config('name')) ?>
    </a>

    <div class="dv-register-story-copy">
      <span class="dv-register-story-kicker"><i class="bi bi-shield-lock" aria-hidden="true"></i> Your family's private vault</span>
      <p class="dv-register-story-title">Keep the important things close.</p>
      <p class="dv-register-story-text">One calm, organised place for the documents your household relies on.</p>
    </div>

    <div class="dv-register-art" aria-hidden="true">
      <div class="dv-register-art-card">
        <div class="dv-register-art-heading">
          <span class="dv-register-art-folder"><i class="bi bi-folder2-open"></i></span>
          <span><strong>Family documents</strong><small>Private and organised</small></span>
          <i class="bi bi-three-dots"></i>
        </div>
        <div class="dv-register-art-row">
          <span class="dv-register-art-file"><i class="bi bi-file-earmark-text"></i></span>
          <span class="dv-register-art-lines"><i></i><i></i></span>
          <i class="bi bi-check-circle-fill dv-register-art-check"></i>
        </div>
        <div class="dv-register-art-row">
          <span class="dv-register-art-file"><i class="bi bi-file-earmark-person"></i></span>
          <span class="dv-register-art-lines"><i></i><i></i></span>
          <i class="bi bi-shield-check dv-register-art-check"></i>
        </div>
        <div class="dv-register-art-lock"><i class="bi bi-lock-fill"></i> Only you can access your vault</div>
      </div>
    </div>

    <p class="dv-register-story-foot"><i class="bi bi-check2-circle" aria-hidden="true"></i> A little more peace of mind, one document at a time.</p>
  </aside>

  <section class="dv-register-form-panel" aria-labelledby="register-title">
    <div class="dv-register-form-heading">
      <div>
        <h1 class="dv-page-title" id="register-title">Create an account</h1>
        <p class="dv-page-subtitle">Get started with your private document vault.</p>
      </div>
      <p class="dv-register-signin">Already have an account? <a href="<?= e(url('login.php')) ?>">Sign in</a></p>
    </div>

    <div class="dv-card-body">
      <?php if (isset($errors['form'])): ?>
        <div class="alert alert-danger d-flex gap-2 align-items-start" id="register-error" role="alert">
          <i class="bi bi-exclamation-circle-fill mt-1" aria-hidden="true"></i><span><?= e($errors['form']) ?></span>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('register.php')) ?>">
        <?= Csrf::field() ?>

        <div class="mb-3">
          <label class="form-label" for="name">Full name</label>
          <input type="text" class="form-control<?= isset($errors['name']) ? ' is-invalid' : '' ?>"
                 id="name" name="name" value="<?= e($old['name']) ?>"
                 maxlength="100" autocomplete="name" placeholder="Your name"
                 <?= isset($errors['name']) ? 'aria-invalid="true" aria-describedby="name-error"' : (isset($errors['form']) ? 'aria-describedby="register-error"' : '') ?> required>
          <?php if (isset($errors['name'])): ?>
            <div class="invalid-feedback" id="name-error"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['name']) ?></div>
          <?php endif; ?>
        </div>

        <div class="mb-3">
          <label class="form-label" for="email">Email address</label>
          <input type="email" class="form-control<?= isset($errors['email']) ? ' is-invalid' : '' ?>"
                 id="email" name="email" value="<?= e($old['email']) ?>"
                 maxlength="150" autocomplete="email" placeholder="you@example.com"
                 <?= isset($errors['email']) ? 'aria-invalid="true" aria-describedby="email-error"' : (isset($errors['form']) ? 'aria-describedby="register-error"' : '') ?> required>
          <?php if (isset($errors['email'])): ?>
            <div class="invalid-feedback" id="email-error"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['email']) ?></div>
          <?php endif; ?>
        </div>

        <div class="mb-3">
          <label class="form-label" for="password">Password</label>
          <div class="dv-password-field">
            <input type="password" class="form-control<?= isset($errors['password']) ? ' is-invalid' : '' ?>"
                   id="password" name="password" minlength="8"
                   autocomplete="new-password"
                   aria-describedby="passwordHelp<?= isset($errors['password']) ? ' password-error' : '' ?>"
                   <?= isset($errors['password']) ? 'aria-invalid="true"' : '' ?> required>
            <button type="button" class="dv-password-toggle" data-password-toggle aria-label="Show password"
                    aria-controls="password" aria-pressed="false">Show</button>
          </div>
          <div id="passwordHelp" class="form-text">Use at least 8 characters with letters and numbers.</div>
          <?php if (isset($errors['password'])): ?>
            <div class="dv-field-error" id="password-error"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['password']) ?></div>
          <?php endif; ?>
        </div>

        <div class="mb-4">
          <label class="form-label" for="password_confirm">Confirm password</label>
          <div class="dv-password-field">
            <input type="password" class="form-control<?= isset($errors['password_confirm']) ? ' is-invalid' : '' ?>"
                   id="password_confirm" name="password_confirm" minlength="8"
                   autocomplete="new-password"
                   <?= isset($errors['password_confirm']) ? 'aria-invalid="true" aria-describedby="password-confirm-error"' : '' ?> required>
            <button type="button" class="dv-password-toggle" data-password-toggle aria-label="Show password"
                    aria-controls="password_confirm" aria-pressed="false">Show</button>
          </div>
          <?php if (isset($errors['password_confirm'])): ?>
            <div class="dv-field-error" id="password-confirm-error"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($errors['password_confirm']) ?></div>
          <?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary w-100">
          <i class="bi bi-person-plus me-1" aria-hidden="true"></i>Create account
        </button>
      </form>
    </div>
  </div>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
