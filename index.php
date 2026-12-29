<?php
require_once __DIR__ . '/config/auth_check.php';
requireAuthRedirect();
require_once __DIR__ . '/config/pretty-links.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?= csrfMetaTag() ?>
  <script src="js/csrf.js?v=<?= filemtime(__DIR__ . '/js/csrf.js') ?>"></script>
  <script src="js/confirm-dialog.js?v=<?= filemtime(__DIR__ . '/js/confirm-dialog.js') ?>"></script>
  <title>Project Tracker</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <h1 class="app-title">Project Tracker</h1>
      <div class="header-actions">
        <button class="btn btn-ghost" onclick="window.location.href='diagnostics.php'">Diagnostics</button>
        <button class="btn btn-secondary" onclick="window.location.href='board.php'">Board</button>
        <button class="btn btn-ghost" onclick="window.location.href='ideas.php'">Ideas</button>
        <button class="btn btn-ghost" onclick="window.location.href='metrics.php'">Metrics</button>
        <button class="btn btn-ghost" onclick="window.location.href='links.php'">Links</button>
        <button class="btn btn-ghost" onclick="window.location.href='registry.php'">Registry</button>
        <button class="btn btn-ghost" onclick="window.location.href='index.php?icebox=1'">Icebox</button>
        <button class="btn btn-ghost" onclick="window.location.href='index.php?archived=1'">Archive</button>
        <button class="btn btn-secondary" id="importBtn">Import JSON</button>
        <button class="btn btn-primary" onclick="window.location.href='project-form.php'">+ New Project</button>
        <button class="btn btn-ghost" id="logoutBtn">Sign Out</button>
      </div>
    </div>
  </header>

  <main class="main-content">
    <div class="registry-banner" id="registryHealthBanner" role="status" hidden></div>

    <div class="archive-banner" id="archiveBanner" style="display: none;">
      <span>📦 Showing <strong>archived</strong> projects — Done cards released on Etsy more than 60 days ago.</span>
      <a href="index.php">← Back to active projects</a>
    </div>

    <div class="archive-banner" id="iceboxBanner" style="display: none;">
      <span>🧊 Showing the <strong>Icebox</strong> — projects parked until you're ready for them. Open one and set its Status back to Backlog to bring it in.</span>
      <a href="index.php">← Back to active projects</a>
    </div>

    <section class="search-section">
      <div class="search-container">
        <input
          type="text"
          id="searchInput"
          class="search-input"
          placeholder="Search by project name..."
          autocomplete="off"
        >
        <select id="themeFilter" class="form-input form-select search-filter">
          <option value="">All Themes</option>
        </select>
        <button class="btn btn-secondary" id="clearBtn">Clear</button>
      </div>
    </section>

    <section class="results-section">
      <div class="results-header">
        <h2 class="results-title">Projects</h2>
        <span class="results-count" id="resultsCount"></span>
      </div>

      <div class="table-container">
        <div class="loading-state" id="loadingState">
          <div class="spinner"></div>
          <p>Loading projects...</p>
        </div>

        <div class="empty-state" id="emptyState" style="display: none;">
          <div class="empty-icon">📋</div>
          <p class="empty-message">No projects found</p>
          <p class="empty-sub">Try a different search or <a href="project-form.php">create a new project</a></p>
        </div>

        <table class="projects-table" id="projectsTable" style="display: none;">
          <!-- Every header sorts (sortProjects() in js/main.js). `data-sort` is
               the field on the project row; `data-sort-type` says how to compare
               it, since a date string and a name do not sort the same way. An
               unsorted header sitting beside sortable ones reads as broken, so
               they all sort rather than only the dates. -->
          <thead>
            <tr>
              <th data-sort="projectName" data-sort-type="text">Project Name</th>
              <th data-sort="status"      data-sort-type="text">Status</th>
              <th data-sort="theme"       data-sort-type="text">Theme</th>
              <th data-sort="nextReleaseSort" data-sort-type="date">Next Release</th>
              <th data-sort="lastUpdated" data-sort-type="date">Last Updated</th>
            </tr>
          </thead>
          <tbody id="projectsTableBody"></tbody>
        </table>
      </div>
    </section>

  </main>

  <!-- Project Modal (Action + Summary views) -->
  <div class="modal-overlay" id="projectModal" style="display: none;">
    <div class="modal">
      <div class="modal-header">
        <button class="back-btn" id="modalBackBtn" style="display: none;">← Back</button>
        <h2 class="modal-title" id="modalTitle"></h2>
        <button class="modal-close" id="closeModal" aria-label="Close">✕</button>
      </div>

      <!-- Action View -->
      <div id="actionView">
        <div class="modal-body">
          <p class="action-subtitle">What would you like to do with this project?</p>
          <div class="action-cards">
            <button class="action-card" id="viewSummaryBtn">
              <span class="action-icon">📋</span>
              <span class="action-label">View Summary</span>
            </button>
            <button class="action-card action-card-primary" id="editBtn">
              <span class="action-icon">✏️</span>
              <span class="action-label">Edit Project</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Summary View -->
      <div id="summaryView" style="display: none;">
        <div class="modal-body modal-body-scroll">

          <div class="summary-section-title">Needs You</div>
          <div class="summary-needs" id="summaryNeedsYou"></div>

          <div class="summary-section-title">Project</div>
          <div class="summary-fields">
            <div class="summary-row">
              <span class="summary-label">Name</span>
              <span class="summary-value" id="summaryName"></span>
            </div>
            <div class="summary-row" id="summarySlugRow" style="display: none;">
              <span class="summary-label">Slug</span>
              <span class="summary-value" id="summarySlug"></span>
            </div>
            <!-- One row, two meanings: a special project's front door is its
                 Special Page, not a generated landing page, so the label and
                 the value are both swapped once Details land. See
                 renderSummaryLandingRow() in js/main.js. -->
            <div class="summary-row" id="summaryLandingPageRow" style="display: none;">
              <span class="summary-label" id="summaryLandingPageLabel">Landing Page</span>
              <span class="summary-value" id="summaryLandingPage"></span>
            </div>
            <div class="summary-row">
              <span class="summary-label">Status</span>
              <span class="summary-value" id="summaryStatus"></span>
            </div>
            <div class="summary-row" id="summaryThemeRow">
              <span class="summary-label">Theme</span>
              <span class="summary-value" id="summaryTheme"></span>
            </div>
            <div class="summary-row" id="summaryTypeRow">
              <span class="summary-label">Type</span>
              <span class="summary-value" id="summaryType"></span>
            </div>
            <div class="summary-row" id="summaryTaglineRow" style="display: none;">
              <span class="summary-label">Tagline</span>
              <span class="summary-value" id="summaryTagline"></span>
            </div>
            <div class="summary-row" id="summaryBlurbRow" style="display: none;">
              <span class="summary-label">Blurb</span>
              <span class="summary-value summary-blurb" id="summaryBlurb"></span>
            </div>
            <div class="summary-row" id="summaryAccessCodeRow" style="display: none;">
              <span class="summary-label" id="summaryAccessCodeLabel">Access Code</span>
              <span class="summary-value" id="summaryAccessCode"></span>
            </div>
            <!-- Puzzle answer. Shown only when set; hideEmptySummaryFields() in
                 js/main.js moves the summary-row-last border rule onto whichever
                 row is actually last on screen. -->
            <div class="summary-row summary-row-last" id="summarySolutionCodeRow" style="display: none;">
              <span class="summary-label">Solution Code</span>
              <span class="summary-value" id="summarySolutionCode"></span>
            </div>
          </div>

          <div class="summary-section-title">Details</div>
          <div class="summary-fields" id="summaryDetailsArea">
            <div class="summary-loading" id="summaryDetailsLoading">
              <div class="spinner spinner-sm"></div> Loading details...
            </div>
            <div id="summaryDetailsContent" style="display: none;">
              <div class="summary-row">
                <span class="summary-label">Canva</span>
                <span class="summary-value" id="summaryCanva"></span>
              </div>
              <div class="summary-row">
                <span class="summary-label">Dropbox</span>
                <span class="summary-value" id="summaryDropbox"></span>
              </div>
              <div class="summary-row">
                <span class="summary-label">Mock-Ups</span>
                <span class="summary-value" id="summaryMockUps"></span>
              </div>
              <!-- Each listing carries a Copy button for its pretty link. The
                   button is painted by renderSummaryPrettyLink() and hidden
                   outright when the project has no link on that channel — the
                   summary is read-only, so there is nothing to explain here the
                   way the form's hint does. -->
              <div class="summary-row">
                <span class="summary-label">Etsy Listing</span>
                <span class="summary-value" id="summaryListing"></span>
                <button type="button" class="btn btn-secondary btn-copy-pretty summary-copy-pretty" id="summaryEtsyPrettyBtn" data-copied-label="&#10003;" aria-label="Copy pretty Etsy link" style="display:none;">&#128203;</button>
              </div>
              <div class="summary-row">
                <span class="summary-label">Patreon Listing</span>
                <span class="summary-value" id="summaryPatreonListing"></span>
                <button type="button" class="btn btn-secondary btn-copy-pretty summary-copy-pretty" id="summaryPatreonPrettyBtn" data-copied-label="&#10003;" aria-label="Copy pretty Patreon link" style="display:none;">&#128203;</button>
              </div>
              <div class="summary-row">
                <span class="summary-label" id="summarySequenceLinkLabel">Sequence Link</span>
                <span class="summary-value" id="summarySequenceLink"></span>
              </div>
              <div class="summary-bool-grid">
                <div class="summary-bool-item">
                  <span class="summary-label">Pinterest</span>
                  <span class="summary-value" id="summaryPinterest"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Expansion Pack</span>
                  <span class="summary-value" id="summaryExpansion"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Host Pack</span>
                  <span class="summary-value" id="summaryHostPack"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Add-On</span>
                  <span class="summary-value" id="summaryAddOn"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Patreon Live (Scheduled)</span>
                  <span class="summary-value" id="summaryPatreonLive"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Special Project</span>
                  <span class="summary-value" id="summarySpecial"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Blog</span>
                  <span class="summary-value" id="summaryBlog"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Email</span>
                  <span class="summary-value" id="summaryEmail"></span>
                </div>
                <div class="summary-bool-item">
                  <span class="summary-label">Social Media</span>
                  <span class="summary-value" id="summarySocialMedia"></span>
                </div>
              </div>
            </div>
          </div>

          <div class="summary-section-title" id="summaryTodosTitle" style="display: none;">To Dos</div>
          <div class="summary-todo-list" id="summaryTodosArea" style="display: none;">
            <div class="summary-loading" id="summaryTodosLoading">
              <div class="spinner spinner-sm"></div> Loading to-dos...
            </div>
            <div id="summaryTodosContent"></div>
          </div>

          <div class="summary-section-title">Dates</div>
          <div class="summary-fields">
            <div class="summary-row">
              <span class="summary-label">Etsy Release Date</span>
              <span class="summary-value" id="summaryReleaseDate"></span>
            </div>
            <div class="summary-row">
              <span class="summary-label">Patreon Release Date</span>
              <span class="summary-value" id="summaryPatreonReleaseDate"></span>
            </div>
            <div class="summary-row">
              <span class="summary-label">Price</span>
              <span class="summary-value" id="summaryPrice"></span>
            </div>
            <div class="summary-row">
              <span class="summary-label">Created</span>
              <span class="summary-value" id="summaryCreated"></span>
            </div>
            <div class="summary-row summary-row-last">
              <span class="summary-label">Last Updated</span>
              <span class="summary-value" id="summaryUpdated"></span>
            </div>
          </div>

          <div class="summary-section-title" id="summaryReleaseHistoryTitle" style="display: none;">Etsy Release Date History</div>
          <div class="summary-fields" id="summaryReleaseHistoryArea" style="display: none;"></div>

          <div class="summary-section-title" id="summaryPriceHistoryTitle" style="display: none;">Price History</div>
          <div class="summary-fields" id="summaryPriceHistoryArea" style="display: none;"></div>

        </div>
        <div class="modal-footer">
          <button class="btn btn-secondary" id="copyBtn">Copy Details</button>
          <button class="btn btn-primary" id="editFromSummaryBtn">Edit Project</button>
        </div>
      </div>

    </div>
  </div>

  <!-- Import Project Modal -->
  <div class="modal-overlay" id="importModal" style="display: none;">
    <div class="modal">
      <div class="modal-header">
        <h2 class="modal-title">Import Project from JSON</h2>
        <button class="modal-close" id="closeImportModal" aria-label="Close">✕</button>
      </div>
      <div class="modal-body">
        <p class="action-subtitle">Paste project JSON below, or choose <code>.json</code> files (pick <code>Landing Page.json</code> with <code>Project Data.json</code> to create the landing page too; <code>Threads Posts.json</code> works here as well). See <code>docs/import-project.example.json</code> for the expected format.</p>
        <textarea
          id="importJsonInput"
          class="form-input form-textarea"
          rows="12"
          placeholder='{ "projectName": "My Project", ... }'
          spellcheck="false"
        ></textarea>
        <input type="file" id="importFileInput" accept=".json,application/json" multiple style="display: none;">
      </div>
      <div class="modal-footer">
        <button class="btn btn-secondary" id="importChooseFileBtn">Choose File…</button>
        <button class="btn btn-primary" id="importSubmitBtn">Import</button>
      </div>
    </div>
  </div>

  <div class="toast" id="toast"></div>

  <script>
    // From config/pretty-links.php — see project-form.php for the same line.
    window.PRETTY_LINK_BASE = <?= json_encode(PRETTY_LINK_BASE) ?>;
  </script>
  <script src="js/registry-banner.js?v=<?= filemtime(__DIR__ . '/js/registry-banner.js') ?>" defer></script>
  <script src="js/needs-you.js?v=<?= filemtime(__DIR__ . '/js/needs-you.js') ?>"></script>
  <script src="js/main.js?v=<?= filemtime(__DIR__ . '/js/main.js') ?>"></script>
</body>
</html>
