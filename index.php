<?php
declare(strict_types=1);

/** Public home page and signed-in entry point. */
require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

if (Auth::check() && is_file(BASE_PATH . '/dashboard.php')) {
    redirect('dashboard.php');
}

$signedInUser = Auth::user();

$pageTitle = 'Welcome';
$layout = 'public';
require BASE_PATH . '/includes/header.php';
?>
<div class="dv-home-page">
  <section class="dv-home-hero dv-card" aria-labelledby="home-title">
    <div class="dv-home-copy">
      <h1 id="home-title">Your important documents, all in one safe place.</h1>
      <p class="dv-home-intro">Keep the papers your family relies on organised, easy to find, and private to your account.</p>

      <?php if ($signedInUser !== null): ?>
        <div class="dv-home-signed-in">
          <p class="mb-1"><strong>Welcome, <?= e($signedInUser['name']) ?></strong></p>
          <p class="text-body-secondary mb-3"><?= e($signedInUser['email']) ?></p>
          <div class="d-flex flex-wrap gap-2">
            <?php if (is_file(BASE_PATH . '/dashboard.php')): ?>
              <a class="btn btn-primary" href="<?= e(url('dashboard.php')) ?>">
                <i class="bi bi-grid-1x2 me-1" aria-hidden="true"></i>Open your vault
              </a>
            <?php endif; ?>
            <form method="post" action="<?= e(url('logout.php')) ?>" class="m-0">
              <?= Csrf::field() ?>
              <button type="submit" class="btn btn-outline-primary">
                <i class="bi bi-box-arrow-right me-1" aria-hidden="true"></i>Sign out
              </button>
            </form>
            <?php if (config('debug')): ?>
              <a class="btn btn-outline-secondary" href="<?= e(url('setup_check.php')) ?>">
                <i class="bi bi-clipboard2-check me-1" aria-hidden="true"></i>Setup check
              </a>
            <?php endif; ?>
          </div>
        </div>
      <?php else: ?>
        <div class="dv-home-actions">
          <a class="btn btn-primary btn-lg" href="<?= e(url('register.php')) ?>">
            <i class="bi bi-person-plus me-1" aria-hidden="true"></i>Create account
          </a>
          <a class="btn btn-outline-primary btn-lg" href="<?= e(url('login.php')) ?>">
            <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Sign in
          </a>
        </div>
        <p class="dv-home-note"><i class="bi bi-lock-fill" aria-hidden="true"></i> Private by design. Your documents belong to you.</p>
      <?php endif; ?>
    </div>

    <div class="dv-home-art" aria-hidden="true">
      <div class="dv-vault-preview">
        <div class="dv-vault-topline">
          <span class="dv-vault-brand"><span class="dv-brand-mark"><i class="bi bi-safe2-fill"></i></span> Your vault</span>
          <i class="bi bi-three-dots" aria-hidden="true"></i>
        </div>
        <div class="dv-vault-summary">
          <span class="dv-vault-summary-icon"><i class="bi bi-folder2-open"></i></span>
          <span><strong>Family documents</strong><small>3 documents in your vault</small></span>
        </div>
        <div class="dv-vault-file">
          <span class="dv-vault-file-icon"><i class="bi bi-file-earmark-text"></i></span>
          <span><strong>Home insurance</strong><small>PDF document</small></span>
          <span class="dv-badge dv-badge-valid"><i class="bi bi-check-circle-fill"></i>Valid</span>
        </div>
        <div class="dv-vault-file">
          <span class="dv-vault-file-icon"><i class="bi bi-file-earmark-person"></i></span>
          <span><strong>Vehicle cover</strong><small>PDF document</small></span>
          <span class="dv-badge dv-badge-soon"><i class="bi bi-clock-fill"></i>Expiring soon</span>
        </div>
        <div class="dv-vault-file">
          <span class="dv-vault-file-icon"><i class="bi bi-file-earmark-person"></i></span>
          <span><strong>Family records</strong><small>PDF document</small></span>
          <span class="dv-badge dv-badge-expired"><i class="bi bi-exclamation-octagon-fill"></i>Expired</span>
        </div>
        <div class="dv-vault-footer"><i class="bi bi-lock-fill" aria-hidden="true"></i> Only you can access your vault</div>
      </div>
    </div>
  </section>

  <section class="dv-home-benefits" aria-label="DocVault benefits">
    <article class="dv-benefit">
      <span class="dv-benefit-icon"><i class="bi bi-folder2-open" aria-hidden="true"></i></span>
      <div><h2>Private storage</h2><p>Keep important personal documents private to your account.</p></div>
    </article>
    <article class="dv-benefit">
      <span class="dv-benefit-icon"><i class="bi bi-calendar-check" aria-hidden="true"></i></span>
      <div><h2>Expiry tracking</h2><p>See which documents are valid, expiring soon, or expired.</p></div>
    </article>
    <article class="dv-benefit">
      <span class="dv-benefit-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
      <div><h2>Family organisation</h2><p>Keep the paperwork your household relies on in one place.</p></div>
    </article>
  </section>

  <?php if (config('debug')): ?>
    <p class="dv-home-setup"><a href="<?= e(url('setup_check.php')) ?>">
      <i class="bi bi-clipboard2-check me-1" aria-hidden="true"></i>View setup check
    </a></p>
  <?php endif; ?>
</div>
<?php require BASE_PATH . '/includes/footer.php'; ?>
