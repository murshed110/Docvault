<?php
declare(strict_types=1);

/** footer.php - closes the page opened by header.php. */
$layout = $layout ?? 'public';
$jsVersion = (string) @filemtime(BASE_PATH . '/assets/js/app.js');
?>
<?php if ($layout === 'app'): ?>
    </main>
  </div><!-- /.dv-main -->
</div><!-- /.dv-shell -->
<?php else: ?>
</main>
<footer class="dv-public-footer">
  <div class="container py-4">&copy; <?= e(date('Y')) ?> <?= e(config('name')) ?>. Your documents stay private to your account.</div>
</footer>
<?php endif; ?>

<div id="dvToastArea" class="toast-container position-fixed bottom-0 end-0 p-3" aria-live="polite"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= e(url('assets/js/app.js')) ?>?v=<?= e($jsVersion) ?>"></script>
<?= $extraScripts ?? '' ?>
</body>
</html>
