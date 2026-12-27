<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}

if (!empty($_SESSION['authenticated'])) {
    redirect('index.php');
}

$loginError = $_SESSION['login_error'] ?? null;
unset($_SESSION['login_error']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin Login | School ICT Monitor</title>
  <link rel="icon" type="image/png" sizes="192x192" href="assets/images/favicon/dcp-192.png?v=20261130">
  <link rel="shortcut icon" href="assets/images/favicon/favicon.ico?v=20261130">
  <link rel="apple-touch-icon" href="assets/images/favicon/apple-touch-icon.png?v=20261130">
  <?php dcpStyles(); ?>
</head>
<body class="login-page">
  <main class="login-shell">
    <section class="login-card">
      <div class="login-emblem system-login-logo"><img src="assets/images/dcp-logo.webp?v=20261130" alt="DCP Portal logo" width="222" height="256"></div>
      <p class="login-kicker">Schools Division of Leyte</p>
      <h1>Welcome back</h1>
      <p class="subtitle">Sign in to manage school packages, devices, personnel, connectivity, and school submissions.</p>
      <?php if ($loginError): ?><div class="flash error"><?= e($loginError) ?></div><?php endif; ?>
      <form method="post" action="index.php" class="login-form">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="login">
        <div><label for="username">Username</label><input required autofocus autocomplete="username" id="username" name="username" placeholder="Enter your username"></div>
        <div><label for="password">Password</label><input required autocomplete="current-password" id="password" name="password" type="password"></div>
        <button class="btn" type="submit">Sign in as Admin</button>
      </form>
      <p class="login-footnote">Need access? Contact your division ICT administrator.</p>
      <p class="login-footnote"><a href="school-portal.php"><span class="button-icon-symbol" aria-hidden="true">arrow_back</span>School sign-in</a></p>
    </section>
  </main>
<?php dcpScripts(true); ?>
</body>
</html>
