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
  <title>Registry — Project Tracker</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <div class="header-left">
        <button class="btn-back" id="headerBackBtn">← Back</button>
        <h1 class="app-title">Registry</h1>
      </div>
    </div>
  </header>

  <main class="main-content">
    <div class="reg-container">
      <p class="reg-intro">
        The one place brand, channel, platform, product-type, season and holiday names are kept.
        Every other app and skill reads them from here (docs/Registry_Spec.md). Renaming something here
        does not reach an app that stored the old name as text &mdash; the page lists those when you rename.
      </p>

      <div class="reg-banner" id="regSchemaBanner" hidden></div>

      <nav class="reg-tabs" role="tablist" aria-label="Registry sections">
        <button class="reg-tab" role="tab" data-tab="brands" aria-selected="true">Brands &amp; Channels</button>
        <button class="reg-tab" role="tab" data-tab="platforms">Platforms &amp; Accounts</button>
        <button class="reg-tab" role="tab" data-tab="types">Product Types</button>
        <button class="reg-tab" role="tab" data-tab="seasons">Seasons &amp; Holidays</button>
        <button class="reg-tab" role="tab" data-tab="events">Events</button>
        <button class="reg-tab" role="tab" data-tab="giveaways">Giveaways</button>
        <button class="reg-tab" role="tab" data-tab="planning">Planning</button>
        <button class="reg-tab" role="tab" data-tab="health">Health <span class="reg-count" id="regHealthCount"></span></button>
      </nav>

      <div class="loading-state" id="regLoading">
        <div class="spinner"></div>
        <p>Loading the registry...</p>
      </div>

      <!-- Each panel is painted by js/registry.js. -->
      <section class="reg-panel" id="panel-brands" role="tabpanel"></section>
      <section class="reg-panel" id="panel-platforms" role="tabpanel" hidden></section>
      <section class="reg-panel" id="panel-types" role="tabpanel" hidden></section>
      <section class="reg-panel" id="panel-seasons" role="tabpanel" hidden></section>
      <section class="reg-panel" id="panel-events" role="tabpanel" hidden></section>
      <section class="reg-panel" id="panel-giveaways" role="tabpanel" hidden></section>
      <section class="reg-panel" id="panel-planning" role="tabpanel" hidden></section>
      <section class="reg-panel" id="panel-health" role="tabpanel" hidden></section>
    </div>
  </main>

  <!-- One form modal, built from a field list each time it opens. -->
  <div class="modal-overlay" id="regModal" style="display: none;">
    <div class="modal modal-wide" role="dialog" aria-modal="true" aria-labelledby="regModalTitle">
      <div class="modal-header">
        <h2 class="modal-title" id="regModalTitle"></h2>
        <button class="modal-close" type="button" id="regModalClose" aria-label="Close">&times;</button>
      </div>
      <form id="regModalForm" novalidate>
        <div class="modal-body modal-body-scroll" id="regModalBody"></div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" id="regModalCancel">Cancel</button>
          <button type="submit" class="btn btn-primary" id="regModalSave">Save</button>
        </div>
      </form>
    </div>
  </div>

  <div class="toast" id="toast" role="status" aria-live="polite"></div>

  <script src="js/create-project.js?v=<?= filemtime(__DIR__ . '/js/create-project.js') ?>"></script>
  <script src="js/registry.js?v=<?= filemtime(__DIR__ . '/js/registry.js') ?>"></script>
</body>
</html>
