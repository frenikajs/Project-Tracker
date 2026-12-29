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
  <title>Needs You — Project Tracker</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <h1 class="app-title">Needs You</h1>
      <div class="header-actions">
        <button class="btn btn-ghost" onclick="window.location.href='index.php'">Grid View</button>
        <button class="btn btn-ghost" onclick="window.location.href='board.php'">Board</button>
        <button class="btn btn-ghost" id="logoutBtn">Sign Out</button>
      </div>
    </div>
  </header>

  <main class="main-content needs-you">
    <p class="needs-intro">Everything the apps can't do for you, grouped by type, soonest first. These are your Priorities tasks: checking one off here checks it off there.</p>
    <div class="idea-filters">
      <select class="form-input" id="kindFilter" aria-label="Filter by type"><option value="">All types</option></select>
      <select class="form-input" id="whenFilter" aria-label="Filter by date">
        <option value="">Any date</option>
        <option value="0">Due today or overdue</option>
        <option value="7">Next 7 days</option>
        <option value="30">Next 30 days</option>
      </select>
      <select class="form-input" id="productFilter" aria-label="Filter by product"><option value="">All products</option></select>
    </div>
    <div class="loading-state" id="needsLoading"><div class="spinner"></div><p>Loading tasks...</p></div>
    <p class="field-error" id="needsError" role="alert" hidden></p>
    <div id="needsList"></div>
  </main>

  <div class="toast" id="toast" role="status"></div>
  <script src="js/needs-you.js?v=<?= filemtime(__DIR__ . '/js/needs-you.js') ?>"></script>
</body>
</html>
