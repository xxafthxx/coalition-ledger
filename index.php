<?php
/**
 * Front controller: index.php?page=<name> for screens, POST with an "action" field for changes.
 */
require __DIR__ . '/includes/bootstrap.php';

if (!coalition_is_installed()) {
    header('Location: setup.php');
    exit;
}

$page = (string)($_GET['page'] ?? 'totalizator');

/* ---------------------------------------------------------------- actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $returnPage = preg_replace('/[^a-z_]/', '', (string)($_POST['return_page'] ?? $page)) ?: 'totalizator';
    try {
        verify_csrf();
        if ($action === 'login') {
            if (attempt_login((string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''))) redirect('totalizator');
            flash('error', 'Wrong email or password.');
            redirect('login');
        }
        require_login();
        if (str_starts_with($action, 'totalizator_')) {
            require __DIR__ . '/includes/totalizator-actions.php';
        }
        throw new RuntimeException('Unknown action.');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        $known = $e instanceof RuntimeException || $e instanceof InvalidArgumentException;
        if (!$known) coalition_log_exception($e, 'action ' . $action);
        flash('error', $known || config('DEBUG') ? $e->getMessage() : 'Something went wrong. The error has been logged.');
        redirect($returnPage);
    }
}

/* ------------------------------------------------------------------ pages */
try {
    switch ($page) {
        case 'login':
            if (user()) redirect('totalizator');
            require __DIR__ . '/includes/login-page.php';
            break;
        case 'logout':
            logout();
            redirect('login');
        case 'treasury':
            require __DIR__ . '/includes/treasury-page.php';
            break;
        case 'audit':
            require __DIR__ . '/includes/audit-page.php';
            break;
        case 'totalizator':
        default:
            require_login();
            require __DIR__ . '/includes/totalizator-page.php';
    }
} catch (Throwable $e) {
    coalition_log_exception($e, 'page ' . $page);
    if (!headers_sent()) http_response_code($e->getCode() === 403 || http_response_code() === 403 ? 403 : 500);
    echo '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="assets/style.css"><main style="max-width:640px;margin:10vh auto;padding:24px"><div class="alert danger">'
        . e($e instanceof RuntimeException || config('DEBUG') ? $e->getMessage() : 'Something went wrong. The error has been logged.')
        . '</div><a class="btn" href="index.php">Back</a></main>';
}
