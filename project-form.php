<?php
require_once __DIR__ . '/config/auth_check.php';
requireAuthRedirect();
require_once __DIR__ . '/config/pretty-links.php';
require_once __DIR__ . '/config/puzzle-vault.php';
require_once __DIR__ . '/config/seasons.php';
require_once __DIR__ . '/config/check-in.php';
require_once __DIR__ . '/config/reveal.php';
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
      <div class="header-left">
        <button class="btn-back" id="headerBackBtn">← Back</button>
        <h1 class="app-title" id="pageTitle">Project Form</h1>
      </div>
      <div class="header-actions">
        <button type="button" class="btn btn-primary" id="submitBtnTop">Save</button>
      </div>
    </div>
  </header>

  <main class="main-content">
    <form id="projectForm" novalidate class="form-layout">
    <div class="form-container form-main">

        <!-- ── Core Fields ── -->
        <div class="form-group">
          <label for="projectName" class="form-label">
            Project Name <span class="required">*</span>
          </label>
          <input
            type="text"
            id="projectName"
            class="form-input"
            placeholder="Enter project name"
            maxlength="100"
            autocomplete="off"
          >
        </div>

        <div class="form-group">
          <label for="slug" class="form-label">Slug</label>
          <input
            type="text"
            id="slug"
            class="form-input"
            placeholder="e.g. midnight-at-the-manor (matches Dropbox folder)"
            maxlength="27"
            autocomplete="off"
          >
          <small class="form-hint" id="slugHint">Lowercase, hyphenated, 27 characters max (it is the Etsy SKU, and pack SKUs add &ldquo;-exp&rdquo; / &ldquo;-host&rdquo;). Must match the Dropbox folder name. Leave blank to auto-generate from the project name.</small>
        </div>

        <div class="form-group">
          <!--
            The Landing Page field, hidden entirely for puzzle types by
            renderLandingActions() in js/project-form.js. An elimination puzzle
            does not get a page of its own — it is one card on the shared shelf
            below — so there is nothing here to fill in, and the value is set
            server-side by api/details.php on save. The input stays in the DOM
            (it is what handleSubmit and the DoD checklist read); only its
            wrapper is hidden.
          -->
          <div id="landingPageField">
            <!-- Relabelled "Room Page" for an Escape Room by
                 renderLandingActions(): the same column (Projects.landingPage)
                 and the same job — where the product is sold from — so the UTM
                 campaign links work for rooms unchanged. Required for every
                 room (docs/DOD-Escape-Room.md). -->
            <label for="landingPage" class="form-label" id="landingPageLabel">Landing Page</label>
            <div class="input-with-btn">
              <input
                type="url"
                id="landingPage"
                class="form-input"
                placeholder="https://example.com/landing"
                maxlength="500"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openLandingBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the landing page in a new tab">&#127758;</a>
            </div>
          </div>

          <!--
            Creating the landing page. Its counterpart — Create UTM Links —
            moved down to Project Links & Details to sit with the campaign-links
            panel it fills; renderLandingActions() still drives both, and still
            shows at most one of them at a time.
          -->
          <div class="landing-actions" id="landingActions">
            <button type="button" class="btn btn-secondary btn-sm" id="createLandingBtn" style="display: none;">
              ✨ Create Landing Page
            </button>
            <small class="form-hint" id="landingActionsHint" style="display: none;"></small>
          </div>

        </div>

        <!--
          ESCAPE ROOM — what an Escape Room has INSTEAD of the Etsy/Patreon
          release dates below. Shown only for that type by applyProductType() in
          js/project-form.js (and kept on screen for any other type that already
          has a value saved, so it can be cleared). All stored on Details
          (sql/035).

          Room # is the link to the Metrics app: Metrics files the room's sales
          and revenue under this number, and names the room after this project.
          The Definition of Done for rooms is in docs/DOD-Escape-Room.md.
        -->
        <div class="escape-room-fields" id="escapeRoomFields" style="display: none;">
          <!-- Room # is the escape room's link to Metrics. The other products
               sold from their own site (Calculator, Licence) use the dates
               below but have no room number, so js/project-form.js hides this
               group for them (unless a value is saved). -->
          <div class="form-group" id="roomNumberGroup">
            <label for="roomNumber" class="form-label">Room #</label>
            <input
              type="number"
              id="roomNumber"
              class="form-input form-input-short"
              placeholder="e.g. 3"
              min="1"
              step="1"
              inputmode="numeric"
              autocomplete="off"
            >
            <p class="form-hint">
              Must match the room number in the Metrics app &mdash; it is how this room&rsquo;s
              sales and revenue find their way back here. Each room has its own number.
            </p>
          </div>

          <div class="form-group">
            <span class="form-label">Beta Testing Window</span>
            <div class="form-row-2">
              <label class="form-sublabel" for="betaStartDate">
                Starts
                <input type="date" id="betaStartDate" class="form-input" autocomplete="off">
              </label>
              <label class="form-sublabel" for="betaEndDate">
                Ends
                <input type="date" id="betaEndDate" class="form-input" autocomplete="off">
              </label>
            </div>
            <p class="form-hint">
              When beta users test the room. It can move to <strong>Review</strong> once this
              window has ended.
            </p>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="earlyReleaseDate" class="form-label">Early Release Date</label>
              <input type="date" id="earlyReleaseDate" class="form-input" autocomplete="off">
            </div>
            <div class="form-group">
              <label for="earlyReleasePrice" class="form-label">Early Release Price</label>
              <input
                type="number"
                id="earlyReleasePrice"
                class="form-input"
                placeholder="0.00"
                min="0"
                step="0.01"
                inputmode="decimal"
                autocomplete="off"
              >
            </div>
          </div>

          <div class="form-group">
            <label for="accessLiveDate" class="form-label">Access Live Date</label>
            <input type="date" id="accessLiveDate" class="form-input" autocomplete="off">
            <p class="form-hint">
              The day the room opens to everyone. It can move to <strong>Done</strong> from this
              day on, once all marketing is ticked off.
            </p>
          </div>
        </div>

        <!-- ── eCommerce Platforms ──
             EVERY store the project is sold on, Etsy and Patreon included: one
             row each (platform, role, date, listing link, status), drawn by
             renderOtherPlatforms() in js/project-form.js from the registry's
             Sales Platforms and saved to ProductPlatforms. Which stores have a
             row is what the Definition of Done asks about (SALES_PLATFORMS in
             js/dod.js). The Etsy and Patreon rows ARE the release dates and
             listings: they write into the fields below, which stay hidden while
             this section is on screen. Shown once the registry has answered;
             without it the old date and listing fields show instead. -->
        <div class="form-group" id="salesPlatformsGroup" style="display: none;">
          <span class="form-label">eCommerce Platforms</span>
          <p class="form-hint">Every store this is sold on. A store's date and listing link are only
            required while it is listed here: Etsy and Patreon owe their release date and listing,
            Amazon KDP, Shopify and TPT their listing link.
            <span id="typePlatformsHint"></span></p>
          <div class="reg-rows" id="otherPlatforms"></div>
          <button type="button" class="btn btn-secondary btn-sm" id="addPlatformBtn">+ Platform</button>
          <button type="button" class="btn btn-secondary btn-sm" id="usePlatformDefaultsBtn">Use the type's defaults</button>
        </div>

        <!-- The Etsy date, the Patreon date and Patreon Live are hidden for an
             Escape Room, which is never on Etsy or Patreon — unless a value is
             already saved, so it can still be seen and cleared.
             applyProductType() in js/project-form.js owns that. -->
        <div class="form-group" id="releaseDateGroup">
          <label for="releaseDate" class="form-label">Etsy Release Date</label>
          <input
            type="date"
            id="releaseDate"
            class="form-input"
            autocomplete="off"
          >
          <p class="form-hint">
            The day it goes live on Etsy. This is the date the Definition of Done
            requires, the board counts down to, and Metrics attributes Etsy sales by.
          </p>
          <div id="releaseHistory" class="release-history" style="display: none;"></div>
        </div>

        <div class="form-group" id="patreonReleaseDateGroup">
          <label for="patreonReleaseDate" class="form-label">Patreon Release Date</label>
          <input
            type="date"
            id="patreonReleaseDate"
            class="form-input"
            autocomplete="off"
          >
          <p class="form-hint">
            The day it goes live on Patreon &mdash; usually not the same day as Etsy.
            Required before Review while Patreon is ticked under eCommerce
            Platforms (not for a Special Project).
          </p>
        </div>

        <!-- ── Puzzle / Mystery complete by ──
             A read-only label, not a field: the day an elimination puzzle or
             a mystery has to be finished and run through its skill so its
             launch plan starts on time. Computed from the release dates above as you type
             (renderCompleteBy() in js/project-form.js), never stored. -->
        <div class="form-group" id="completeByGroup" style="display: none;">
          <span class="form-label" id="completeByLabel">Puzzle Complete By</span>
          <div class="complete-by" id="completeBy">&mdash;</div>
          <p class="form-hint" id="completeByHint"></p>
        </div>

        <!-- ── Patreon Live ──
             The CONFIRMATION that sits beside the plan above. The Etsy listing
             is now built and SEO'd at T-20 but stays a DRAFT until launch day,
             and is published only once the Patreon AVAILABLE NOW post has been
             seen to go up - a drafted-but-published listing is still findable
             and buyable with nothing announcing it, which was undercutting the
             Patreon-exclusive window. Unlike the date above, this IS part of
             the Definition of Done: dodReviewMissing() in config/dod.php. -->
        <div class="form-group" id="patreonLiveGroup">
          <label class="checkbox-label">
            <input type="checkbox" id="patreonLive" class="checkbox-input">
            <span class="checkbox-text">Patreon Live (Scheduled)</span>
          </label>
          <p class="form-hint">
            Tick this once the Patreon &ldquo;Available Now&rdquo; post is
            <strong>live or scheduled to post</strong> &mdash; not merely planned.
            Required before this card can reach <strong>Review</strong>, and the
            Etsy listing stays a draft until it is true.
          </p>
        </div>

        <!-- ── Special project ──
             An exception: a project that was never going through the standard
             launch, so the Definition of Done should stop asking it for the
             parts it does not have. Today it waives exactly one row - the
             elimination puzzle's Patreon Release Date before Review
             (dodReviewMissing() in config/dod.php, mirrored in js/dod.js).
             Deliberately a flag and not a product type: a type says what the
             thing IS and drives the to-dos, the vault and the shelf, and
             minting one per exception would teach the form nothing. -->
        <div class="form-group" id="isSpecialGroup">
          <label class="checkbox-label">
            <input type="checkbox" id="isSpecial" class="checkbox-input">
            <span class="checkbox-text">Special Project</span>
          </label>
          <p class="form-hint">
            Tick this for a project that is <strong>not</strong> following the
            standard launch &mdash; a collaboration, a freebie, anything that was
            never going on Patreon. The Definition of Done then stops requiring a
            <strong>Patreon Release Date</strong> before Review &mdash; and starts
            requiring a <strong>Special Page</strong> instead, since that is where
            the project actually lives.
          </p>
        </div>

        <!-- FREE LEAD MAGNET (sql/038). Published to frenikadevon.com on Save
             through api/site-sync.php. One project per page: choosing it replaces
             the previous freebie. Shown for puzzle and mystery types only, and
             its /puzzles option for puzzles only — applyProductType(). -->
        <div class="form-group" id="freeOnGroup">
          <label for="freeOn" class="form-label">Free Gift For Joining the List</label>
          <select id="freeOn" class="form-input form-select">
            <option value="">— Not a freebie —</option>
            <option value="puzzles">Free puzzle on frenikadevon.com/puzzles</option>
            <option value="mystery">Free mini mystery on frenikadevon.com/mystery</option>
          </select>
          <p class="form-hint">
            The free gift shown on that page for joining the mailing list. <strong>Only one per page</strong> &mdash;
            saving replaces whichever project was the freebie before. Free projects don&rsquo;t appear on the paid shelves,
            and don&rsquo;t need an Etsy listing.
          </p>
        </div>


        <div class="form-group">
          <label for="price" class="form-label">Price</label>
          <input
            type="number"
            id="price"
            class="form-input"
            placeholder="0.00"
            min="0"
            step="0.01"
            inputmode="decimal"
            autocomplete="off"
          >
          <div id="priceHistory" class="release-history" style="display: none;"></div>

          <!--
            What this product has actually earned on Etsy, pulled live from the
            Metrics app (api/project-revenue.php -> metrics.frenikadevon.com).
            Under Price History on purpose: "what we charge" and "what that has
            brought in" are the same question asked twice.

            Best-effort. The panel says why it is empty (not released yet,
            Metrics unreachable, migration not run) instead of showing $0.00,
            which would read as a flop rather than an absence.
          -->
          <div id="projectRevenue" class="revenue-panel" style="display: none;"></div>
        </div>

        <div class="form-group">
          <label for="productTypeParent" class="form-label">Type</label>
          <!-- Both controls are painted by renderProductTypes() in
               js/project-form.js from Diagnostics > Types
               (api/product-types.php). The DROPDOWN picks the parent; the
               segmented row below it holds ONLY that parent's children, so
               switching to Puzzle never leaves the mystery options on screen.
               A parent with no children (Escape Room, Other) IS the type, and
               the row is hidden for it. -->
          <select id="productTypeParent" class="form-input form-select"></select>
          <div class="segmented" id="productTypeToggle"></div>
          <p class="form-hint" id="productTypeHint" style="display: none;"></p>
        </div>

        <!--
          ELIMINATION TYPE — puzzle types only, and a refinement of the Type
          above rather than a separate concept, hence its place directly under it.

          The values are frenikadevon's own keys ('suspect' / 'code'), not
          labels: they are posted straight across as a puzzle shelf card's
          badge. See ELIMINATION_TYPES in config/puzzle-vault.php, which is the
          authoritative list, and $PUZZLE_TYPES in that site's landing-styles.php.

          Shown/hidden by applyProductType() in js/project-form.js, which keeps
          it visible for any type that already has a value saved — the same rule
          the Solution Code field follows.
        -->
        <div class="form-group" id="eliminationTypeGroup" style="display: none;">
          <label class="form-label">Elimination Type</label>
          <div class="segmented" id="eliminationTypeToggle"></div>
          <p class="form-hint">
            Cross off <strong>names</strong> to unmask a culprit, or cross off <strong>multi-digit codes</strong>
            until one works. It becomes the badge on the puzzle&rsquo;s card at
            <code>frenikadevon.com/puzzles</code>; leave it as None for no badge.
          </p>
        </div>

        <!-- The facts printed on the /puzzles card (sql/081). Shown and hidden
             with the Elimination Type above, by applyProductType(). -->
        <div id="puzzleFactsGroup" style="display: none;">
          <div class="form-row-2">
            <div class="form-group">
              <label for="eliminationCount" class="form-label" id="eliminationCountLabel">Number of Suspects / Codes</label>
              <input type="number" id="eliminationCount" class="form-input" min="0" step="1" placeholder="5000">
            </div>
            <div class="form-group">
              <label for="clueCount" class="form-label">Number of Clues</label>
              <input type="number" id="clueCount" class="form-input" min="0" max="65535" step="1" placeholder="10">
            </div>
          </div>
          <div class="form-group">
            <label for="clueType" class="form-label">Type of Clues</label>
            <select id="clueType" class="form-input form-select">
              <option value="">— None —</option>
              <?php foreach (CLUE_TYPES as $clueKey => $clueLabel): ?>
                <option value="<?= htmlspecialchars($clueKey) ?>"><?= htmlspecialchars($clueLabel) ?></option>
              <?php endforeach; ?>
            </select>
            <p class="form-hint">
              Printed on the puzzle&rsquo;s card at <code>frenikadevon.com/puzzles</code>, with the Short
              Blurb as its text. Anything left blank is left off the card.
            </p>
          </div>
        </div>

        <!--
          DIFFICULTY — how hard this is to solve, on a five-level scale from
          Relaxing to Einstein-level.

          Shown for EVERY product type, unlike the Elimination Type above it: a
          mystery is as easy or hard as a puzzle is, and the value is stored on
          Details for all of them. Only the puzzle shelf prints it today, which
          is a fact about who has a place to show it, not about who may have one.

          The values are keys ('snacks'), not labels and not star counts — they
          are posted straight across as a shelf card's rating. DIFFICULTY_LEVELS
          in config/puzzle-vault.php is the authoritative list and reaches this
          page as window.DIFFICULTY_LEVELS, so js/project-form.js holds no copy;
          $PUZZLE_DIFFICULTIES in frenikadevon's landing-styles.php is the other
          half of the pair.
        -->
        <div class="form-group" id="difficultyGroup">
          <label for="difficulty" class="form-label">Difficulty</label>
          <!-- Options are rendered from window.DIFFICULTY_LEVELS by
               renderDifficulties() in js/project-form.js. -->
          <select id="difficulty" class="form-input form-select"></select>
          <p class="form-hint">
            Printed as stars under the title on the puzzle&rsquo;s card at
            <code>frenikadevon.com/puzzles</code> &mdash; one for Relaxing up to five for
            Einstein-level, with the name in the tooltip. Leave it as None for no rating.
          </p>
        </div>

        <div class="form-group">
          <label for="tagline" class="form-label">Tagline</label>
          <input
            type="text"
            id="tagline"
            class="form-input"
            placeholder="Short one-line tagline"
            maxlength="250"
            autocomplete="off"
          >
        </div>

        <div class="form-group">
          <label for="blurb" class="form-label">Blurb</label>
          <textarea
            id="blurb"
            class="form-input form-textarea"
            placeholder="Enter a short blurb for this project"
            maxlength="1000"
            rows="4"
          ></textarea>
        </div>

        <!-- One line for hello's Quick Cards (sql/039): the card is the square
             product image plus this text. Also the text on a puzzle's
             /puzzles card (2026-12-29). -->
        <div class="form-group">
          <label for="shortBlurb" class="form-label">Short Blurb</label>
          <input
            type="text"
            id="shortBlurb"
            class="form-input"
            placeholder="One line for the Quick Card and puzzle card (up to 75 characters)"
            maxlength="75"
            autocomplete="off"
          >
          <small class="form-hint" id="shortBlurbCount">0 / 75</small>
        </div>

        <!-- Hidden entirely once the Puzzle Vault panel below reports a matched
             puzzle: the code is then shown there (read-only) alongside the
             puzzle it opens, and editing it in two places invites drift.
             renderPuzzleVault() in js/project-form.js owns that. -->
        <div class="form-group" id="accessCodeGroup">
          <label for="accessCode" class="form-label" id="accessCodeLabel">Access Code</label>
          <div class="input-with-btn">
            <input
              type="text"
              id="accessCode"
              class="form-input"
              placeholder="Access code"
              maxlength="20"
              autocomplete="off"
            >
            <!-- Printable Mystery only: a random 6-character code that nothing in
                 Reveal or here uses (api/reveal.php?action=newcode). -->
            <button type="button" class="btn btn-secondary btn-browse" id="revealNewCodeBtn" style="display: none;">New code</button>
          </div>
          <small class="form-hint" id="revealCodeHint" style="display: none;">
            Also the Reveal host code: 6, 9 or 10 letters or digits (e.g. K7QMHP).
          </small>
        </div>

        <!--
          REVEAL — Printable Mystery only (REVEAL_TYPES in config/dod.php).
          The Reveal mystery whose slug is this project's slug, read from Reveal's
          database by api/reveal.php and painted by renderReveal() in
          js/project-form.js. The Access Code above IS its host code; this panel
          shows Reveal's copy, the puzzles' codes and the host link, and offers
          one action at a time: Create in Reveal (no mystery yet), or Push / Use
          Reveal's code (the two codes differ).
        -->
        <div class="form-group puzzle-vault-group" id="revealGroup" style="display: none;">
          <label class="form-label">Reveal</label>
          <div class="puzzle-vault" id="revealPanel">
            <div class="puzzle-vault-head">
              <span class="puzzle-vault-status" id="revealStatus">Checking Reveal&hellip;</span>
              <div class="puzzle-vault-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="revealCreateBtn" style="display: none;">
                  &#10024; Create in Reveal
                </button>
                <a class="btn btn-secondary btn-sm" id="revealAdminLink" href="#" target="_blank" rel="noopener" style="display: none;">
                  Open in Reveal
                </a>
              </div>
            </div>

            <dl class="puzzle-vault-facts" id="revealFacts" style="display: none;">
              <div class="puzzle-vault-fact">
                <dt>Host Code</dt>
                <dd id="revealHostCode" class="puzzle-vault-code">&mdash;</dd>
              </div>
            </dl>

            <div class="reveal-drift-actions" id="revealDriftActions" style="display: none;">
              <button type="button" class="btn btn-secondary btn-sm" id="revealPushCodeBtn">Push Access Code to Reveal</button>
              <button type="button" class="btn btn-secondary btn-sm" id="revealAdoptCodeBtn">Use Reveal&rsquo;s code</button>
            </div>

            <!-- Host link + one row per puzzle: label, code or URL, Copy. -->
            <div class="puzzle-link-list" id="revealRows"></div>

            <small class="form-hint" id="revealHint"></small>
          </div>
        </div>

        <!-- Puzzle types only (Elimination Puzzle / Online Puzzle): the code a
             solver enters on the Verify page to unlock the reveal. Shown/hidden
             by applyProductType() in js/project-form.js, which also keeps it
             visible for any other type that already has a value saved. -->
        <div class="form-group" id="solutionCodeGroup" style="display: none;">
          <label for="solutionCode" class="form-label">Solution Code</label>
          <input
            type="text"
            id="solutionCode"
            class="form-input form-input-code"
            placeholder="Solution code"
            maxlength="20"
            autocomplete="off"
          >
          <p class="form-hint">The answer that unlocks the reveal on the puzzle&rsquo;s Verify page. Stored in capitals.</p>
        </div>

        <!-- Combo Puzzle only (sql/073): the Desk case's code, beside the Puzzle
             Code above, which belongs to its printable Vault puzzle. Shown by
             renderDeskCodeField() in js/project-form.js for that type or while a
             value is saved, and taken off once the Desk has found the case. -->
        <div class="form-group" id="deskCodeGroup" style="display: none;">
          <label for="deskCode" class="form-label">Desk Code</label>
          <input
            type="text"
            id="deskCode"
            class="form-input form-input-code"
            placeholder="Desk case code"
            maxlength="20"
            autocomplete="off"
          >
          <p class="form-hint">The code buyers type on the Puzzle Desk (the same on Etsy, Shopify and Patreon). 3&ndash;20 letters, digits or hyphens (e.g. ESCAPE-0858), different from the Puzzle Code. Give the case this code in the Desk admin.</p>
        </div>

        <!--
          PUZZLE VAULT — puzzle types only, sits under the two codes it is about.

          The vault is the Puzzles app (puzzles.frenikadevon.com) and its own
          database; a project and a puzzle are matched by the PUZZLE CODE, which
          is why the codes are echoed here rather than only living in the inputs
          above. Painted by renderPuzzleVault() in js/project-form.js from
          api/puzzle-vault.php.

          The share links are deliberately NOT on the page: there are three per
          puzzle and they differ only by a trailing &platform=, so a stack of
          near-identical URLs is unreadable. The globe opens the dialog instead.

          Exactly one action shows at a time, the same three-state arrangement
          renderLandingActions() uses for the landing page:
            no puzzle code  -> Create Puzzle
            code, in vault  -> the globe (links + QR)
            code, not found -> the globe, plus a line saying it is unmatched
        -->
        <div class="form-group puzzle-vault-group" id="puzzleVaultGroup" style="display: none;">
          <label class="form-label">Puzzle Vault</label>

          <div class="puzzle-vault" id="puzzleVault">
            <div class="puzzle-vault-head">
              <span class="puzzle-vault-status" id="puzzleVaultStatus">Checking the vault&hellip;</span>
              <div class="puzzle-vault-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="createPuzzleBtn" style="display: none;">
                  &#10024; Create Puzzle
                </button>
                <!-- The typed-code action. Its label changes with what the vault
                     said about that code: link an existing puzzle, or create a
                     missing one from the project itself. One button, because
                     only one of the two is ever possible for a given code —
                     renderPuzzleVault() sets the label from the verdict. -->
                <button type="button" class="btn btn-secondary btn-sm" id="puzzleLinkBtn" style="display: none;">
                  &#128279; Link Puzzle
                </button>
                <button type="button" class="btn btn-secondary btn-puzzle-links" id="puzzleLinksBtn"
                        aria-label="Show this puzzle&rsquo;s share links" title="Show this puzzle&rsquo;s share links"
                        style="display: none;">&#127758;</button>
              </div>
            </div>

            <dl class="puzzle-vault-facts">
              <div class="puzzle-vault-fact">
                <dt>Puzzle Code</dt>
                <dd id="vaultPuzzleCode" class="puzzle-vault-code">&mdash;</dd>
              </div>
              <div class="puzzle-vault-fact">
                <dt>Solution Code</dt>
                <dd id="vaultSolutionCode" class="puzzle-vault-code">&mdash;</dd>
              </div>
              <div class="puzzle-vault-fact" id="vaultHintsFact" style="display: none;">
                <dt>Hints</dt>
                <dd id="vaultHints">&mdash;</dd>
              </div>
            </dl>

            <small class="form-hint" id="puzzleVaultHint"></small>
          </div>
        </div>

        <!--
          PUZZLE DESK — an Online Puzzle's counterpart of the Puzzle Vault panel
          above, laid out the same way (the vault panel never shows for one).
          A Combo Puzzle shows BOTH panels: the Vault one for its printable
          (Puzzle Code), this one for its Desk case (Desk Code).
          Its playable case is authored in the Desk admin
          (puzzles.frenikadevon.com/desk/admin.php) under this project's Puzzle
          Code; this panel says whether that case is linked, shows the two codes,
          and the globe opens the case on the Desk. "List on the Desk"
          (api/desk-listing.php) copies the name, blurb, store link, release
          date, difficulty and elimination type onto the case and lists it;
          every later Save re-copies them (api/site-sync.php). Its card in the
          Puzzle Desk section of frenikadevon.com/puzzles is the shelf row in
          Project Links & Details. renderDeskRow() in js/project-form.js owns it.
        -->
        <div class="form-group puzzle-vault-group" id="puzzleDeskGroup" style="display: none;">
          <label class="form-label">Puzzle Desk</label>

          <div class="puzzle-vault" id="puzzleDesk">
            <div class="puzzle-vault-head">
              <span class="puzzle-vault-status" id="puzzleDeskStatus">Checking the Puzzle Desk&hellip;</span>
              <div class="puzzle-vault-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="addToDeskBtn"
                        title="List this puzzle on the Puzzle Desk" style="display: none;">&#10133; List on the Desk</button>
                <a class="btn btn-secondary btn-sm" id="deskAdminLink" href="#" target="_blank" rel="noopener">Desk admin</a>
                <a class="btn btn-secondary btn-puzzle-links" id="deskOpenLink" href="#" target="_blank" rel="noopener"
                   aria-label="Open this puzzle on the Puzzle Desk" title="Open this puzzle on the Puzzle Desk">&#127758;</a>
              </div>
            </div>

            <dl class="puzzle-vault-facts">
              <div class="puzzle-vault-fact">
                <dt id="deskPuzzleCodeLabel">Puzzle Code</dt>
                <dd id="deskPuzzleCode" class="puzzle-vault-code">&mdash;</dd>
              </div>
              <div class="puzzle-vault-fact" id="deskSolutionFact">
                <dt>Solution Code</dt>
                <dd id="deskSolutionCode" class="puzzle-vault-code">&mdash;</dd>
              </div>
            </dl>

            <small class="form-hint" id="deskRowHint"></small>
          </div>
        </div>

        <!-- Hidden for a Digital product while empty (hiddenForDigital() in
             js/project-form.js); a saved theme keeps it on screen. -->
        <div class="form-group" id="themeGroup">
          <label for="theme" class="form-label">Theme</label>
          <div class="input-with-btn">
            <select id="theme" class="form-input form-select">
              <option value="">— None —</option>
            </select>
            <button type="button" class="btn btn-secondary btn-browse" id="addThemeBtn">+ New</button>
          </div>
          <div id="newThemeArea" class="new-option-area" style="display:none;">
            <input
              type="text"
              id="newThemeInput"
              class="form-input"
              placeholder="New theme name"
              maxlength="250"
              autocomplete="off"
            >
            <div class="new-option-actions">
              <button type="button" class="btn btn-primary" id="saveThemeBtn">Save</button>
              <button type="button" class="btn btn-secondary" id="cancelThemeBtn">Cancel</button>
            </div>
          </div>
        </div>

        <!-- Season (sql/041). Options are rendered from window.SEASONS by
             renderSeasons() in js/project-form.js; shown for every type. -->
        <div class="form-group" id="seasonGroup">
          <label for="season" class="form-label">Season</label>
          <select id="season" class="form-input form-select"></select>
          <!-- The chosen season's date range and holidays (Registry > Seasons
               & Holidays), painted by renderSeasonInfo(). -->
          <p class="form-hint" id="seasonInfo"></p>
        </div>

        <!-- ── Channel & launch (the registry, sql/049) ──
             Painted by the "Registry panel" section of js/project-form.js from
             GET api/registry.php?resource=form. Hidden until that answers, so
             a database without the registry shows the form exactly as before. -->
        <div class="form-section" id="registrySection" style="display: none;">
          <h3 class="form-section-title">Product Line &amp; Launch</h3>

          <!-- The registry calls this a CHANNEL (Projects.channelID): the product
               line under a brand. Where it is SOLD is the stores
               (the eCommerce Platforms section at the top), a separate list. -->
          <div class="form-group">
            <label for="channelID" class="form-label">Product Line</label>
            <div class="product-line-row">
              <select id="channelID" class="form-input form-select"></select>
              <span class="product-line-brand" id="productLineBrand" hidden></span>
            </div>
            <p class="form-hint" id="channelHint">Which line this belongs to; its brand, mailing list and Content brand follow from it.
              Where it is sold is the release platforms below, not this.</p>
          </div>

          <div class="form-group" id="hookGroup">
            <label for="hook" class="form-label">Hook</label>
            <input type="text" id="hook" class="form-input" maxlength="300" autocomplete="off"
                   placeholder="The one-line post hook">
          </div>

          <div class="form-group" id="audienceGroup">
            <label for="audience" class="form-label">Audience</label>
            <input type="text" id="audience" class="form-input" maxlength="300" autocomplete="off"
                   placeholder="Who it's for, e.g. cozy solo puzzlers and true-crime fans">
          </div>

          <div class="form-row-2" id="spineGroup">
            <div class="form-group">
              <label for="spineOverride" class="form-label">Release spine</label>
              <select id="spineOverride" class="form-input form-select">
                <option value="">The type's spine</option>
                <option value="early_access">Early access (Patreon first)</option>
                <option value="teaser_only">Teaser → launch → sustain</option>
                <option value="evergreen">Evergreen (pushed on a cadence)</option>
                <option value="none">None</option>
              </select>
              <p class="form-hint" id="spineHint"></p>
            </div>
            <div class="form-group" id="evergreenGroup">
              <label for="evergreenCadence" class="form-label">Evergreen push</label>
              <select id="evergreenCadence" class="form-input form-select">
                <option value="">— None —</option>
                <option value="monthly">Monthly</option>
                <option value="quarterly">Quarterly</option>
              </select>
            </div>
          </div>

          <div class="readiness-panel" id="readinessPanel" style="display: none;">
            <div><strong>Anchor date (T):</strong> <span id="anchorDate">—</span>
              <span class="form-hint" id="anchorSource"></span></div>
            <div id="readinessList"></div>
          </div>
        </div>

        <!-- ── Project Details ── -->
        <div class="form-section">
          <h3 class="form-section-title">Project Links &amp; Details</h3>

          <!-- Each of these four fields carries an "open it" button. They are
               all declared "link or notes" free text, so the button is disabled
               unless the value is actually an http(s) URL — renderOpenLinks()
               in js/project-form.js owns that. -->
          <div class="form-group">
            <label for="canva" class="form-label">Canva</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="canva"
                class="form-input"
                placeholder="Canva link or notes"
                maxlength="250"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openCanvaBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the Canva link in a new tab">&#127758;</a>
            </div>
          </div>

          <div class="form-group">
            <label for="dropbox" class="form-label">Dropbox</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="dropbox"
                class="form-input"
                placeholder="Dropbox link or notes"
                maxlength="250"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openDropboxBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the Dropbox link in a new tab">&#127758;</a>
            </div>
          </div>

          <div class="form-group">
            <label for="mockUps" class="form-label">Mock-Ups</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="mockUps"
                class="form-input"
                placeholder="Mock-ups link or path"
                maxlength="500"
                autocomplete="off"
              >
              <button type="button" class="btn btn-secondary btn-browse" id="mockUpsBrowseBtn">Browse…</button>
              <input type="file" id="mockUpsFilePicker" webkitdirectory style="display:none">
            </div>
          </div>

          <!-- The two listings. Each carries a Copy button for its PRETTY link
               (frenikadevon.com/go/<channel>/<slug>) rather than for the field
               itself: the whole point is to hand out something short, and the
               ugly URL is already selectable in the input. -->
          <div class="form-group" id="listingGroup">
            <label for="listing" class="form-label">Etsy Listing</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="listing"
                class="form-input"
                placeholder="Etsy listing link or notes"
                maxlength="250"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openEtsyBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the Etsy listing in a new tab">&#127758;</a>
              <button type="button" class="btn btn-secondary btn-copy-pretty" id="copyEtsyPrettyBtn" data-channel="etsy" data-copied-label="&#10003;" aria-label="Copy pretty Etsy link">&#128203;</button>
            </div>
            <span class="pretty-link-hint" id="etsyPrettyHint"></span>
          </div>

          <div class="form-group" id="patreonListingGroup">
            <label for="patreonListing" class="form-label">Patreon Listing</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="patreonListing"
                class="form-input"
                placeholder="Patreon post link or notes"
                maxlength="250"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openPatreonBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the Patreon listing in a new tab">&#127758;</a>
              <button type="button" class="btn btn-secondary btn-copy-pretty" id="copyPatreonPrettyBtn" data-channel="patreon" data-copied-label="&#10003;" aria-label="Copy pretty Patreon link">&#128203;</button>
            </div>
            <span class="pretty-link-hint" id="patreonPrettyHint"></span>
          </div>


          <!-- Relabelled "Puzzle URL" for puzzle types by applyProductType(), and
               hidden entirely once the Puzzle Vault reports a matched puzzle:
               the vault's globe then hands out the real share links, tagged per
               platform, which a hand-typed URL here cannot be. -->
          <div class="form-group" id="sequenceLinkGroup">
            <label for="sequenceLink" class="form-label" id="sequenceLinkLabel">Sequence Link</label>
            <input
              type="text"
              id="sequenceLink"
              class="form-input"
              placeholder="Sequence link or notes"
              maxlength="250"
              autocomplete="off"
            >
          </div>

          <!-- A one-off page for this project that is NOT a landing page: a bonus
               download, a printable extra, a giveaway form. It looks like the
               Landing Page field and deliberately does none of its work — no
               Create button, no campaign links, no Definition-of-Done gate — so
               it lives here in Details with the other plain links rather than
               beside landingPage. See sql/023_special_page.sql. -->
          <div class="form-group" id="specialPageGroup">
            <label for="specialPage" class="form-label">Special Page</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="specialPage"
                class="form-input"
                placeholder="https://example.com/bonus — or notes"
                maxlength="500"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openSpecialBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the special page in a new tab">&#127758;</a>
            </div>
            <small class="form-hint">Any extra page this project needs a link to. Not a landing page &mdash; nothing is generated from it.</small>
          </div>

          <!--
            PRODUCT IMAGE — uploaded once, stored already cut to every size the
            public sites draw (config/project-images.php), served back through
            api/project-image.php. Every Save (and every upload) publishes
            puzzles and mysteries to the sites via api/site-sync.php, and the
            hello tile then shows the newest RELEASED one on its own. The ⭐
            Feature buttons PIN this project over that (api/hello-featured.php);
            Unpin hands the tile back to the automatic pick. renderProjectImage()
            and renderHelloFeatured() in js/project-form.js own both.
          -->
          <div class="form-group" id="productImageGroup">
            <span class="form-label">Product Image</span>
            <div class="product-image-actions">
              <label class="btn btn-secondary btn-sm product-image-upload">
                <span id="productImageUploadLabel">&#128444;&#65039; Upload Image</span>
                <input type="file" id="productImageInput" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
              </label>
              <!-- Copies the image-generation prompt (docs/product-image-prompt.md);
                   renderProjectImage() hides it once an image is uploaded. -->
              <button type="button" class="btn btn-secondary btn-sm" id="productImagePromptBtn" data-copied-label="&#10003;"
                      title="Copy the product image prompt" aria-label="Copy the product image prompt">&#128203;</button>
              <!-- Every upload is also copied to <Dropbox folder>/Images
                   (api/dropbox-images.php); this re-sends the whole set. -->
              <button type="button" class="btn btn-secondary btn-sm" id="productImageDropboxBtn" style="display: none;"
                      title="Save the image and every size to Dropbox, in an Images folder beside the buyers' viewing folder (one level up from the Dropbox link)">Save to Dropbox</button>
              <button type="button" class="btn btn-secondary btn-sm" id="productImageDeleteBtn" style="display: none;">Remove</button>
            </div>
            <div class="product-image-grid" id="productImageGrid"></div>
            <small class="form-hint" id="productImageHint"></small>

            <div class="hello-featured" id="helloFeatured">
              <span class="form-label">Hello Page Featured Product</span>
              <div class="product-image-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="featureEtsyBtn" data-channel="etsy">&#11088; Feature on hello (Etsy)</button>
                <button type="button" class="btn btn-secondary btn-sm" id="featurePatreonBtn" data-channel="patreon">&#11088; Feature on hello (Patreon)</button>
                <button type="button" class="btn btn-secondary btn-sm" id="unpinHelloBtn" style="display: none;">Unpin</button>
              </div>
              <small class="form-hint" id="helloFeaturedHint"></small>
            </div>

            <!-- hello's phone-only Quick Cards: square image + Short Blurb.
                 api/hello-quick-cards.php; renderQuickCard() owns the state. -->
            <div class="hello-featured" id="helloQuickCard">
              <span class="form-label">Hello Page Quick Cards</span>
              <div class="product-image-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="quickCardAddBtn">&#128241; Add to Quick Cards</button>
                <button type="button" class="btn btn-secondary btn-sm" id="quickCardRemoveBtn" style="display: none;">Remove from Quick Cards</button>
              </div>
              <small class="form-hint" id="quickCardHint"></small>
            </div>

            <!-- One MP4 per project, kept on frenikadevon under the saved slug; the
                 /puzzles card, hello's featured tile and a giveaway's prize section
                 read it from there. api/project-video.php; renderProjectVideo() owns it. -->
            <div class="hello-featured" id="productVideo">
              <span class="form-label">Product Video</span>
              <div class="product-image-actions">
                <label class="btn btn-secondary btn-sm product-image-upload">
                  <span id="productVideoUploadLabel">&#127916; Upload MP4</span>
                  <input type="file" id="productVideoInput" accept="video/mp4,.mp4" hidden>
                </label>
                <button type="button" class="btn btn-secondary btn-sm" id="productVideoDeleteBtn" style="display: none;">Remove</button>
              </div>
              <video class="product-video-preview" id="productVideoPreview" controls playsinline preload="metadata" style="display: none;"></video>
              <small class="form-hint" id="productVideoHint"></small>
            </div>
          </div>

          <!--
            PUZZLE SHELF — what puzzle types get instead of the field above.
            Every elimination puzzle lives on one page, so this is a link to it
            rather than an editable URL, plus the state of THIS project's card:

              not on the shelf  -> a + that posts the card (api/puzzle-listing.php)
              on it, no image   -> a crossed-out image marker; thumbnails are
                                   uploaded by hand in landing-admin
              on it, with image -> just the link

            The card is matched to this project by SLUG. renderPuzzleShelf() in
            js/project-form.js owns all of it.
          -->
          <div id="puzzleShelf" style="display: none;">
            <!-- "Puzzle Book Shelf" for a Book (the books section of the same page). -->
            <span class="form-label" id="puzzleShelfLabel">Puzzle Shelf</span>
            <div class="puzzle-shelf-row">
              <a class="puzzle-shelf-link" id="puzzleShelfLink" href="#" target="_blank" rel="noopener">frenikadevon.com/puzzles</a>
              <button type="button" class="btn btn-secondary btn-shelf-add" id="addToShelfBtn"
                      title="Add this puzzle to the shelf" aria-label="Add this puzzle to the shelf"
                      style="display: none;">+</button>
              <span class="shelf-no-image" id="shelfNoImage" role="img"
                    aria-label="This card has no thumbnail yet"
                    title="This card has no thumbnail yet — upload one in landing-admin"
                    style="display: none;">&#128444;&#65039;</span>
            </div>
            <small class="form-hint" id="puzzleShelfHint"></small>
          </div>

          <!--
            MYSTERY SHELF — where this project stands on frenikadevon.com/mystery,
            grouped there under its Theme. A mystery type is listed by every Save
            (api/site-sync.php), so the row is only a status line. The + is for a
            Simply Creative Games project of another type, which is listed only
            when someone chooses to (Details.mysteryShelf, api/mystery-shelf.php);
            the checkbox stays, hidden, so a Save still sends that choice.
            Shown by applyProductType(); renderMysteryShelf() owns the + and hint.
          -->
          <div id="mysteryShelfGroup" style="display: none;">
            <span class="form-label">Mystery Shelf</span>
            <div class="puzzle-shelf-row">
              <a class="puzzle-shelf-link" href="https://frenikadevon.com/mystery#shelf" target="_blank" rel="noopener">frenikadevon.com/mystery</a>
              <button type="button" class="btn btn-secondary btn-shelf-add" id="addToMysteryShelfBtn"
                      title="Add this project to the mystery shelf" aria-label="Add this project to the mystery shelf"
                      style="display: none;">+</button>
              <input type="checkbox" id="mysteryShelf" hidden>
            </div>
            <small class="form-hint" id="mysteryShelfHint"></small>
          </div>

          <!--
            Campaign links, and the button that builds them. Both moved here
            from under the Landing Page field: they are LINKS, and this is the
            section for links — the panel had grown to seven rows sitting
            between the slug and the release dates, pushing everything the form
            is actually for further down the page.

            The button and the panel are two states of one thing (links missing
            / links present), so they travel together.
          -->
          <div class="landing-actions" id="utmActions">
            <button type="button" class="btn btn-secondary btn-sm" id="createUtmBtn" style="display: none;">
              🔗 Create UTM Links
            </button>
          </div>

          <!-- Generated campaign links, one row per channel, each copyable. -->
          <div class="utm-panel" id="utmPanel" style="display: none;">
            <div class="utm-panel-head">
              <span class="utm-panel-title">Campaign links</span>
              <button type="button" class="btn btn-secondary btn-sm" id="refreshUtmBtn"
                      title="Rebuild every link from the current landing page URL">Regenerate</button>
            </div>
            <div class="utm-list" id="utmList"></div>
            <small class="form-hint">
              Tag every post with its channel's link so the launch retro can tell you which one actually worked.
            </small>
          </div>

          <!-- The four MARKETING flags that used to sit here moved to their own
               sidebar card (see "Marketing" in the aside): they are Definition
               of Done requirements, so they belong beside the DoD checklist
               that grades them, not among the links.

               Expansion Pack stays. It is a property of the product, not a
               launch task, and it gates nothing. -->
          <div class="checkbox-grid">
            <!-- Hidden for puzzle types (they don't get expansions), unless one
                 is already ticked — hiding a checked box would leave it true
                 with no way to clear it. applyProductType() owns that. -->
            <label class="checkbox-label" id="expansionLabel">
              <input type="checkbox" id="expansion" class="checkbox-input">
              <span class="checkbox-text">Expansion Pack</span>
            </label>
            <!-- Expansion Pack's twin, for printable mysteries only: the extra
                 host-side bundle sold as its own product. Shown for that type
                 alone (unless already ticked, same rule as above) — a puzzle
                 has nothing to host and an online mystery runs itself.
                 A project can have both: an expansion adds to the game, a host
                 pack adds to the hosting. See sql/028. -->
            <label class="checkbox-label" id="hostPackLabel">
              <input type="checkbox" id="hostPack" class="checkbox-input">
              <span class="checkbox-text">Host Pack</span>
            </label>
            <!-- The mysteries' third pack (sql/068): an add-on sold as its own
                 product. Offered to the Mystery types only (unless already
                 ticked, same rule as above). renderAddOnLink() owns it. -->
            <label class="checkbox-label" id="addOnLabel">
              <input type="checkbox" id="addOn" class="checkbox-input">
              <span class="checkbox-text">Add-On</span>
            </label>
          </div>

          <!--
            The Expansion Pack's own slug (sql/044), which Metrics matches against its
            Etsy SKU. Shown while the box is ticked; ticking it fills in
            <project slug>-exp. 32 characters at most, Etsy's SKU limit. renderExpansionLink() owns the visibility.
          -->
          <div class="form-group" id="expansionSlugGroup" style="display: none;">
            <label for="expansionSlug" class="form-label">Expansion Pack Slug</label>
            <input
              type="text"
              id="expansionSlug"
              class="form-input"
              placeholder="e.g. firecracker-finale-exp"
              maxlength="32"
              autocomplete="off"
            >
            <small class="form-hint">Lowercase, hyphenated, 32 characters max. Use it as the Expansion Pack's Etsy SKU so Metrics can match its sales.</small>
          </div>

          <!--
            Where the expansion pack is sold. Revealed by the checkbox directly
            above it — tick the box and the field appears under it — and only
            for the types that can have an expansion at all: puzzles don't, so
            it stays hidden for them exactly as the checkbox does.

            A separate column from `listing` on purpose (sql/025): that one is
            the product's OWN Etsy listing, which the Definition of Done, the
            pretty /go/etsy link and the puzzle shelf all read. An expansion is
            a second product with its own URL.

            renderExpansionLink() in js/project-form.js owns the visibility.
          -->
          <div class="form-group" id="expansionLinkGroup" style="display: none;">
            <label for="expansionLink" class="form-label">Expansion Pack Link</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="expansionLink"
                class="form-input"
                placeholder="https://www.etsy.com/listing/... — or notes"
                maxlength="250"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openExpansionBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the expansion pack link in a new tab">&#127758;</a>
            </div>
          </div>

          <!--
            The Host Pack's own slug (sql/044), which Metrics matches against its
            Etsy SKU. Shown while the box is ticked; ticking it fills in
            <project slug>-host. 32 characters at most, Etsy's SKU limit. renderHostPackLink() owns the visibility.
          -->
          <div class="form-group" id="hostPackSlugGroup" style="display: none;">
            <label for="hostPackSlug" class="form-label">Host Pack Slug</label>
            <input
              type="text"
              id="hostPackSlug"
              class="form-input"
              placeholder="e.g. firecracker-finale-host"
              maxlength="32"
              autocomplete="off"
            >
            <small class="form-hint">Lowercase, hyphenated, 32 characters max. Use it as the Host Pack's Etsy SKU so Metrics can match its sales.</small>
          </div>

          <!--
            Where the host pack is sold. Same arrangement as the expansion link
            directly above it: revealed by its own checkbox, hidden for the
            types that can't have one, and kept out of `listing` because that
            column is the product's OWN Etsy listing (sql/028).

            renderHostPackLink() in js/project-form.js owns the visibility.
          -->
          <div class="form-group" id="hostPackLinkGroup" style="display: none;">
            <label for="hostPackLink" class="form-label">Host Pack Link</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="hostPackLink"
                class="form-input"
                placeholder="https://www.etsy.com/listing/... — or notes"
                maxlength="250"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openHostPackBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the host pack link in a new tab">&#127758;</a>
            </div>
          </div>

          <!--
            The Add-On's own slug (sql/068), which Metrics matches against its
            Etsy SKU. Shown while the box is ticked; ticking it fills in
            <project slug>-addon. renderAddOnLink() owns the visibility.
          -->
          <div class="form-group" id="addOnSlugGroup" style="display: none;">
            <label for="addOnSlug" class="form-label">Add-On Slug</label>
            <input
              type="text"
              id="addOnSlug"
              class="form-input"
              placeholder="e.g. firecracker-finale-addon"
              maxlength="32"
              autocomplete="off"
            >
            <small class="form-hint">Lowercase, hyphenated, 32 characters max. Use it as the Add-On's Etsy SKU so Metrics can match its sales.</small>
          </div>

          <!--
            Where the add-on is sold. Same arrangement as the host pack link
            above, kept out of `listing` for the same reason (sql/068).
          -->
          <div class="form-group" id="addOnLinkGroup" style="display: none;">
            <label for="addOnLink" class="form-label">Add-On Link</label>
            <div class="input-with-btn">
              <input
                type="text"
                id="addOnLink"
                class="form-input"
                placeholder="https://www.etsy.com/listing/... — or notes"
                maxlength="250"
                autocomplete="off"
              >
              <a class="btn btn-secondary btn-open-link" id="openAddOnBtn" target="_blank" rel="noopener noreferrer"
                      role="button" aria-disabled="true" aria-label="Open the add-on link in a new tab">&#127758;</a>
            </div>
          </div>
        </div>

        <!-- ── Etsy follow-up messages (sql/067) — copied by Metrics' follow-ups
             page for this product's Etsy orders (SKU = slug). Blank = Metrics' default. ── -->
        <div class="form-section">
          <h3 class="form-section-title">Etsy Follow-up Messages</h3>
          <small class="form-hint">Copied on Metrics' Follow-ups page for Etsy orders whose SKU is this project's slug. Leave one blank to use the default message. <code>[first name]</code> stays as typed; <code>{product}</code> becomes the product name.</small>
          <div class="form-group">
            <label for="followupMessage" class="form-label">Follow-up Message (thank-you)</label>
            <textarea
              id="followupMessage"
              class="form-input form-textarea"
              placeholder="Blank = the default thank-you message in Metrics"
              maxlength="5000"
              rows="8"
            ></textarea>
          </div>
          <!-- When the check-in below is due (sql/076). Until someone chooses, the
               Mystery types are off and every other type is on at 7 days
               (renderCheckIn() in js/project-form.js). -->
          <div class="form-group">
            <label class="checkbox-label">
              <input type="checkbox" id="sendCheckIn" class="switch-input" role="switch">
              <span class="checkbox-text">Send Check-In Message</span>
            </label>
            <div id="checkInDaysGroup" class="check-in-days" hidden>
              <label for="checkInDays" class="form-label">Send it this long after the order</label>
              <select id="checkInDays" class="form-input form-select"></select>
            </div>
            <small class="form-hint" id="checkInHint"></small>
          </div>
          <div class="form-group">
            <label for="sevenDayMessage" class="form-label">Check-In Message (with the review ask)</label>
            <textarea
              id="sevenDayMessage"
              class="form-input form-textarea"
              placeholder="Blank = the default check-in message in Metrics"
              maxlength="5000"
              rows="8"
            ></textarea>
          </div>
          <!-- Special Message (sql/069): special projects only (renderSpecialMessage()
               in js/project-form.js; a saved value keeps it on screen). From its
               date, Metrics' Follow-ups page lists every order of this slug under
               Special Messages with one Copy button, until it is marked sent. -->
          <div id="specialMessageGroup" hidden>
            <div class="form-group">
              <label for="specialMessage" class="form-label">Special Message</label>
              <textarea
                id="specialMessage"
                class="form-input form-textarea"
                placeholder="A one-off message to everyone who bought this project"
                maxlength="5000"
                rows="8"
              ></textarea>
            </div>
            <div class="form-group">
              <label for="specialMessageDate" class="form-label">Special Message Date</label>
              <input type="date" id="specialMessageDate" class="form-input">
              <small class="form-hint">On this day, Metrics' Follow-ups page lists every Etsy order whose SKU is this project's slug under <strong>Special Messages</strong>, with one Copy button and an Open order button per order. It stays there until marked sent; a new date brings it back.</small>
            </div>
          </div>
        </div>

        <!-- ── Notes (sql/042) — free text that feeds nothing else ── -->
        <div class="form-section">
          <h3 class="form-section-title">Notes</h3>
          <div class="form-group">
            <label for="notes" class="form-label">Notes</label>
            <textarea
              id="notes"
              class="form-input form-textarea"
              placeholder="Anything worth remembering about this project"
              maxlength="20000"
              rows="8"
            ></textarea>
          </div>
        </div>

        <div class="form-actions">
          <button type="button" class="btn btn-secondary" id="cancelBtn">Cancel</button>
          <button type="submit" class="btn btn-primary" id="submitBtn">Submit</button>
        </div>

    </div><!-- /.form-main (left column) -->

    <aside class="form-side">

      <!-- ── Project information (edit mode only) ──
           First card in the sidebar, above Status: it is the "what am I looking
           at" summary, and the two release countdowns in it are the thing most
           worth seeing before touching anything else.

           A countdown row is DROPPED once that date has passed rather than
           shown as a negative or a "released" badge — the section is release
           *information*, and a product that is out has no time left to run. The
           two dates are independent (Patreon usually leads Etsy), so they come
           and go separately. A date that was never set is dropped too: there is
           nothing to count down to. renderReleaseCountdowns() owns it. -->
      <div class="form-side-card" id="projectInfoSection" style="display: none;">
        <h3 class="info-title">Project Information</h3>
        <div class="info-grid">
          <div class="info-item" id="infoEtsyCountdownItem" style="display: none;">
            <span class="info-label">Days Until Etsy Release</span>
            <span class="info-value info-countdown" id="infoEtsyCountdown">&mdash;</span>
          </div>
          <div class="info-item" id="infoPatreonCountdownItem" style="display: none;">
            <span class="info-label">Days Until Patreon Release</span>
            <span class="info-value info-countdown" id="infoPatreonCountdown">&mdash;</span>
          </div>
          <!-- An escape room's two launch dates, counted the same way. A room
               has no Etsy or Patreon date, so these are what it shows instead. -->
          <div class="info-item" id="infoEarlyCountdownItem" style="display: none;">
            <span class="info-label">Days Until Early Release</span>
            <span class="info-value info-countdown" id="infoEarlyCountdown">&mdash;</span>
          </div>
          <div class="info-item" id="infoLiveCountdownItem" style="display: none;">
            <span class="info-label">Days Until Access Live</span>
            <span class="info-value info-countdown" id="infoLiveCountdown">&mdash;</span>
          </div>
          <div class="info-item">
            <span class="info-label">Date Created</span>
            <span class="info-value" id="infoCreated">&mdash;</span>
          </div>
          <div class="info-item">
            <span class="info-label">Last Updated</span>
            <span class="info-value" id="infoUpdated">&mdash;</span>
          </div>
        </div>
      </div>

      <!-- ── Needs You (edit mode only) ──
           What a person still has to do for this project, from its open
           Priorities tasks. js/needs-you.js. -->
      <div class="form-side-card" id="needsYouCard" style="display: none;">
        <h3 class="info-title">Needs You</h3>
        <div id="needsYouList"></div>
      </div>

      <div class="form-side-card">
        <div class="form-group">
          <label for="status" class="form-label">Status</label>
          <select id="status" class="form-input form-select">
            <option value="Icebox">Icebox &mdash; parked</option>
            <option value="Backlog">Backlog</option>
            <option value="Next">Next</option>
            <option value="In Progress">In Progress</option>
            <option value="Review">Review</option>
            <option value="Done">Done</option>
            <option value="Archive">Archive &mdash; force Done (skips the checklist)</option>
          </select>
        </div>

        <div class="form-group">
          <label for="lane" class="form-label">Swimlane</label>
          <select id="lane" class="form-input form-select">
            <option value="">Unassigned</option>
            <option value="Lane 1 · Puzzles &amp; Games">Lane 1 · Puzzles &amp; Games</option>
            <option value="Lane 2 · Growth Bet">Lane 2 · Growth Bet</option>
            <option value="Lane 3 · Mindful &amp; Shopify">Lane 3 · Mindful &amp; Shopify</option>
            <option value="Lane 4 · Business Support">Lane 4 · Business Support</option>
          </select>
          <small class="form-hint">Which product-line lane this card runs in on the board. Lanes share the WIP limit of 3.</small>
        </div>

        <!-- ── Blocked flag ──
             A toggle BUTTON rather than a checkbox: it sits alone in the
             sidebar between two full-width selects, where a 17px tick box and a
             long label read as an afterthought. The <input> is still here,
             visually hidden inside the label — so `blocked.checked`, its change
             event and the form submit all keep working untouched, and the
             control stays keyboard- and screen-reader-native. Same technique as
             .segmented-option. -->
        <div class="form-group">
          <label class="toggle-btn" id="blockedToggle">
            <input type="checkbox" id="blocked" class="toggle-btn-input">
            <span class="toggle-btn-face">
              <span class="toggle-btn-mark" aria-hidden="true">&#9940;</span>
              <span class="toggle-btn-text">Blocked</span>
            </span>
          </label>
          <small class="form-hint">A blocked card can&rsquo;t advance to a later column until it&rsquo;s cleared.</small>
          <div id="blockedReasonWrap" style="display: none; margin-top: 8px;">
            <input
              type="text"
              id="blockedReason"
              class="form-input"
              placeholder="Why is this blocked?"
              maxlength="500"
              autocomplete="off"
            >
          </div>
        </div>

        <!-- ── Definition of Done (live requirement checklist) ── -->
        <div class="form-group" style="margin-bottom: 0;">
          <label class="form-label">Definition of Done</label>
          <div class="dod-panel" id="dodPanel">
            <small class="form-hint" id="dodFreeNote" style="display: none; margin-top: 0;">This is the free gift for joining the list, so nothing is required to reach Review or Done.</small>
            <div class="dod-group" id="dodReviewGroup">
              <div class="dod-group-title">To reach <strong>Review</strong></div>
              <ul class="dod-list" id="dodReviewList"></ul>
            </div>
            <div class="dod-group" id="dodDoneGroup">
              <div class="dod-group-title">To reach <strong>Done</strong> <span class="dod-group-note">(plus everything in Review)</span></div>
              <ul class="dod-list" id="dodDoneList"></ul>
            </div>
          </div>
        </div>
      </div>

      <!-- ── Important Dates (read-only; seeded by the skill imports) ── -->
      <div class="form-side-card dates-card" id="datesCard" style="display: none;">
        <label class="form-label">Important Dates</label>
        <ul class="dates-list" id="datesList"></ul>
        <p class="dates-empty" id="datesEmpty" style="display: none;">
          No dates yet — they arrive with the project's <code>Project Data.json</code> import,
          or with <strong>Import Dates</strong> below.
        </p>
        <!-- For a project with no Project Data import: Import Tasks / Import
             Content's counterpart for this card, in the same dialog. It sits
             here rather than in the Marketing card because this is the list it
             fills. Disabled until the project is saved. -->
        <div class="linked-import-actions">
          <button type="button" class="btn btn-secondary btn-sm" id="importDatesBtn" disabled>Import Dates</button>
        </div>
      </div>

      <!-- ── Marketing ──
           The four flags DONE requires on top of everything in Review
           (dodDoneMissing() in config/dod.php). They live in the sidebar, above
           the to-dos and under the Definition of Done panel that grades them,
           because that is the question they answer: "what is left before this
           can be called shipped?" Among the links in the left column they read
           as metadata about the product, which they are not — they are launch
           tasks. -->
      <div class="form-side-card" id="marketingCard">
        <h3 class="info-title">Marketing</h3>
        <div class="checkbox-grid checkbox-grid-side">
          <label class="checkbox-label">
            <input type="checkbox" id="pinterest" class="checkbox-input">
            <span class="checkbox-text">Pinterest</span>
          </label>
          <label class="checkbox-label">
            <input type="checkbox" id="blog" class="checkbox-input">
            <span class="checkbox-text">Blog</span>
          </label>
          <label class="checkbox-label">
            <input type="checkbox" id="email" class="checkbox-input">
            <span class="checkbox-text">Email</span>
          </label>
          <label class="checkbox-label">
            <input type="checkbox" id="socialMedia" class="checkbox-input">
            <span class="checkbox-text">Social Media</span>
          </label>
        </div>
        <small class="form-hint">All four are required before a card can reach <strong>Done</strong>.</small>
        <!-- For a project with no Project Data file: import the skill's standalone
             Marketing Timeline / Content Calendar and file it under THIS project,
             exactly as the bundle import would. Disabled until the project is
             saved — the link is the saved project name. -->
        <div class="linked-import-actions">
          <button type="button" class="btn btn-secondary btn-sm" id="importTasksBtn" disabled>Import Tasks</button>
          <button type="button" class="btn btn-secondary btn-sm" id="importContentBtn" disabled>Import Content</button>
          <!-- Opens this project's page in the Content Guide (content app, new tab),
               found there by the saved project name. A link, so it can't be
               disabled: renderLinkedImportButtons() hides it until saved. -->
          <a class="btn btn-secondary btn-sm" id="contentGuideLink" target="_blank" rel="noopener" style="display: none;">Content Guide</a>
        </div>
        <!-- Marketing prompts: the Content Generator's prompts flagged "Send to
             projects", {project_name} filled in (api/project-prompts.php).
             ✓ Done takes one off THIS project's list; the "N done" toggle is the
             way back, like the completed to-dos. Loaded only when the button is
             pressed (it is a call to the Content app), shown once saved. Every
             button is type="button" — this card is inside #projectForm. -->
        <div class="linked-import-actions" id="marketingPromptsActions" style="display: none;">
          <button type="button" class="btn btn-secondary btn-sm" id="showPromptsBtn">Show Marketing Prompts</button>
        </div>
        <div class="marketing-prompts" id="marketingPrompts" style="display: none;">
          <div class="marketing-prompts-title">Marketing Prompts</div>
          <p class="form-hint" id="marketingPromptsNote" style="display: none;"></p>
          <div id="marketingPromptsList" class="todos-list"></div>
          <p class="todos-empty" id="marketingPromptsEmpty" style="display: none;">All prompts done!</p>
          <div id="marketingPromptsDoneSection" style="display: none;">
            <button type="button" class="todos-completed-toggle" id="marketingPromptsDoneToggle" aria-expanded="false">
              <span class="todos-completed-caret" aria-hidden="true">▸</span>
              <span id="marketingPromptsDoneCount"></span>
            </button>
            <div id="marketingPromptsDoneList" class="todos-list" style="display: none;"></div>
          </div>
        </div>
      </div>

      <!-- Patreon Posts (sql/058, api/patreon-posts.php): the copy the puzzle
           skill writes into Project Data.json as `patreonPosts` (Coming Soon,
           Sneak Peek, Sale, Review). Each row shows the post type, the date it
           goes out (from its Important Dates milestone, so it moves with the
           plan), the Patreon title with its own copy button, and Copy for the
           post itself. Hidden until the project has posts. renderPatreonPosts()
           in js/project-form.js owns it; every button is type="button". -->
      <div class="form-side-card" id="patreonPostsCard" style="display: none;">
        <h3 class="info-title">Patreon Posts</h3>
        <p class="form-hint" id="patreonPostsNote" style="display: none;"></p>
        <div id="patreonPostsList" class="patreon-posts"></div>
      </div>

      <!-- Emails (sql/059, api/project-emails.php): the launch emails the puzzle
           skill writes into Project Data.json as `emails` (Teaser, Launch).
           Each shows its send date (from its Important Dates milestone) and
           Copy buttons for the subject, the preview line and the email itself.
           Hidden until the project has emails. renderProjectEmails() in
           js/project-form.js owns it; every button is type="button". -->
      <div class="form-side-card" id="projectEmailsCard" style="display: none;">
        <h3 class="info-title">Emails</h3>
        <p class="form-hint" id="projectEmailsNote" style="display: none;"></p>
        <div id="projectEmailsList" class="patreon-posts"></div>
      </div>

      <!-- Launch Posts (sql/080, api/launch-posts.php): the Instagram Coming Soon,
           Available Now and Last Call posts. Captions come from the import
           (`launchPosts`); Images are ready finds each picture in the project's
           Dropbox Images folder and schedules it in the Content app. Hidden until
           the project has captions. renderLaunchPosts() in js/project-form.js. -->
      <div class="form-side-card" id="launchPostsCard" style="display: none;">
        <h3 class="info-title">Launch Posts</h3>
        <p class="form-hint" id="launchPostsNote" style="display: none;"></p>
        <div id="launchPostsList" class="patreon-posts"></div>
        <button type="button" class="btn btn-secondary launch-posts-btn" id="launchPostsBtn" disabled
                title="Look in the project's Dropbox Images folder and schedule each post on Instagram">Images are ready</button>
        <p class="form-hint">Schedules each post on Instagram from the project's Dropbox Images folder, using the saved dates.</p>
        <ul class="launch-posts-results" id="launchPostsResults" aria-live="polite" style="display: none;"></ul>
      </div>

      <!-- Pinterest (sql/061, api/project-pins.php): the Pinterest entries of the
           project's Content Calendar (the dated pins and the pin-ideas bank),
           kept by the bundle import and the Import Content button. Each shows
           the date to schedule it (following the Etsy release), its board, and
           the pin title and description with their own Copy buttons. Hidden
           until the project has pins. renderProjectPins() in js/project-form.js. -->
      <div class="form-side-card" id="pinsCard" style="display: none;">
        <h3 class="info-title">Pinterest <span class="pins-count" id="pinsCount"></span></h3>
        <p class="form-hint" id="pinsNote" style="display: none;"></p>
        <div id="pinsList" class="patreon-posts"></div>
      </div>

      <!-- Blog Posts (sql/060, api/blog-sync.php GET): the project's posts on
           blog.frenikadevon.com — Behind the design, Launch, Puzzle tips,
           Evergreen — each with the date and time it is scheduled for on the
           blog, its status, and links to view or edit it there. Read from what
           the tracker last heard (no call to the blog on load). Hidden until
           the project has posts. renderBlogPosts() in js/project-form.js. -->
      <div class="form-side-card" id="blogPostsCard" style="display: none;">
        <h3 class="info-title">Blog Posts</h3>
        <p class="form-hint" id="blogPostsNote" style="display: none;"></p>
        <div id="blogPostsList" class="patreon-posts"></div>
      </div>

      <div class="todos-panel" id="todosPanel" style="display: none;">
      <div class="todos-panel-inner">
        <h3 class="todos-panel-title">To Dos</h3>

        <div id="todosLoading" class="loading-state" style="padding: 32px 0;">
          <div class="spinner"></div>
          <p>Loading to-dos...</p>
        </div>

        <div id="todosContent" style="display: none;">
          <div id="pendingSection">
            <h4 class="todos-group-title">Pending</h4>
            <div id="pendingList" class="todos-list"></div>
            <p class="todos-empty" id="pendingEmpty" style="display: none;">All done!</p>
          </div>

          <!-- A ticked to-do drops off the list, the way an Action Item does.
               It is kept behind this toggle rather than gone altogether, so a
               mis-ticked one can still be found and unticked. type="button" is
               load-bearing: this sits inside #projectForm and a bare <button>
               would submit it. -->
          <div id="completedSection" style="display: none;">
            <button type="button" class="todos-completed-toggle" id="completedToggle" aria-expanded="false">
              <span class="todos-completed-caret" aria-hidden="true">▸</span>
              <span id="completedCount"></span>
            </button>
            <div id="completedList" class="todos-list" style="display: none;"></div>
          </div>
        </div>
      </div>
    </div>
    </aside>
    </form>
  </main>

  <!--
    Create Landing Page. Takes the Landing Page JSON the puzzle/mystery skills
    generate, POSTs it to api/landing-page.php, which creates the page on
    frenikadevon.com and generates this project's campaign links.
    Sits OUTSIDE the form above so its buttons can never submit the project.
  -->
  <div class="modal-overlay" id="landingModal" style="display: none;">
    <div class="modal">
      <div class="modal-header">
        <h2 class="modal-title">Create Landing Page</h2>
        <button type="button" class="modal-close" id="closeLandingModal" aria-label="Close">✕</button>
      </div>
      <div class="modal-body">
        <p class="action-subtitle">
          Upload the Landing Page JSON for this project, or paste it below. The page is created at
          <code id="landingSlugPreview">/your-slug</code> on frenikadevon.com, and its campaign links
          are generated automatically.
        </p>
        <textarea
          id="landingJsonInput"
          class="form-input form-textarea"
          rows="10"
          placeholder='{ "title": "The Haunting of Hollow Lantern Inn", "tagline": "...", ... }'
          spellcheck="false"
        ></textarea>
        <input type="file" id="landingFileInput" accept=".json,application/json" style="display: none;">
        <p class="landing-modal-msg" id="landingModalMsg" role="status" aria-live="polite"></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" id="landingChooseFileBtn">Choose File…</button>
        <button type="button" class="btn btn-primary" id="landingSubmitBtn">Create Page</button>
      </div>
    </div>
  </div>

  <!--
    Puzzle share links. Three links per puzzle, identical but for the trailing
    &platform= tag, which is the Puzzles app's campaign tracking: it is what
    makes a scan off a printed Etsy insert count as an Etsy visit over there.
    That tag is the reason all three exist and the reason using the General one
    everywhere quietly throws the attribution away.

    Each row copies its link, or downloads that link as a QR PNG
    (api/puzzle-qr.php encodes the SAME URL, so a printed symbol can never point
    somewhere the on-screen link doesn't).

    Outside the form, like the landing dialog, so its buttons can't submit.
  -->
  <div class="modal-overlay" id="puzzleLinksModal" style="display: none;">
    <div class="modal modal-wide">
      <div class="modal-header">
        <h2 class="modal-title">Puzzle Links</h2>
        <button type="button" class="modal-close" id="closePuzzleLinksModal" aria-label="Close">&#10005;</button>
      </div>
      <div class="modal-body">
        <p class="action-subtitle">
          Where solvers enter <code id="puzzleLinksCode">&mdash;</code>. Each link carries its own
          platform tag, so the Puzzles app can tell an Etsy scan from a Patreon one &mdash;
          use the matching link (or its QR) on each platform, not the General one everywhere.
        </p>
        <div class="puzzle-link-list" id="puzzleLinkList"></div>
        <p class="landing-modal-msg" id="puzzleLinksMsg" role="status" aria-live="polite"></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" id="puzzleLinksDoneBtn">Done</button>
      </div>
    </div>
  </div>

  <!--
    Create Puzzle. The puzzle counterpart of Create Landing Page above, and
    deliberately the same shape: take the JSON the puzzle skill already wrote,
    POST it to api/puzzle-create.php, which creates the puzzle in the vault and
    records its code on this project. Shown only when the project has no puzzle
    code yet.
  -->
  <div class="modal-overlay" id="puzzleModal" style="display: none;">
    <div class="modal">
      <div class="modal-header">
        <h2 class="modal-title">Create Puzzle</h2>
        <button type="button" class="modal-close" id="closePuzzleModal" aria-label="Close">&#10005;</button>
      </div>
      <div class="modal-body">
        <p class="action-subtitle">
          Upload this project's <strong>Project Data JSON</strong> (or paste it below). The puzzle is
          created in the vault at <code><?= htmlspecialchars(PUZZLE_VAULT_BASE, ENT_QUOTES) ?></code>
          with its hints, completion note and solution code, and its
          <strong>Puzzle Code</strong> is saved to this project.
        </p>
        <textarea
          id="puzzleJsonInput"
          class="form-input form-textarea"
          rows="10"
          placeholder='{ "projectName": "...", "details": { "accessCode": "MANOR26", "solutionCode": "7", "hints": [ ... ] } }'
          spellcheck="false"
        ></textarea>
        <input type="file" id="puzzleFileInput" accept=".json,application/json" style="display: none;">
        <p class="landing-modal-msg" id="puzzleModalMsg" role="status" aria-live="polite"></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" id="puzzleChooseFileBtn">Choose File&hellip;</button>
        <button type="button" class="btn btn-primary" id="puzzleSubmitBtn">Create Puzzle</button>
      </div>
    </div>
  </div>

  <!--
    Import Tasks / Import Content / Import Dates. One dialog for all three: takes
    the skill's Marketing Timeline.json (-> Priorities) or Content Calendar.json
    (-> Content Generator) — or a whole Project Data.json, from which the
    matching section is picked — and files every item under this project. Import
    Dates takes the Project Data.json's importantDates (-> this project's
    Important Dates card). js/project-form.js fills in the wording for whichever
    button opened it.
  -->
  <div class="modal-overlay" id="linkedImportModal" style="display: none;">
    <div class="modal">
      <div class="modal-header">
        <h2 class="modal-title" id="linkedImportTitle">Import Tasks</h2>
        <button type="button" class="modal-close" id="closeLinkedImportModal" aria-label="Close">&#10005;</button>
      </div>
      <div class="modal-body">
        <p class="action-subtitle" id="linkedImportSubtitle"></p>
        <textarea
          id="linkedImportInput"
          class="form-input form-textarea"
          rows="10"
          spellcheck="false"
        ></textarea>
        <input type="file" id="linkedImportFileInput" accept=".json,application/json" style="display: none;">
        <p class="landing-modal-msg" id="linkedImportMsg" role="status" aria-live="polite"></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" id="linkedImportChooseFileBtn">Choose File&hellip;</button>
        <button type="button" class="btn btn-primary" id="linkedImportSubmitBtn">Import</button>
      </div>
    </div>
  </div>

  <div class="toast" id="toast"></div>

  <script>
    // From config/pretty-links.php — one definition of where /go lives, shared
    // by the form, the summary panel and api/listing-link.php.
    window.PRETTY_LINK_BASE = <?= json_encode(PRETTY_LINK_BASE) ?>;

    // From config/puzzle-vault.php. Emitted rather than hardcoded in the JS so
    // the shelf URL and the elimination-type keys have ONE definition each —
    // the keys in particular are frenikadevon's, and a JS copy that drifted
    // would post a badge that site silently drops.
    window.PUZZLE_LANDING_PAGE = <?= json_encode(PUZZLE_LANDING_PAGE) ?>;
    window.PUZZLE_BOOK_PAGE    = <?= json_encode(PUZZLE_BOOK_PAGE) ?>;
    // An Online Puzzle's front door and admin — the Puzzle Desk row.
    window.PUZZLE_DESK_PAGE    = <?= json_encode(PUZZLE_DESK_PAGE) ?>;
    window.PUZZLE_DESK_SECTION_PAGE = <?= json_encode(PUZZLE_DESK_SECTION_PAGE) ?>;
    window.PUZZLE_DESK_ADMIN   = <?= json_encode(PUZZLE_DESK_ADMIN) ?>;
    window.ELIMINATION_TYPES   = <?= json_encode(ELIMINATION_TYPES) ?>;
    window.DIFFICULTY_LEVELS   = <?= json_encode(DIFFICULTY_LEVELS) ?>;
    // From config/seasons.php — the keys are what Details.season stores.
    window.SEASONS             = <?= json_encode(SEASONS) ?>;
    // From config/check-in.php — the days the check-in dropdown offers (sql/076).
    window.CHECK_IN_DAYS         = <?= json_encode(CHECK_IN_DAYS) ?>;
    window.CHECK_IN_DEFAULT_DAYS = <?= json_encode(CHECK_IN_DEFAULT_DAYS) ?>;
    // From config/reveal.php — where the Reveal app lives.
    window.REVEAL_BASE         = <?= json_encode(REVEAL_BASE) ?>;
  </script>
  <script src="js/dod.js?v=<?= filemtime(__DIR__ . '/js/dod.js') ?>"></script>
  <script src="js/needs-you.js?v=<?= filemtime(__DIR__ . '/js/needs-you.js') ?>"></script>
  <script src="js/project-form.js?v=<?= filemtime(__DIR__ . '/js/project-form.js') ?>"></script>
</body>
</html>
