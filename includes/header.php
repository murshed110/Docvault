<?php
declare(strict_types=1);

/**
 * header.php - opens the page. Set these variables BEFORE including it:
 *   $pageTitle  string                 e.g. 'Dashboard'
 *   $layout     'public' | 'app'       default 'public'
 *   $activeNav  string                 sidebar item to highlight (app layout)
 */
$pageTitle  = $pageTitle ?? '';
$layout     = $layout ?? 'public';
$activeNav  = $activeNav ?? '';
$currentUser = $_SESSION['user'] ?? null;
$userTheme   = is_array($currentUser) && in_array($currentUser['theme_preference'] ?? '', ['light', 'dark'], true)
    ? (string) $currentUser['theme_preference']
    : null;
$initialTheme = $userTheme ?? 'dark';
$appName    = (string) config('name');
$fullTitle  = $pageTitle !== '' ? $pageTitle . ' - ' . $appName : $appName;
$cssVersion = (string) @filemtime(BASE_PATH . '/assets/css/app.css');
$jsVersion  = (string) @filemtime(BASE_PATH . '/assets/js/app.js');
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="<?= e($initialTheme) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
  <title><?= e($fullTitle) ?></title>

  <!-- Apply the saved theme before the page paints (account preference when signed in). -->
  <script>
    (function () {
      try {
        var accountTheme = <?= $userTheme !== null ? json_encode($userTheme) : 'null' ?>;
        var t = accountTheme || localStorage.getItem('dv-theme') || 'dark';
        if (accountTheme) { localStorage.setItem('dv-theme', accountTheme); }
        document.documentElement.setAttribute('data-bs-theme', t);
        if (localStorage.getItem('dv-sidebar-collapsed') === '1') {
          document.documentElement.setAttribute('data-sidebar-collapsed', 'true');
        }
      } catch (e) {}
    })();
  </script>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600&display=swap">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
  <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= e($cssVersion) ?>">
</head>
<body data-flashes="<?= e(json_encode(pull_flashes(), JSON_UNESCAPED_UNICODE)) ?>"<?= $userTheme !== null ? ' data-theme-endpoint="' . e(url('profile.php')) . '"' : '' ?>>
<a class="dv-skip-link" href="#main">Skip to main content</a>

<?php if ($layout === 'app'): ?>
<div class="dv-shell">
  <?php require BASE_PATH . '/includes/sidebar.php'; ?>
  <div class="dv-main">
    <div class="dv-topbar d-lg-none">
      <button type="button" class="dv-icon-btn" data-bs-toggle="offcanvas" data-bs-target="#dvSidebar"
              aria-controls="dvSidebar" aria-label="Open menu"><i class="bi bi-list" aria-hidden="true"></i></button>
      <a class="dv-brand" href="<?= e(url('dashboard.php')) ?>">
        <span class="dv-brand-mark"><i class="bi bi-safe2-fill" aria-hidden="true"></i></span><?= e($appName) ?>
      </a>
      <button type="button" class="dv-icon-btn" data-theme-toggle aria-pressed="false" aria-label="Dark mode">
        <i class="bi bi-moon-stars" aria-hidden="true"></i>
      </button>
    </div>
    <main id="main" class="dv-content" tabindex="-1">
      <div class="dv-sidebar-reopen d-none d-lg-flex">
        <button type="button" class="btn btn-sm btn-outline-primary dv-sidebar-reopen-btn"
                data-sidebar-toggle aria-controls="dvSidebar" aria-expanded="false">
          <i class="bi bi-layout-sidebar me-1" aria-hidden="true"></i>Open menu
        </button>
      </div>
<?php else: ?>
<header class="dv-public-nav">
  <div class="container dv-public-nav-inner py-2">
    <a class="dv-brand" href="<?= e(url('index.php')) ?>">
      <span class="dv-brand-mark"><i class="bi bi-safe2-fill" aria-hidden="true"></i></span><?= e($appName) ?>
    </a>
    <nav class="dv-public-actions" aria-label="Account">
      <a class="btn btn-outline-primary" href="<?= e(url('login.php')) ?>">Sign in</a>
      <a class="btn btn-primary" href="<?= e(url('register.php')) ?>">Create account</a>
    </nav>
    <button type="button" class="dv-icon-btn" data-theme-toggle aria-pressed="false" aria-label="Dark mode">
      <i class="bi bi-moon-stars" aria-hidden="true"></i>
    </button>
  </div>
</header>
<main id="main" class="container py-5" tabindex="-1">
<?php endif; ?>
