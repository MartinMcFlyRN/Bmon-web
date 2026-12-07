<?php
/** @var string $title @var string $nav @var string $content @var array|null $user */
use Bmon\Web\Config;

$appName = (string) Config::get('app.name');
$isAdmin = ($user['role'] ?? '') === 'admin';
$tab = static fn (string $id): string => $nav === $id ? ' class="active" aria-current="page"' : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title !== '' ? "$title · $appName" : $appName) ?></title>
<link rel="icon" href="<?= e(url('/assets/logo.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(url('/assets/app.css')) ?>?v=<?= e(BMON_WEB_VERSION) ?>">
<script src="<?= e(url('/assets/app.js')) ?>?v=<?= e(BMON_WEB_VERSION) ?>" defer></script>
</head>
<body>
<header class="topbar">
  <a class="brand" href="<?= e(url('/')) ?>">
    <img src="<?= e(url('/assets/logo.svg')) ?>" alt="" width="26" height="26">
    <span><?= e($appName) ?></span>
  </a>
  <nav class="tabs" aria-label="Main">
    <a href="<?= e(url('/')) ?>"<?= $tab('dashboard') ?>>Dashboard</a>
    <a href="<?= e(url('/status')) ?>"<?= $tab('status') ?>>Status</a>
    <span class="tab-soon" title="Coming soon">Reports</span>
    <?php if ($isAdmin): ?>
      <?php $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
            $sub = static fn (string $p): string => str_starts_with($uri, url($p)) ? ' class="active" aria-current="page"' : '';
            $acSection = str_starts_with($uri, url('/agentconf/groups')) ? 'groups'
                : (str_starts_with($uri, url('/agentconf/templates')) ? 'templates'
                : (str_starts_with($uri, url('/agentconf/installer')) ? 'installer'
                : (str_starts_with($uri, url('/agentconf/monit-versions')) ? 'monit-versions'
                : (str_starts_with($uri, url('/inventory')) ? 'inventory' : 'manage')))); ?>
      <div class="tab-menu<?= $nav === 'agentconf' ? ' active' : '' ?>" data-menu>
        <button type="button" class="tab-menu-btn" aria-haspopup="true" aria-expanded="false">Agent <span class="caret" aria-hidden="true">▾</span></button>
        <div class="tab-menu-list" role="menu">
          <a role="menuitem" href="<?= e(url('/agentconf')) ?>"<?= $nav === 'agentconf' && $acSection === 'manage' ? ' class="active" aria-current="page"' : '' ?>>Manage</a>
          <a role="menuitem" href="<?= e(url('/inventory')) ?>"<?= $sub('/inventory') ?>>Inventory</a>
          <a role="menuitem" href="<?= e(url('/agentconf/groups')) ?>"<?= $sub('/agentconf/groups') ?>>Group Checks</a>
          <a role="menuitem" href="<?= e(url('/agentconf/templates')) ?>"<?= $sub('/agentconf/templates') ?>>Custom Templates</a>
          <a role="menuitem" href="<?= e(url('/agentconf/installer')) ?>"<?= $sub('/agentconf/installer') ?>>Monit Installer</a>
          <a role="menuitem" href="<?= e(url('/agentconf/monit-versions')) ?>"<?= $sub('/agentconf/monit-versions') ?>>Monit versions</a>
        </div>
      </div>
      <div class="tab-menu<?= $nav === 'admin' ? ' active' : '' ?>" data-menu>
        <button type="button" class="tab-menu-btn" aria-haspopup="true" aria-expanded="false">Admin <span class="caret" aria-hidden="true">▾</span></button>
        <div class="tab-menu-list" role="menu">
          <a role="menuitem" href="<?= e(url('/admin/users')) ?>"<?= $sub('/admin/users') ?>>Users</a>
          <a role="menuitem" href="<?= e(url('/admin/groups')) ?>"<?= $sub('/admin/groups') ?>>Service groups</a>
          <a role="menuitem" href="<?= e(url('/admin/config')) ?>"<?= $sub('/admin/config') ?>>Configuration</a>
          <a role="menuitem" href="<?= e(url('/admin/audit')) ?>"<?= $sub('/admin/audit') ?>>Audit log</a>
        </div>
      </div>
    <?php endif ?>
  </nav>
  <div class="usermenu">
    <a href="<?= e(url('/profile')) ?>"<?= $tab('profile') ?> title="My account">
      <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($user['full_name'] ?: $user['username'], 0, 1))) ?></span>
      <span class="uname"><?= e($user['username']) ?></span>
    </a>
    <form method="post" action="<?= e(url('/logout')) ?>">
      <?= csrf_field() ?>
      <button type="submit" class="linklike">Sign out</button>
    </form>
  </div>
</header>
<main class="container">
  <?php require __DIR__ . '/partials/flashes.php' ?>
  <?= $content ?>
</main>

<footer class="footer">Bmon-web <?= e(BMON_WEB_VERSION) ?></footer>
</body>
</html>
