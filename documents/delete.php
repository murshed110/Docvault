<?php
declare(strict_types=1);

/** Secure POST-only document deletion endpoint with CSRF and ownership verification. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once BASE_PATH . '/includes/auth.php';

require_auth();

$userId = Auth::id();
if ($userId === null) {
    redirect('login.php');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed');
}

if (!Csrf::validateRequest()) {
    flash('danger', 'Your session expired or the security token was invalid. Please try again.');
    redirect('documents/index.php');
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false) {
    flash('danger', 'That document could not be found.');
    redirect('documents/index.php');
}

$result = Document::delete($userId, $id);
if ($result['ok']) {
    flash('success', 'Document "' . $result['title'] . '" was deleted.');
} else {
    flash('danger', (string) ($result['error'] ?? 'Could not delete that document.'));
}

redirect('documents/index.php');
