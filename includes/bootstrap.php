<?php
/**
 * Coalition Ledger core: configuration, database access, sessions, CSRF,
 * role-based permissions, audit log and the admin layout.
 *
 * This is the minimum shared core needed to run the Lottery (totalizator)
 * module on its own. The full Ledger adds contracts, payroll, inventory,
 * caravans and weekly planning on top of the same helpers and tables.
 */
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
}

$configFile = __DIR__ . '/../config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Missing config.php. Copy config.example.php to config.php and fill in your database details.');
}
$GLOBALS['app_config'] = require $configFile;
date_default_timezone_set((string)config('TIMEZONE', 'UTC'));

function config(string $key, mixed $default = null): mixed {
    return $GLOBALS['app_config'][$key] ?? $default;
}

/* ---------------------------------------------------------------- database */

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', config('DB_HOST'), config('DB_PORT', '3306'), config('DB_NAME'));
        $pdo = new PDO($dsn, (string)config('DB_USER'), (string)config('DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Keep MySQL NOW() in step with PHP time(): draw times are compared on both sides.
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

/** All rows of a query. */
function q(string $sql, array $params = []): array {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** First row of a query, or null. */
function one(string $sql, array $params = []): ?array {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/** First column of the first row. */
function scalar(string $sql, array $params = []): mixed {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    return $value === false ? null : $value;
}

function table_exists(string $table): bool {
    return (bool)scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$table]);
}

/* ------------------------------------------------------------------ output */

function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money(mixed $amount): string {
    $amount = (float)$amount;
    $decimals = abs($amount - round($amount)) < 0.005 ? 0 : 2;
    return number_format($amount, $decimals) . ' ' . config('CURRENCY_LABEL', 'septims');
}

function redirect(string $page = 'totalizator', array $query = []): never {
    $query = ['page' => $page] + $query;
    header('Location: index.php?' . http_build_query($query));
    exit;
}

function flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array {
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/* -------------------------------------------------------------------- csrf */

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function verify_csrf(): void {
    $sent = (string)($_POST['csrf'] ?? '');
    if ($sent === '' || !hash_equals(csrf_token(), $sent)) {
        throw new RuntimeException('Your session expired. Please reload the page and try again.');
    }
}

/* ------------------------------------------------------- auth and permissions */

/** Role => permissions. 'admin' implicitly has every permission. */
function role_permissions(): array {
    return [
        'admin'   => ['*'],
        'manager' => ['treasury.view', 'totalizator.view', 'totalizator.sell', 'totalizator.payout', 'totalizator.manage'],
        'cashier' => ['treasury.view', 'totalizator.view', 'totalizator.sell', 'totalizator.payout'],
        'clerk'   => ['totalizator.view', 'totalizator.sell'],
        'worker'  => ['totalizator.view'],
    ];
}

function user(): ?array {
    static $cached = false;
    if ($cached !== false) return $cached;
    $id = (int)($_SESSION['user_id'] ?? 0);
    $cached = $id ? one('SELECT id,name,coalition_name,email,role,active FROM users WHERE id=? AND active=1', [$id]) : null;
    return $cached;
}

function can(string $permission): bool {
    $u = user();
    if (!$u) return false;
    $perms = role_permissions()[$u['role']] ?? [];
    return in_array('*', $perms, true) || in_array($permission, $perms, true);
}

function require_login(): void {
    if (!user()) redirect('login');
}

function require_permission(string $permission): void {
    require_login();
    if (!can($permission)) {
        http_response_code(403);
        throw new RuntimeException('You do not have permission to do that.');
    }
}

function attempt_login(string $email, string $password): bool {
    $row = one('SELECT id,password_hash FROM users WHERE email=? AND active=1', [mb_strtolower(trim($email))]);
    if (!$row || !password_verify($password, (string)$row['password_hash'])) return false;
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$row['id'];
    return true;
}

function logout(): void {
    $_SESSION = [];
    session_regenerate_id(true);
}

/* ------------------------------------------------------------------- audit */

function audit(string $action, string $entityType, int|string|null $entityId = null, string $details = ''): void {
    db()->prepare('INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details,created_at) VALUES(?,?,?,?,?,NOW())')
        ->execute([user()['id'] ?? null, $action, $entityType, $entityId === null ? null : (int)$entityId, mb_substr($details, 0, 2000)]);
}

/* ---------------------------------------------------------- schema / setup */

function coalition_schema_version(): string {
    return '2-standalone-lottery';
}

/** Tables the app needs; returns human-readable problems (empty when healthy). */
function coalition_schema_issues(): array {
    $issues = [];
    foreach (['users', 'app_meta', 'treasury_transactions', 'lookup_options', 'audit_logs', 'totalizator_games', 'totalizator_draws', 'totalizator_tickets'] as $table) {
        if (!table_exists($table)) $issues[] = 'Missing table ' . $table;
    }
    return $issues;
}

function coalition_is_installed(): bool {
    try {
        return !coalition_schema_issues() && (int)scalar('SELECT COUNT(*) FROM users') > 0;
    } catch (Throwable $ignored) {
        return false;
    }
}

/** setup.php may run while there is no admin yet, or for a signed-in admin. */
function coalition_require_setup_access(): void {
    try {
        $hasUsers = table_exists('users') && (int)scalar('SELECT COUNT(*) FROM users') > 0;
    } catch (Throwable $e) {
        http_response_code(500);
        exit('Database connection failed. Check config.php. ' . (config('DEBUG') ? e($e->getMessage()) : ''));
    }
    if ($hasUsers && !(user() && user()['role'] === 'admin')) {
        http_response_code(403);
        exit('Setup is already complete. Sign in as an admin to run migrations again.');
    }
}

function coalition_log_exception(Throwable $e, string $context): void {
    error_log('[Coalition Ledger] ' . $context . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
}

/* ------------------------------------------------------------------ layout */

function header_html(string $title): void {
    $u = user();
    $page = (string)($_GET['page'] ?? 'totalizator');
    $nav = [];
    if (can('totalizator.view')) $nav['totalizator'] = 'Lottery';
    if (can('treasury.view')) $nav['treasury'] = 'Treasury';
    if (can('audit.view')) $nav['audit'] = 'Audit log';
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?> · <?= e(config('APP_NAME')) ?></title>
<link rel="stylesheet" href="assets/style.css"></head>
<body>
<aside>
  <div class="brand"><div class="seal small">C</div><div><strong><?= e(config('APP_NAME')) ?></strong><small>Operations &amp; treasury</small></div></div>
  <nav>
    <?php foreach ($nav as $key => $label): ?><a href="index.php?page=<?= e($key) ?>" class="<?= $page === $key ? 'active' : '' ?>"><?= e($label) ?></a><?php endforeach; ?>
    <a href="public-totalizator.php" target="_blank" rel="noopener">Public results</a>
  </nav>
  <a class="logout" href="index.php?page=logout">Sign out · <?= e($u['coalition_name'] ?: $u['name']) ?></a>
</aside>
<main class="app">
  <header><div><h1><?= e($title) ?></h1><p><?= e(ucfirst((string)$u['role'])) ?> access</p></div></header>
  <?php foreach (take_flashes() as $f): ?><div class="alert <?= $f['type'] === 'error' ? 'danger' : '' ?>"><?= e($f['message']) ?></div><?php endforeach;
}

function footer_html(): void {
    ?>
  <footer><?= e(config('APP_NAME')) ?> · every change is recorded in the audit log</footer>
</main>
<script>
document.addEventListener('click', event => {
  const el = event.target.closest('[data-confirm]');
  if (el && !confirm(el.dataset.confirm)) event.preventDefault();
});
document.querySelectorAll('[data-table-search]').forEach(input => {
  const table = document.querySelector(input.dataset.tableSearch);
  if (!table) return;
  input.addEventListener('input', () => {
    const term = input.value.trim().toLowerCase();
    [...table.querySelectorAll('tr')].slice(1).forEach(row => { row.hidden = term !== '' && !row.textContent.toLowerCase().includes(term); });
  });
});
</script>
</body></html><?php
}

require_once __DIR__ . '/totalizator.php';
