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

      <a class="dv-google-btn" href="<?= e(url('google_login.php')) ?>">
        <svg class="dv-google-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
          <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.55-.2-2.27H12v4.3h6.45a5.52 5.52 0 0 1-2.39 3.62v3h3.87c2.26-2.08 3.56-5.15 3.56-8.65z"/>
          <path fill="#34A853" d="M12 24c3.24 0 5.96-1.07 7.95-2.91l-3.87-3c-1.07.72-2.45 1.15-4.08 1.15-3.14 0-5.8-2.12-6.75-4.97H1.25v3.1A12 12 0 0 0 12 24z"/>
          <path fill="#FBBC05" d="M5.25 14.27A7.22 7.22 0 0 1 4.87 12c0-.79.14-1.56.38-2.27v-3.1H1.25A12 12 0 0 0 0 12c0 1.94.46 3.77 1.25 5.37l4-3.1z"/>
          <path fill="#EA4335" d="M12 4.77c1.76 0 3.34.61 4.59 1.8l3.44-3.44C17.95 1.19 15.24 0 12 0A12 12 0 0 0 1.25 6.63l4 3.1C6.2 6.89 8.86 4.77 12 4.77z"/>
        </svg>
        <span>Continue with Google</span>
      </a>

      <div class="dv-auth-divider" role="separator" aria-label="or"><span>OR</span></div>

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
