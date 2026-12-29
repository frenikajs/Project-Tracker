<?php
require_once __DIR__ . '/config/auth_check.php';
requireAuthRedirect();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?= csrfMetaTag() ?>
  <script src="js/csrf.js?v=<?= filemtime(__DIR__ . '/js/csrf.js') ?>"></script>
  <script src="js/confirm-dialog.js?v=<?= filemtime(__DIR__ . '/js/confirm-dialog.js') ?>"></script>
  <title>Simply's Board</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <h1 class="app-title">Simply's Board</h1>
      <div class="header-actions">
        <button class="btn btn-ghost" onclick="window.location.href='index.php'">Grid View</button>
        <button class="btn btn-ghost" onclick="window.location.href='ideas.php'">Ideas</button>
        <button class="btn btn-ghost" onclick="window.location.href='metrics.php'">Metrics</button>
        <button class="btn btn-ghost" onclick="window.location.href='registry.php'">Registry</button>
        <button class="btn btn-primary" onclick="window.location.href='project-form.php'">+ New Project</button>
        <button class="btn btn-ghost" id="logoutBtn">Sign Out</button>
      </div>
    </div>
  </header>

  <main class="main-content board-main">
    <div class="registry-banner" id="registryHealthBanner" role="status" hidden></div>
    <div class="loading-state" id="boardLoading">
      <div class="spinner"></div>
      <p>Loading board...</p>
    </div>

    <div class="board" id="board" style="display: none;"></div>
  </main>

  <div class="toast" id="toast"></div>

  <script src="js/dod.js?v=<?= filemtime(__DIR__ . '/js/dod.js') ?>"></script>
  <script src="js/registry-banner.js?v=<?= filemtime(__DIR__ . '/js/registry-banner.js') ?>" defer></script>
  <script src="js/board.js?v=<?= filemtime(__DIR__ . '/js/board.js') ?>"></script>
</body>
</html>
