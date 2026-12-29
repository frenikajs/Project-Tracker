<?php
require_once __DIR__ . '/config/auth_check.php';
requireAuthRedirect();
require_once __DIR__ . '/config/pretty-links.php';
require_once __DIR__ . '/config/utm.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?= csrfMetaTag() ?>
  <script src="js/csrf.js?v=<?= filemtime(__DIR__ . '/js/csrf.js') ?>"></script>
  <script src="js/confirm-dialog.js?v=<?= filemtime(__DIR__ . '/js/confirm-dialog.js') ?>"></script>
  <title>Links — Project Tracker</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <div class="header-left">
        <button class="btn-back" id="headerBackBtn">← Back</button>
        <h1 class="app-title">Links</h1>
      </div>
      <div class="header-actions">
        <button class="btn btn-ghost" onclick="window.location.href='index.php'">Grid View</button>
        <button class="btn btn-ghost" onclick="window.location.href='metrics.php'">Metrics</button>
        <button class="btn btn-ghost" id="logoutBtn">Sign Out</button>
      </div>
    </div>
  </header>

  <main class="main-content">
    <div class="diag-container">

      <div class="diag-section">
        <h2 class="diag-section-title">Add Links</h2>
        <p class="diag-section-desc">
          One per line, as <code>Name | URL</code>. A tab works as the separator too, so a paste
          straight out of a spreadsheet lands correctly, and a line that is only a URL is named
          after where it points. The short link is built from the name.
        </p>

        <textarea
          id="pasteInput"
          class="form-input form-textarea link-paste"
          rows="5"
          placeholder="Summer Sale | https://www.etsy.com/listing/1234567890/…&#10;Printer Paper | https://www.amazon.com/…"
          spellcheck="false"
        ></textarea>

        <div class="link-paste-actions">
          <button class="btn btn-primary" id="addLinksBtn">Add &amp; Copy</button>
          <span class="form-hint" id="addHint">The new short links go straight to your clipboard.</span>
        </div>
      </div>

      <div class="diag-section">
        <div class="link-toolbar">
          <h2 class="diag-section-title">Your Links</h2>
          <span class="results-count" id="linkCount"></span>
        </div>

        <p class="diag-section-desc">
          Every <strong>Copy</strong> on this page — and the one after adding — hands you the link
          in the platform selected here. A platform tags the link so the click shows up in Metrics
          under the link's slug; <strong>Plain</strong> is the untagged link, for a bio or a
          printed page where there is nothing to attribute it to.
        </p>

        <div class="link-controls">
          <div class="link-control">
            <label class="form-label" for="platformSelect">Copy as</label>
            <select id="platformSelect" class="form-input form-select"></select>
          </div>
          <div class="link-control link-control-grow">
            <label class="form-label" for="linkSearch">Search</label>
            <input type="text" id="linkSearch" class="form-input" placeholder="Name, slug or target…" autocomplete="off">
          </div>
          <button class="btn btn-secondary" id="copyAllBtn">Copy All Shown</button>
        </div>

        <div class="loading-state" id="linkLoading">
          <div class="spinner"></div>
          <p>Loading links...</p>
        </div>

        <div class="diag-list" id="linkList"></div>

        <div class="diag-empty" id="linkEmpty" style="display: none;">
          No links yet. Paste some above.
        </div>
      </div>

    </div>
  </main>

  <!--
    Edit. The slug sits behind its own confirmation because it is the half of
    the link that has already been printed in captions: renaming is free,
    re-slugging breaks every copy of the old one.
  -->
  <div class="modal-overlay" id="editModal" style="display: none;">
    <div class="modal">
      <div class="modal-header">
        <h2 class="modal-title">Edit Link</h2>
        <button type="button" class="modal-close" id="closeEditModal" aria-label="Close">&#10005;</button>
      </div>
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label" for="editName">Name</label>
          <input type="text" id="editName" class="form-input" maxlength="150" autocomplete="off">
        </div>

        <div class="form-group">
          <label class="form-label" for="editUrl">Target URL</label>
          <input type="text" id="editUrl" class="form-input" autocomplete="off" spellcheck="false">
          <small class="form-hint">Where the short link sends people. Changing it re-points every copy already posted — which is the point of the short link.</small>
        </div>

        <div class="form-group">
          <label class="form-label" for="editSlug">Slug</label>
          <input type="text" id="editSlug" class="form-input" maxlength="150" autocomplete="off" spellcheck="false" disabled>
          <small class="form-hint">
            <button type="button" class="btn btn-ghost btn-sm" id="unlockSlugBtn">Change slug…</button>
            Renaming the link leaves this alone on purpose. Changing it breaks every copy of the old link already posted.
          </small>
        </div>

        <p class="landing-modal-msg" id="editMsg" role="status" aria-live="polite"></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-danger" id="deleteLinkBtn">Delete</button>
        <button type="button" class="btn btn-secondary" id="cancelEditBtn">Cancel</button>
        <button type="button" class="btn btn-primary" id="saveLinkBtn">Save</button>
      </div>
    </div>
  </div>

  <!--
    All seven tagged variants of one link. Three near-identical URLs are
    unreadable in a list, and seven is worse — so they live behind a button,
    the same arrangement as the puzzle share links on the project form.
  -->
  <div class="modal-overlay" id="utmModal" style="display: none;">
    <div class="modal modal-scroll modal-wide">
      <div class="modal-header">
        <h2 class="modal-title">Platform Links</h2>
        <button type="button" class="modal-close" id="closeUtmModal" aria-label="Close">&#10005;</button>
      </div>
      <div class="modal-body">
        <p class="action-subtitle">
          <code id="utmModalName">&mdash;</code> — one tagged link per platform. The tag rides on the
          short link, so the click is counted here on the way past <em>and</em> still reaches the
          destination. Metrics files them under the slug.
        </p>
        <div class="puzzle-link-list" id="utmList"></div>
        <p class="landing-modal-msg" id="utmMsg"></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" id="utmDoneBtn">Done</button>
      </div>
    </div>
  </div>

  <div class="toast" id="toast"></div>

  <script>
    // From config/pretty-links.php and config/utm.php — the same one-definition
    // arrangement index.php and project-form.php use, so js/links.js holds no
    // copy of the base URL or the platform list to drift out of date.
    window.PRETTY_LINK_BASE = <?= json_encode(PRETTY_LINK_BASE) ?>;
    window.UTM_CHANNELS     = <?= json_encode(utmChannels()) ?>;   // registry platforms first (config/utm.php)
  </script>
  <script src="js/links.js?v=<?= filemtime(__DIR__ . '/js/links.js') ?>"></script>
</body>
</html>
