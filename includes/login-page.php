<?php
/** Sign-in screen (local accounts created through setup.php). */
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in · <?= e(config('APP_NAME')) ?></title><link rel="stylesheet" href="assets/style.css"></head>
<body class="login-body">
<div class="login-card">
  <div class="seal">C</div>
  <h1><?= e(config('APP_NAME')) ?></h1>
  <p>Sign in to the operations ledger.</p>
  <?php if (isset($_GET['installed'])): ?><div class="alert">Setup complete. Sign in with the admin account you just created.</div><?php endif; ?>
  <?php foreach (take_flashes() as $f): ?><div class="alert <?= $f['type'] === 'error' ? 'danger' : '' ?>"><?= e($f['message']) ?></div><?php endforeach; ?>
  <form method="post" action="index.php?page=login">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="action" value="login">
    <input type="hidden" name="return_page" value="login">
    <label>Email<input type="email" name="email" required autocomplete="username"></label>
    <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
    <button class="btn primary">Sign in</button>
  </form>
  <small><a href="public-totalizator.php">Public Lottery results</a></small>
</div>
</body></html>
