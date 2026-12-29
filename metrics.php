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
  <title>Project Tracker — Metrics</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <h1 class="app-title">Flow Metrics</h1>
      <div class="header-actions">
        <button class="btn btn-ghost" onclick="window.location.href='index.php'">Grid View</button>
        <button class="btn btn-secondary" onclick="window.location.href='board.php'">Board</button>
        <button class="btn btn-ghost" id="logoutBtn">Sign Out</button>
      </div>
    </div>
  </header>

  <main class="main-content">
    <div class="loading-state" id="metricsLoading">
      <div class="spinner"></div>
      <p>Computing metrics...</p>
    </div>

    <div id="metricsContent" style="display: none;">
      <section class="metrics-averages" id="metricsAverages"></section>

      <section class="results-section">
        <div class="results-header">
          <h2 class="results-title">By Project</h2>
          <span class="results-count" id="metricsCount"></span>
        </div>
        <div class="table-container">
          <table class="projects-table" id="metricsTable">
            <thead>
              <tr>
                <th>Project</th>
                <th>Lane</th>
                <th>Current Status</th>
                <th>In Current Status</th>
                <th>Time In Progress</th>
                <th>Time In Review</th>
                <th>Lead Time (Next→Done)</th>
              </tr>
            </thead>
            <tbody id="metricsTableBody"></tbody>
          </table>
        </div>
      </section>
    </div>
  </main>

  <div class="toast" id="toast"></div>

  <script src="js/metrics.js?v=<?= filemtime(__DIR__ . '/js/metrics.js') ?>"></script>
</body>
</html>
