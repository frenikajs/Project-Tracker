<?php
require_once __DIR__ . '/config/auth_check.php';
requireAuthRedirect();
require_once __DIR__ . '/config/todo-fields.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?= csrfMetaTag() ?>
  <script src="js/csrf.js?v=<?= filemtime(__DIR__ . '/js/csrf.js') ?>"></script>
  <script src="js/confirm-dialog.js?v=<?= filemtime(__DIR__ . '/js/confirm-dialog.js') ?>"></script>
  <title>Diagnostics — Project Tracker</title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/css/styles.css') ?>">
</head>
<body>

  <header class="app-header">
    <div class="header-content">
      <div class="header-left">
        <button class="btn-back" id="headerBackBtn">← Back</button>
        <h1 class="app-title">Diagnostics</h1>
      </div>
    </div>
  </header>

  <main class="main-content">
    <div class="diag-container">

      <div class="diag-section">
        <h2 class="diag-section-title">Password</h2>
        <p class="diag-section-desc" id="pwStatus">
          The password used to sign in to this app.
        </p>

        <form id="pwForm" autocomplete="off" style="display:grid;gap:10px;max-width:360px">
          <label class="form-label" for="pwCurrent">Current password</label>
          <input class="form-input" type="password" id="pwCurrent" autocomplete="current-password" required>
          <label class="form-label" for="pwNew">New password</label>
          <input class="form-input" type="password" id="pwNew" autocomplete="new-password" required>
          <label class="form-label" for="pwConfirm">Confirm new password</label>
          <input class="form-input" type="password" id="pwConfirm" autocomplete="new-password" required>
          <div><button class="btn btn-primary" type="submit" id="pwSaveBtn">Change Password</button></div>
        </form>

        <div id="pwHistory" class="pw-history"></div>
      </div>

      <div class="diag-section">
        <h2 class="diag-section-title">Database</h2>
        <p class="diag-section-desc">
          Compares the live database with the migration scripts in <code>sql/</code>.
          When a script adds a table or column the database doesn't have yet, it is listed
          here and <strong>Update Database</strong> runs it for you.
        </p>

        <div class="loading-state" id="dbLoading">
          <div class="spinner"></div>
          <p>Checking the database...</p>
        </div>

        <!-- Painted by renderDbStatus() in js/diagnostics.js. -->
        <div id="dbStatus"></div>
      </div>

      <div class="diag-section">
        <h2 class="diag-section-title">Types</h2>
        <p class="diag-section-desc">
          The project types offered on the project form. Types nest one level deep:
          a type with children (<strong>Mystery</strong>, <strong>Puzzle</strong>) is a
          heading and cannot be chosen for a project &mdash; only the types under it can,
          along with any top-level type that has no children of its own.
          Each to-do template below can be scoped to one of these, and a project only
          shows the to-dos for its own type.
          Each type's Definition-of-Done profile, release spine, engine, default channel and
          default platforms are set on <a href="registry.php">Registry &rsaquo; Product Types</a>.
        </p>

        <div class="diag-add-row">
          <input
            type="text"
            id="newTypeInput"
            class="form-input"
            placeholder="Enter a new type..."
            maxlength="50"
            autocomplete="off"
          >
          <select id="newTypeParent" class="form-input" aria-label="Parent type"></select>
          <button class="btn btn-primary" id="addTypeBtn">Add</button>
        </div>

        <div class="loading-state" id="typeLoading">
          <div class="spinner"></div>
          <p>Loading types...</p>
        </div>

        <div class="diag-list" id="typeList"></div>

        <div class="diag-empty" id="typeEmpty" style="display: none;">
          No types defined yet. Add one above.
        </div>
      </div>

      <div class="diag-section">
        <h2 class="diag-section-title">To-Do Templates</h2>
        <p class="diag-section-desc">Add items that should be tracked for a project. Tick one or more types to show the item only on projects of those types, or tick none to track it on every project. Link a field to have the item tick itself once a project fills that field in; it can still be ticked by hand. Each project maintains its own completion state.</p>

        <div class="diag-add-row">
          <input
            type="text"
            id="newTodoInput"
            class="form-input"
            placeholder="Enter a new to-do item..."
            maxlength="250"
            autocomplete="off"
          >
          <button class="btn btn-primary" id="addTodoBtn">Add</button>
        </div>

        <!-- Checkboxes are painted by renderTypeChecks() in js/diagnostics.js.
             None ticked = the item applies to every type. "Special projects"
             is the last box and is a scope of its own, not a type: ticked
             alone it means special projects only. -->
        <div class="diag-type-picker">
          <span class="diag-type-picker-label">Applies to</span>
          <div class="diag-type-checks" id="newTodoTypes"></div>
        </div>

        <!-- Optional: a project field that completes the to-do on its own once
             it is filled (Todos.linkedField, sql/046). Options come from
             TODO_LINK_FIELDS in config/todo-fields.php. -->
        <div class="diag-type-picker">
          <label for="newTodoField" class="diag-type-picker-label">Completes when filled</label>
          <select id="newTodoField" class="form-input diag-type-select diag-link-select"></select>
        </div>

        <div class="diag-filter-row">
          <label for="todoTypeFilter" class="form-label">Show</label>
          <select id="todoTypeFilter" class="form-input diag-type-select"></select>
        </div>

        <div class="loading-state" id="todoLoading">
          <div class="spinner"></div>
          <p>Loading to-dos...</p>
        </div>

        <div class="diag-list" id="todoList"></div>

        <div class="diag-empty" id="todoEmpty" style="display: none;">
          No to-do items defined yet. Add one above.
        </div>
      </div>

    </div>
  </main>

  <div class="toast" id="toast"></div>

  <script>
    window.TODO_LINK_FIELDS = <?= json_encode(TODO_LINK_FIELDS) ?>;
  </script>
  <script src="js/diagnostics.js?v=<?= filemtime(__DIR__ . '/js/diagnostics.js') ?>"></script>
</body>
</html>
