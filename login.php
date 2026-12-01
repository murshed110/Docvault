<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_guest();

$error = null;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string) ($_POST['email'] ?? ''));

    if (!Csrf::validateRequest()) {
        $error = 'Your session expired. Please try signing in again.';
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $result = Auth::attempt($email, $password);

        if ($result['ok']) {
            $rawIntended = isset($_SESSION['intended_url']) && is_string($_SESSION['intended_url'])
                ? $_SESSION['intended_url']
                : null;
            unset($_SESSION['intended_url']);

            $target = sanitize_intended_url($rawIntended) ?? app_home_path();
            $userName = Auth::user()['name'] ?? '';

            flash('success', 'Welcome back' . ($userName !== '' ? ', ' . $userName : '') . '!');
            redirect($target);
        }
        $error = $result['error'];
    }
}

$pageTitle = 'Sign In';
$layout = 'public';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-auth-page">
  <div class="dv-auth-heading">
    <span class="dv-auth-icon"><i class="bi bi-safe2-fill" aria-hidden="true"></i></span>
    <h1 class="dv-page-title">Sign in to <?= e(config('name')) ?></h1>
    <p class="dv-page-subtitle">Welcome back. Sign in to open your private document vault.</p>
  </div>

  <div class="dv-card dv-auth-card">
    <div class="dv-card-body">
      <?php if ($error !== null): ?>
        <div class="alert alert-danger d-flex gap-2 align-items-start" id="login-error" role="alert">
          <i class="bi bi-exclamation-circle-fill mt-1" aria-hidden="true"></i><span><?= e($error) ?></span>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('login.php')) ?>">
        <?= Csrf::field() ?>

        <div class="mb-3">
          <label class="form-label" for="email">Email address</label>
          <input type="email" class="form-control" id="email" name="email"
                 value="<?= e($email) ?>" maxlength="150" autocomplete="email"
                 placeholder="you@example.com" <?= $error !== null ? 'aria-invalid="true" aria-describedby="login-error"' : '' ?> required>
        </div>

        <div class="mb-4">
          <label class="form-label" for="password">Password</label>
          <div class="dv-password-field">
            <input type="password" class="form-control" id="password" name="password"
                   autocomplete="current-password" <?= $error !== null ? 'aria-invalid="true" aria-describedby="login-error"' : '' ?> required>
            <button type="button" class="dv-password-toggle" data-password-toggle aria-label="Show password"
                    aria-controls="password" aria-pressed="false">Show</button>
          </div>
        </div>

        <button type="submit" class="btn btn-primary w-100">
          <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Sign in
        </button>
      </form>
    </div>
  </div>

  <p class="dv-auth-switch">New to <?= e(config('name')) ?>? <a href="<?= e(url('register.php')) ?>">Create an account</a></p>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
