<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(Auth::check() ? app_home_path() : 'login.php');
}

if (!Csrf::validateRequest()) {
    flash('danger', 'Invalid security token. Please try signing out again.');
    redirect(Auth::check() ? app_home_path() : 'login.php');
}

Auth::logout();
flash('info', 'You have been signed out.');
redirect('login.php');
