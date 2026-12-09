<?php
declare(strict_types=1);

/** Profile management: update account details, change password, and persist theme preference. */
require_once __DIR__ . '/includes/bootstrap.php';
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

$isFetch = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'fetch';

function dv_profile_format_date(string $value): string
{
    try {
        return (new DateTimeImmutable($value))->format('M j, Y');
    } catch (Throwable $e) {
        return '';
    }
}

$account = Profile::findById($userId);
if ($account === null) {
    Auth::logout();
    flash('warning', 'Please sign in again.');
    redirect('login.php');
}

$profileErrors = [];
$passwordErrors = [];
$themeError = null;
$oldProfile = [
    'name'  => $account['name'],
    'email' => $account['email'],
];

if ($method === 'POST') {
    if (!Csrf::validateRequest()) {
        if ($isFetch) {
            json_response(['success' => false, 'message' => 'Your session expired. Please refresh the page.'], 403);
        }
        flash('danger', 'Your session expired or the security token was invalid. Please try again.');
        redirect('profile.php');
    }

    $postData = $_POST;
    if ($isFetch && $postData === []) {
        $rawBody = file_get_contents('php://input');
        $decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;
        if (is_array($decoded)) {
            $postData = $decoded;
        }
    }

    $action = is_string($postData['action'] ?? null) ? $postData['action'] : '';

    if ($action === 'update_profile') {
        $rawName = is_string($postData['name'] ?? null) ? $postData['name'] : '';
        $rawEmail = is_string($postData['email'] ?? null) ? $postData['email'] : '';
        $oldProfile['name'] = trim($rawName);
        $oldProfile['email'] = trim($rawEmail);

        $result = Profile::updateDetails($userId, $rawName, $rawEmail);
        if ($result['ok']) {
            if ($result['status'] === 'unchanged') {
                flash('info', 'No changes were made to your profile.');
            } else {
                flash('success', 'Your profile details have been updated.');
            }
            redirect('profile.php');
        }
        $profileErrors = $result['errors'];
        http_response_code(422);
    } elseif ($action === 'change_password') {
        $currentPassword = is_string($postData['current_password'] ?? null) ? $postData['current_password'] : '';
        $newPassword = is_string($postData['new_password'] ?? null) ? $postData['new_password'] : '';
        $confirmPassword = is_string($postData['new_password_confirm'] ?? null) ? $postData['new_password_confirm'] : '';

        $result = Profile::changePassword($userId, $currentPassword, $newPassword, $confirmPassword);
        if ($result['ok']) {
            flash('success', 'Your password has been updated.');
            redirect('profile.php');
        }
        $passwordErrors = $result['errors'];
        http_response_code(422);
    } elseif ($action === 'update_theme') {
        $rawTheme = is_string($postData['theme'] ?? null) ? $postData['theme'] : '';
        $result = Profile::updateTheme($userId, $rawTheme);
        if ($result['ok']) {
            if ($isFetch) {
                json_response(['success' => true, 'theme' => $result['theme']]);
            }
            flash('success', 'Theme preference saved (' . ucfirst($result['theme']) . ' mode).');
            redirect('profile.php');
        }
        if ($isFetch) {
            json_response(['success' => false, 'message' => (string) $result['error']], 422);
        }
        $themeError = $result['error'];
        http_response_code(422);
    } else {
        if ($isFetch) {
            json_response(['success' => false, 'message' => 'Unknown action.'], 400);
        }
        flash('danger', 'Unknown action. Please try again.');
        redirect('profile.php');
    }

    // Refresh account state if validation failed and page re-renders
    $account = Profile::findById($userId) ?? $account;
}

$pageTitle = 'Profile';
$layout = 'app';
$activeNav = 'profile';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-page-header">
  <div>
    <h1 class="dv-page-title">Profile settings</h1>
    <p class="dv-page-subtitle">Manage your personal account details, password, and display theme.</p>
  </div>
  <div class="dv-page-actions">
    <a class="btn btn-outline-primary" href="<?= e(url('dashboard.php')) ?>">
      <i class="bi bi-grid-1x2 me-1" aria-hidden="true"></i>Dashboard
    </a>
  </div>
</div>

<div class="row g-4">
  <div class="col-12 col-lg-7 d-flex flex-column gap-4">
    <!-- Account details -->
    <section class="dv-card" aria-labelledby="profile-details-heading">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="profile-details-heading">Account details</h2>
      </div>
      <div class="dv-card-body">
        <?php if (isset($profileErrors['profile_form'])): ?>
          <div class="alert alert-danger d-flex gap-2 align-items-start" role="alert">
            <i class="bi bi-exclamation-circle-fill mt-1" aria-hidden="true"></i>
            <span><?= e($profileErrors['profile_form']) ?></span>
          </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('profile.php')) ?>" novalidate>
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update_profile">

          <div class="mb-3">
            <label class="form-label" for="profile-name">Full name</label>
            <input type="text" class="form-control<?= isset($profileErrors['name']) ? ' is-invalid' : '' ?>"
                   id="profile-name" name="name" value="<?= e($oldProfile['name']) ?>"
                   maxlength="<?= Profile::NAME_MAX_LENGTH ?>" autocomplete="name"
                   <?= isset($profileErrors['name']) ? 'aria-invalid="true" aria-describedby="profile-name-error"' : '' ?> required>
            <?php if (isset($profileErrors['name'])): ?>
              <div class="invalid-feedback" id="profile-name-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($profileErrors['name']) ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="mb-4">
            <label class="form-label" for="profile-email">Email address</label>
            <input type="email" class="form-control<?= isset($profileErrors['email']) ? ' is-invalid' : '' ?>"
                   id="profile-email" name="email" value="<?= e($oldProfile['email']) ?>"
                   maxlength="<?= Profile::EMAIL_MAX_LENGTH ?>" autocomplete="email"
                   <?= isset($profileErrors['email']) ? 'aria-invalid="true" aria-describedby="profile-email-error"' : '' ?> required>
            <?php if (isset($profileErrors['email'])): ?>
              <div class="invalid-feedback" id="profile-email-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($profileErrors['email']) ?>
              </div>
            <?php else: ?>
              <div class="form-text">Used to sign in to your DocVault account.</div>
            <?php endif; ?>
          </div>

          <button type="submit" class="btn btn-primary">
            <i class="bi bi-check2 me-1" aria-hidden="true"></i>Save changes
          </button>
        </form>
      </div>
    </section>

    <!-- Password change -->
    <section class="dv-card" aria-labelledby="password-change-heading">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="password-change-heading">Change password</h2>
      </div>
      <div class="dv-card-body">
        <?php if (isset($passwordErrors['password_form'])): ?>
          <div class="alert alert-danger d-flex gap-2 align-items-start" role="alert">
            <i class="bi bi-exclamation-circle-fill mt-1" aria-hidden="true"></i>
            <span><?= e($passwordErrors['password_form']) ?></span>
          </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('profile.php')) ?>" novalidate>
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="change_password">

          <div class="mb-3">
            <label class="form-label" for="current_password">Current password</label>
            <div class="dv-password-field">
              <input type="password" class="form-control<?= isset($passwordErrors['current_password']) ? ' is-invalid' : '' ?>"
                     id="current_password" name="current_password" autocomplete="current-password"
                     <?= isset($passwordErrors['current_password']) ? 'aria-invalid="true" aria-describedby="current-password-error"' : '' ?> required>
              <button type="button" class="dv-password-toggle" data-password-toggle aria-label="Show password"
                      aria-controls="current_password" aria-pressed="false">Show</button>
            </div>
            <?php if (isset($passwordErrors['current_password'])): ?>
              <div class="dv-field-error" id="current-password-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($passwordErrors['current_password']) ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="mb-3">
            <label class="form-label" for="new_password">New password</label>
            <div class="dv-password-field">
              <input type="password" class="form-control<?= isset($passwordErrors['new_password']) ? ' is-invalid' : '' ?>"
                     id="new_password" name="new_password" minlength="<?= Profile::PASSWORD_MIN_LENGTH ?>"
                     autocomplete="new-password"
                     aria-describedby="new-password-help<?= isset($passwordErrors['new_password']) ? ' new-password-error' : '' ?>"
                     <?= isset($passwordErrors['new_password']) ? 'aria-invalid="true"' : '' ?> required>
              <button type="button" class="dv-password-toggle" data-password-toggle aria-label="Show password"
                      aria-controls="new_password" aria-pressed="false">Show</button>
            </div>
            <div class="form-text" id="new-password-help">Use at least <?= Profile::PASSWORD_MIN_LENGTH ?> characters with letters and numbers.</div>
            <?php if (isset($passwordErrors['new_password'])): ?>
              <div class="dv-field-error" id="new-password-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($passwordErrors['new_password']) ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="mb-4">
            <label class="form-label" for="new_password_confirm">Confirm new password</label>
            <div class="dv-password-field">
              <input type="password" class="form-control<?= isset($passwordErrors['new_password_confirm']) ? ' is-invalid' : '' ?>"
                     id="new_password_confirm" name="new_password_confirm" minlength="<?= Profile::PASSWORD_MIN_LENGTH ?>"
                     autocomplete="new-password"
                     <?= isset($passwordErrors['new_password_confirm']) ? 'aria-invalid="true" aria-describedby="new-password-confirm-error"' : '' ?> required>
              <button type="button" class="dv-password-toggle" data-password-toggle aria-label="Show password"
                      aria-controls="new_password_confirm" aria-pressed="false">Show</button>
            </div>
            <?php if (isset($passwordErrors['new_password_confirm'])): ?>
              <div class="dv-field-error" id="new-password-confirm-error">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= e($passwordErrors['new_password_confirm']) ?>
              </div>
            <?php endif; ?>
          </div>

          <button type="submit" class="btn btn-primary">
            <i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Update password
          </button>
        </form>
      </div>
    </section>
  </div>

  <div class="col-12 col-lg-5 d-flex flex-column gap-4">
    <!-- Theme preference -->
    <section class="dv-card" aria-labelledby="theme-pref-heading">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="theme-pref-heading">Appearance</h2>
      </div>
      <div class="dv-card-body">
        <?php if ($themeError !== null): ?>
          <div class="alert alert-danger d-flex gap-2 align-items-start" role="alert">
            <i class="bi bi-exclamation-circle-fill mt-1" aria-hidden="true"></i>
            <span><?= e($themeError) ?></span>
          </div>
        <?php endif; ?>

        <p class="dv-doc-meta mb-3">Your theme choice is saved to your account and applied whenever you sign in.</p>

        <form method="post" action="<?= e(url('profile.php')) ?>">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update_theme">

          <div class="dv-theme-options mb-3" role="radiogroup" aria-label="Theme preference">
            <label class="dv-theme-option">
              <input type="radio" name="theme" value="light"<?= $account['theme_preference'] === 'light' ? ' checked' : '' ?>>
              <span class="dv-theme-option-body">
                <span class="dv-theme-option-icon"><i class="bi bi-sun" aria-hidden="true"></i></span>
                <span>
                  <strong>Light mode</strong>
                  <small>Frosted surfaces over the light mesh backdrop</small>
                </span>
              </span>
            </label>

            <label class="dv-theme-option">
              <input type="radio" name="theme" value="dark"<?= $account['theme_preference'] === 'dark' ? ' checked' : '' ?>>
              <span class="dv-theme-option-body">
                <span class="dv-theme-option-icon"><i class="bi bi-moon-stars" aria-hidden="true"></i></span>
                <span>
                  <strong>Dark mode</strong>
                  <small>Black and dark ash low-glare workspace</small>
                </span>
              </span>
            </label>
          </div>

          <button type="submit" class="btn btn-primary w-100">
            <i class="bi bi-palette me-1" aria-hidden="true"></i>Save appearance
          </button>
        </form>
      </div>
    </section>

    <!-- Account summary -->
    <aside class="dv-card" aria-labelledby="account-summary-heading">
      <div class="dv-card-header">
        <h2 class="h6 m-0" id="account-summary-heading">Account overview</h2>
      </div>
      <div class="dv-card-body">
        <dl class="dv-profile-meta mb-0">
          <div>
            <dt>Signed in as</dt>
            <dd><?= e($account['name']) ?></dd>
          </div>
          <div>
            <dt>Email</dt>
            <dd><?= e($account['email']) ?></dd>
          </div>
          <div>
            <dt>Account role</dt>
            <dd><span class="dv-filetype-badge"><?= e(strtoupper($account['role'])) ?></span></dd>
          </div>
          <div>
            <dt>Member since</dt>
            <dd><?= e(dv_profile_format_date($account['created_at'])) ?></dd>
          </div>
        </dl>
      </div>
    </aside>
  </div>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
