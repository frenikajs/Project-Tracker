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
  <title>Idea Board — Project Tracker</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <h1 class="app-title">Idea Board</h1>
      <div class="header-actions">
        <button class="btn btn-primary" id="newIdeaBtn" disabled>+ New Idea</button>
        <button class="btn btn-ghost" onclick="window.location.href='index.php'">Grid View</button>
        <button class="btn btn-ghost" onclick="window.location.href='board.php'">Board</button>
        <button class="btn btn-ghost" onclick="window.location.href='registry.php'">Registry</button>
        <button class="btn btn-ghost" id="logoutBtn">Sign Out</button>
      </div>
    </div>
  </header>

  <main class="main-content board-main">
    <div class="idea-filters">
      <input type="search" class="form-input" id="ideaSearch" placeholder="Search ideas" aria-label="Search ideas">
      <select class="form-input" id="ideaCategoryFilter" aria-label="Filter by category">
        <option value="">All categories</option>
      </select>
    </div>

    <div class="loading-state" id="ideasLoading">
      <div class="spinner"></div>
      <p>Loading ideas...</p>
    </div>
    <p class="field-error" id="ideasError" role="alert" hidden></p>

    <div class="idea-board" id="ideaBoard" hidden></div>
    <details class="idea-used" id="ideaUsed" hidden>
      <summary id="ideaUsedSummary"></summary>
      <ul class="idea-used-list" id="ideaUsedList"></ul>
    </details>
  </main>

  <!-- Add / edit one idea -->
  <div class="modal-overlay" id="ideaModal" style="display: none;">
    <div class="modal modal-wide" role="dialog" aria-modal="true" aria-labelledby="ideaModalTitle">
      <div class="modal-header">
        <h2 class="modal-title" id="ideaModalTitle"></h2>
        <button class="modal-close" type="button" data-close aria-label="Close">&times;</button>
      </div>
      <form id="ideaForm" novalidate>
        <div class="modal-body">
          <div class="idea-actions" id="ideaActions"></div>
          <div class="form-group">
            <label class="form-label" for="ideaTitle">Idea <span class="required">*</span></label>
            <input class="form-input" id="ideaTitle" maxlength="150" autocomplete="off">
          </div>
          <div class="form-group">
            <label class="form-label" for="ideaNotes">Notes</label>
            <textarea class="form-input form-textarea" id="ideaNotes" rows="5" maxlength="20000"></textarea>
          </div>
          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="ideaCategory">Category</label>
              <select class="form-input" id="ideaCategory"></select>
            </div>
            <div class="form-group" id="ideaStageGroup">
              <label class="form-label" for="ideaStage">Stage</label>
              <select class="form-input" id="ideaStage"></select>
            </div>
          </div>
          <div id="ideaProductFields">
            <div class="form-row-2">
              <div class="form-group">
                <label class="form-label" for="ideaType">Product type</label>
                <select class="form-input" id="ideaType"></select>
              </div>
              <div class="form-group">
                <label class="form-label" for="ideaChannel">Product line</label>
                <select class="form-input" id="ideaChannel"></select>
              </div>
            </div>
            <div class="form-group">
              <label class="form-label" for="ideaSeason">Season</label>
              <select class="form-input" id="ideaSeason"></select>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-danger idea-delete" id="ideaDelete">Delete</button>
          <button type="button" class="btn btn-secondary" data-close>Cancel</button>
          <button type="submit" class="btn btn-primary" id="ideaSave">Save</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Turn an idea into a project -->
  <div class="modal-overlay" id="projectModal" style="display: none;">
    <div class="modal modal-wide" role="dialog" aria-modal="true" aria-labelledby="projectModalTitle">
      <div class="modal-header">
        <h2 class="modal-title" id="projectModalTitle">Create Project</h2>
        <button class="modal-close" type="button" data-close aria-label="Close">&times;</button>
      </div>
      <form id="projectFromIdeaForm" novalidate>
        <div class="modal-body">
          <p class="diag-section-desc">Creates the project in Backlog. The idea's season carries over, and its notes go into the project's Notes.</p>
          <div class="form-group">
            <label class="form-label" for="npName">Project name <span class="required">*</span></label>
            <input class="form-input" id="npName" maxlength="150" autocomplete="off">
          </div>
          <div class="form-group">
            <label class="form-label" for="npSlug">Slug</label>
            <input class="form-input" id="npSlug" autocomplete="off" spellcheck="false">
            <span class="form-hint" id="npSlugHint"></span>
          </div>
          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="npType">Type <span class="required">*</span></label>
              <select class="form-input" id="npType"></select>
            </div>
            <div class="form-group">
              <label class="form-label" for="npChannel">Product line</label>
              <select class="form-input" id="npChannel"></select>
            </div>
          </div>
          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="npDate">Launch date</label>
              <input class="form-input" type="date" id="npDate">
              <span class="form-hint">Optional. Can be set on the project later.</span>
            </div>
            <div class="form-group" id="npPatreonGroup">
              <label class="form-label" for="npPatreon">Patreon early access</label>
              <input class="form-input" type="date" id="npPatreon">
              <span class="form-hint">Optional.</span>
            </div>
            <div class="form-group" id="npAccessGroup" hidden>
              <label class="form-label" for="npAccess">Access Live</label>
              <input class="form-input" type="date" id="npAccess">
              <span class="form-hint">Optional.</span>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-close>Cancel</button>
          <button type="submit" class="btn btn-primary" id="npSave">Create Project</button>
        </div>
      </form>
    </div>
  </div>

  <div class="toast" id="toast" role="status" aria-live="polite"></div>

  <script src="js/create-project.js?v=<?= filemtime(__DIR__ . '/js/create-project.js') ?>"></script>
  <script src="js/ideas.js?v=<?= filemtime(__DIR__ . '/js/ideas.js') ?>"></script>
</body>
</html>
