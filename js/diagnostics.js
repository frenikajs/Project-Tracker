// Every request here goes straight to a .php file. When that file is missing on
// the server, .htaccess's SPA fallback serves index.php as a 200 of HTML — so a
// plain res.ok check passes and JSON parsing fails somewhere unrelated. Check
// the content type to tell "not uploaded" apart from a real API error, and pass
// the server's own message through so a DB failure is readable.
async function apiJson(url, options) {
  let res;
  try {
    res = await fetch(url, options);
  } catch (err) {
    throw new Error('Network error - could not reach the server.');
  }

  const body = await res.text();
  const isJson = (res.headers.get('content-type') || '').includes('application/json');

  if (!isJson) {
    // A 5xx HTML page is the host's "temporarily unavailable" page, not a
    // missing file: the request may or may not have finished, so say so.
    const file = url.split('?')[0];
    if ([502, 503, 504, 508].includes(res.status)) {
      throw new Error(`${file}: the server is busy (HTTP ${res.status}) and gave no answer, so a change may not `
                    + 'have been saved. Reload the page to check, then try again.');
    }
    if (res.status >= 500) {
      throw new Error(`${file} failed on the server (HTTP ${res.status}) - see the server error log.`);
    }
    if (body.trimStart().startsWith('<')) {
      throw new Error(`${file} is missing on the server - upload it, then reload.`);
    }
    throw new Error(`${url.split('?')[0]} returned a non-JSON response (HTTP ${res.status}).`);
  }

  let data;
  try {
    data = JSON.parse(body);
  } catch (err) {
    throw new Error(`${url.split('?')[0]} returned malformed JSON.`);
  }

  if (!res.ok) {
    const detail = data.detail ? ` (${data.detail})` : '';
    throw new Error(`${data.error || `HTTP ${res.status}`}${detail}`);
  }
  return data;
}

let todos = [];
let types = [];
let dragSrcRow = null;

// -- Types --------------------------------------------------------------------

async function loadTypes() {
  document.getElementById('typeLoading').style.display = 'flex';
  document.getElementById('typeEmpty').style.display = 'none';

  try {
    types = await apiJson('/api/product-types.php');
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
    types = [];
  }

  renderTypes();
  renderTypeChecks();
  renderParentSelect();
}

// Only a TOP-LEVEL type may be a parent — the hierarchy is one level deep, and
// the server refuses anything deeper (api/product-types.php). Mirrors the shape
// the project form renders: parent heading, leaves beneath it.
function topLevelTypes() {
  return types.filter(t => t.parentID == null);
}

// The <select> shared by the add row and the inline editor. `exclude` keeps a
// type from being offered as its own parent.
function parentOptionsHtml(selectedID = null, exclude = null) {
  const opts = topLevelTypes()
    .filter(t => t.typeID !== exclude)
    .map(t => `<option value="${t.typeID}"${t.typeID == selectedID ? ' selected' : ''}>${escapeHtml(t.typeName)}</option>`)
    .join('');
  return `<option value=""${selectedID == null ? ' selected' : ''}>No parent (top level)</option>` + opts;
}

function renderParentSelect() {
  const sel = document.getElementById('newTypeParent');
  if (!sel) return;
  const prev = sel.value;
  sel.innerHTML = parentOptionsHtml();
  sel.value = prev;
}

function renderTypes() {
  const list    = document.getElementById('typeList');
  const loading = document.getElementById('typeLoading');
  const empty   = document.getElementById('typeEmpty');

  loading.style.display = 'none';

  if (types.length === 0) {
    list.innerHTML = '';
    empty.style.display = 'block';
    return;
  }

  empty.style.display = 'none';
  list.innerHTML = '';

  types.forEach(type => {
    const row = document.createElement('div');
    row.className = 'diag-todo-row';
    row.dataset.id = type.typeID;
    row.draggable = true;

    // A type with children is a heading, not something a project can be — say
    // so where the project count would otherwise read as "nobody uses this".
    const children = type.childCount ?? 0;
    const counts = children > 0
      ? `${children} child type${children === 1 ? '' : 's'} · heading only`
      : `${type.todoCount} to-do${type.todoCount === 1 ? '' : 's'} · `
        + `${type.projectCount} project${type.projectCount === 1 ? '' : 's'}`;

    const parent = type.parentID != null ? types.find(t => t.typeID === type.parentID) : null;
    const label  = parent
      ? `<span class="diag-type-parent">${escapeHtml(parent.typeName)} ›</span> ${escapeHtml(type.typeName)}`
      : escapeHtml(type.typeName);

    row.innerHTML = `
      <span class="diag-drag-handle" title="Drag to reorder">&#x2630;</span>
      <span class="diag-todo-text">${label}</span>
      <span class="diag-type-meta">${counts}</span>
      <div class="diag-todo-actions">
        <button class="btn btn-secondary btn-sm" data-action="edit">Edit</button>
        <button class="btn btn-danger btn-sm" data-action="delete">Delete</button>
      </div>
    `;

    row.addEventListener('dragstart', onDragStart);
    row.addEventListener('dragover',  onDragOver);
    row.addEventListener('dragenter', onDragEnter);
    row.addEventListener('dragleave', onDragLeave);
    row.addEventListener('drop',      onTypeDrop);
    row.addEventListener('dragend',   onDragEnd);

    list.appendChild(row);
  });
}

// A to-do can belong to several types, so the picker is a checkbox per type.
// `selected` is the list of typeIDs to tick; none ticked = applies to all types.
//
// PARENTS ARE NOT OFFERED. A project is always a leaf type (sql/031), and
// api/project-todos.php matches a template to the project's OWN typeID — so a
// template scoped to 'Mystery' would match nothing at all and read as a to-do
// that mysteriously never appears.
//
// SPECIAL PROJECTS IS THE LAST BOX AND IS NOT A TYPE. It ticks
// Todos.appliesSpecial (sql/037) — "also applies to any project flagged
// special, whatever its type" — so it carries no typeID and is filtered out of
// checkedTypeIDs() by its value rather than by position.
function typeChecksHtml(selected = [], special = false) {
  const pickable = types.filter(t => (t.childCount ?? 0) === 0);

  const boxes = pickable.length === 0
    ? '<span class="diag-type-picker-empty">No types defined yet.</span>'
    : pickable.map(t => `
        <label class="diag-type-check">
          <input type="checkbox" class="checkbox-input" value="${t.typeID}"${selected.some(id => id == t.typeID) ? ' checked' : ''}>
          <span>${escapeHtml(t.typeName)}</span>
        </label>
      `).join('');

  // Offered even when no types are defined — it doesn't depend on any of them.
  return boxes + `
    <label class="diag-type-check diag-type-check-special" title="Applies to any project with Special ticked, whatever its type">
      <input type="checkbox" class="checkbox-input" value="special"${special ? ' checked' : ''}>
      <span>Special projects</span>
    </label>
  `;
}

// The typeIDs ticked inside a container, in the order the types are listed.
// The special box has no typeID, so it is skipped here — see specialChecked().
function checkedTypeIDs(container) {
  return [...container.querySelectorAll('input[type="checkbox"]:checked')]
    .filter(cb => cb.value !== 'special')
    .map(cb => parseInt(cb.value, 10));
}

// Whether the "Special projects" box is ticked inside a container.
function specialChecked(container) {
  return !!container?.querySelector('input[type="checkbox"][value="special"]:checked');
}

// Repaint the add-row checkboxes and the list filter. Both keep what was
// already chosen, so adding a type doesn't reset what you were doing.
function renderTypeChecks() {
  const add    = document.getElementById('newTodoTypes');
  const filter = document.getElementById('todoTypeFilter');

  add.innerHTML = typeChecksHtml(checkedTypeIDs(add), specialChecked(add));

  const filterPrev = filter.value;
  filter.innerHTML = `<option value="">Everything</option>`
                   + `<option value="none">All types (untyped)</option>`
                   + `<option value="special">Special projects</option>`
                   + types.map(t => `<option value="${t.typeID}">${escapeHtml(t.typeName)}</option>`).join('');
  filter.value = filterPrev;
}

async function addType() {
  const input  = document.getElementById('newTypeInput');
  const parent = document.getElementById('newTypeParent');
  const name   = input.value.trim();
  if (!name) return;

  try {
    await apiJson('/api/product-types.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ typeName: name, parentID: parent.value ? parseInt(parent.value, 10) : null }),
    });
    input.value = '';
    parent.value = '';
    showToast('Type added!', 'success');
    await loadTypes();
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
}

async function deleteType(typeID) {
  const type = types.find(t => t.typeID == typeID);
  const warn = type && type.todoCount > 0
    ? `Delete this type? Its ${type.todoCount} to-do template(s) will be deleted too.`
    : 'Delete this type?';
  if (!await askConfirm(warn, { ok: 'Delete', danger: true })) return;

  try {
    await apiJson(`/api/product-types.php?id=${typeID}`, { method: 'DELETE' });
    showToast('Type deleted.', 'success');
    await loadTypes();
    await loadTodos();
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
}

function startTypeEdit(typeID) {
  const type = types.find(t => t.typeID == typeID);
  if (!type) return;

  const row = document.querySelector(`#typeList .diag-todo-row[data-id="${typeID}"]`);
  if (!row) return;

  row.draggable = false;
  row.classList.add('is-editing');

  row.innerHTML = `
    <input type="text" class="form-input diag-edit-input" value="${escapeAttr(type.typeName)}" maxlength="50">
    <select class="form-input diag-edit-parent" aria-label="Parent type">${parentOptionsHtml(type.parentID, type.typeID)}</select>
    <div class="diag-todo-actions">
      <button class="btn btn-primary btn-sm" data-action="save">Save</button>
      <button class="btn btn-secondary btn-sm" data-action="cancel">Cancel</button>
    </div>
  `;

  const inp = row.querySelector('.diag-edit-input');
  inp.focus();
  inp.selectionStart = inp.value.length;

  const parentSel = row.querySelector('.diag-edit-parent');

  inp.addEventListener('keydown', e => {
    if (e.key === 'Enter') saveTypeEdit(typeID, inp.value.trim(), parentSel.value);
    if (e.key === 'Escape') renderTypes();
  });
}

async function saveTypeEdit(typeID, name, parentValue) {
  if (!name) return;

  try {
    await apiJson(`/api/product-types.php?id=${typeID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      // parentID is always sent from the editor, so "No parent" actually clears
      // it. Omitting the key is what means "leave the parent alone" server-side.
      body:    JSON.stringify({ typeName: name, parentID: parentValue ? parseInt(parentValue, 10) : null }),
    });
    showToast('Type updated!', 'success');
    await loadTypes();
    await loadTodos();
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
}

function onTypeDrop(e) {
  if (!applyDrop.call(this, e)) return;
  saveTypeOrder();
}

async function saveTypeOrder() {
  const rows  = document.querySelectorAll('#typeList .diag-todo-row');
  const order = [...rows].map(r => parseInt(r.dataset.id, 10));

  try {
    await apiJson('/api/product-types.php', {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ order }),
    });
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
  await loadTypes();
}

// -- To-do templates ----------------------------------------------------------

async function loadTodos() {
  document.getElementById('todoLoading').style.display = 'flex';
  document.getElementById('todoEmpty').style.display = 'none';

  try {
    todos = await apiJson(`/api/todos.php${todoFilterQuery()}`);
    if (currentFilter() === 'none') todos = untypedOnly(todos);
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
    todos = [];
  }

  renderTodos();
}

// '' = everything, 'none' = only the untyped ones (filtered client-side, since
// the API's typeID filter can't express "IS NULL"), 'special' = the ones scoped
// to special projects, otherwise a typeID.
function currentFilter() {
  return document.getElementById('todoTypeFilter').value;
}

function todoFilterQuery() {
  const f = currentFilter();
  if (f === '' || f === 'none') return '';
  if (f === 'special')          return '?special=1';
  return `?typeID=${encodeURIComponent(f)}`;
}

// "Untyped" now means untyped AND not special-scoped — a special-only template
// has a scope, it just isn't a type.
function untypedOnly(rows) {
  return rows.filter(t => (t.typeIDs || []).length === 0 && !t.appliesSpecial);
}

function renderTodos() {
  const list    = document.getElementById('todoList');
  const loading = document.getElementById('todoLoading');
  const empty   = document.getElementById('todoEmpty');

  loading.style.display = 'none';

  if (todos.length === 0) {
    list.innerHTML = '';
    empty.textContent = currentFilter() === ''
      ? 'No to-do items defined yet. Add one above.'
      : 'No to-do items for this type yet. Add one above.';
    empty.style.display = 'block';
    return;
  }

  empty.style.display = 'none';
  list.innerHTML = '';

  todos.forEach(todo => {
    const row = document.createElement('div');
    row.className = 'diag-todo-row';
    row.dataset.id = todo.todoID;
    row.draggable = true;

    row.innerHTML = `
      <span class="diag-drag-handle" title="Drag to reorder">&#x2630;</span>
      <span class="diag-todo-text">${escapeHtml(todo.todoText)}</span>
      <span class="diag-type-badges">${typeBadgesHtml(todo)}</span>
      <div class="diag-todo-actions">
        <button class="btn btn-secondary btn-sm" data-action="edit">Edit</button>
        <button class="btn btn-danger btn-sm" data-action="delete">Delete</button>
      </div>
    `;

    row.addEventListener('dragstart', onDragStart);
    row.addEventListener('dragover',  onDragOver);
    row.addEventListener('dragenter', onDragEnter);
    row.addEventListener('dragleave', onDragLeave);
    row.addEventListener('drop',      onDrop);
    row.addEventListener('dragend',   onDragEnd);

    list.appendChild(row);
  });
}

// The <option>s for a "Completes when filled" picker: none, then every field in
// TODO_LINK_FIELDS (config/todo-fields.php). A saved key that has since left the
// list is kept as an option, so editing the row can't silently unlink it.
function linkFieldOptionsHtml(selected = null) {
  const fields = window.TODO_LINK_FIELDS || {};
  let html = '<option value="">— Not linked —</option>';
  Object.entries(fields).forEach(([key, f]) => {
    html += `<option value="${escapeAttr(key)}"${key === selected ? ' selected' : ''}>${escapeHtml(f.label)}</option>`;
  });
  if (selected && !fields[selected]) {
    html += `<option value="${escapeAttr(selected)}" selected>${escapeHtml(selected)} (no longer offered)</option>`;
  }
  return html;
}

// One badge per linked type, plus the special-projects scope when it's set. No
// links and not special means it applies everywhere; special with no links
// means special projects and nothing else, so "All types" must not show there.
function typeBadgesHtml(todo) {
  const names  = todo.typeNames || [];
  const badges = names.map(n => `<span class="diag-type-badge">${escapeHtml(n)}</span>`);

  if (todo.appliesSpecial) {
    badges.push('<span class="diag-type-badge diag-type-badge-special">Special projects</span>');
  }
  if (badges.length === 0) badges.push('<span class="diag-type-badge diag-type-badge-all">All types</span>');
  if (todo.linkedField) {
    const label = todo.linkedLabel || todo.linkedField;
    badges.push(`<span class="diag-type-badge diag-type-badge-link" title="Ticks itself once ${escapeAttr(label)} is filled in">🔗 ${escapeHtml(label)}</span>`);
  }
  return badges.join('');
}

function onDragStart(e) {
  dragSrcRow = this;
  this.classList.add('diag-dragging');
  e.dataTransfer.effectAllowed = 'move';
  e.dataTransfer.setData('text/plain', this.dataset.id);
}

function onDragOver(e) {
  e.preventDefault();
  e.dataTransfer.dropEffect = 'move';

  const target = this.closest('.diag-todo-row');
  if (!target || target === dragSrcRow) return;

  const rect = target.getBoundingClientRect();
  const midY = rect.top + rect.height / 2;

  target.classList.remove('diag-drop-above', 'diag-drop-below');
  if (e.clientY < midY) {
    target.classList.add('diag-drop-above');
  } else {
    target.classList.add('diag-drop-below');
  }
}

function onDragEnter(e) {
  e.preventDefault();
}

function onDragLeave() {
  this.classList.remove('diag-drop-above', 'diag-drop-below');
}

// Move the dragged row to where it was dropped. Returns false when the drop was
// a no-op, so the caller knows not to persist an unchanged order. Shared by the
// types list and the to-do list, which reorder identically.
function applyDrop(e) {
  e.preventDefault();
  e.stopPropagation();

  const target = this.closest('.diag-todo-row');
  if (!target || target === dragSrcRow) return false;
  // Both lists use .diag-todo-row, so refuse a drag that crossed between them.
  if (target.parentElement !== dragSrcRow.parentElement) return false;

  target.classList.remove('diag-drop-above', 'diag-drop-below');

  const list = target.parentElement;
  const rect = target.getBoundingClientRect();
  const midY = rect.top + rect.height / 2;

  if (e.clientY < midY) {
    list.insertBefore(dragSrcRow, target);
  } else {
    list.insertBefore(dragSrcRow, target.nextSibling);
  }
  return true;
}

function onDrop(e) {
  if (!applyDrop.call(this, e)) return;
  saveOrder();
}

function onDragEnd() {
  dragSrcRow = null;
  document.querySelectorAll('.diag-todo-row').forEach(row => {
    row.classList.remove('diag-dragging', 'diag-drop-above', 'diag-drop-below');
  });
}

async function saveOrder() {
  const rows  = document.querySelectorAll('#todoList .diag-todo-row');
  const order = [...rows].map(r => parseInt(r.dataset.id, 10));

  try {
    todos = await apiJson(`/api/todos.php${todoFilterQuery()}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ order }),
    });
    if (currentFilter() === 'none') todos = untypedOnly(todos);
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
    await loadTodos();
  }
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str;
  return div.innerHTML;
}

// escapeHtml() is only safe between tags - it leaves quotes alone, which would
// let a type name or to-do containing " break out of a value="..." attribute.
function escapeAttr(str) {
  return escapeHtml(str).replace(/"/g, '&quot;');
}

async function addTodo() {
  const input = document.getElementById('newTodoInput');
  const text  = input.value.trim();
  if (!text) return;

  try {
    await apiJson('/api/todos.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({
        todoText:       text,
        typeIDs:        checkedTypeIDs(document.getElementById('newTodoTypes')),
        appliesSpecial: specialChecked(document.getElementById('newTodoTypes')),
        linkedField:    document.getElementById('newTodoField').value,
      }),
    });
    input.value = '';
    document.getElementById('newTodoField').value = '';
    showToast('To-do added!', 'success');
    await loadTypes();
    await loadTodos();
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
}

async function deleteTodo(todoID) {
  if (!await askConfirm('Delete this to-do? It will be removed from all projects.', { ok: 'Delete', danger: true })) return;

  try {
    await apiJson(`/api/todos.php?id=${todoID}`, { method: 'DELETE' });
    showToast('To-do deleted.', 'success');
    await loadTypes();
    await loadTodos();
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
}

function startEdit(todoID) {
  const todo = todos.find(t => t.todoID == todoID);
  if (!todo) return;

  const row = document.querySelector(`#todoList .diag-todo-row[data-id="${todoID}"]`);
  if (!row) return;

  row.draggable = false;
  row.classList.add('is-editing', 'diag-todo-edit');

  // A stacked panel, not one flex line: the type checkboxes alone outgrow any
  // single row, and squeezed in beside the text they wrapped one per line and
  // left the text input a sliver.
  row.innerHTML = `
    <div class="diag-edit-field">
      <span class="diag-edit-label">To-do</span>
      <input type="text" class="form-input diag-edit-input" value="${escapeAttr(todo.todoText)}" maxlength="250">
    </div>
    <div class="diag-edit-field">
      <span class="diag-edit-label">Applies to</span>
      <div class="diag-type-checks diag-edit-types">${typeChecksHtml(todo.typeIDs || [], todo.appliesSpecial)}</div>
    </div>
    <div class="diag-edit-field">
      <span class="diag-edit-label">Completes when filled</span>
      <select class="form-input diag-link-select diag-edit-link">${linkFieldOptionsHtml(todo.linkedField)}</select>
    </div>
    <div class="diag-todo-actions">
      <button class="btn btn-secondary btn-sm" data-action="cancel">Cancel</button>
      <button class="btn btn-primary btn-sm" data-action="save">Save</button>
    </div>
  `;

  const inp = row.querySelector('.diag-edit-input');
  inp.focus();
  inp.selectionStart = inp.value.length;

  inp.addEventListener('keydown', e => {
    if (e.key === 'Enter') saveEditRow(todoID, row);
    if (e.key === 'Escape') renderTodos();
  });
}

// Everything the inline editor holds, read in one place for both Enter and Save.
function saveEditRow(todoID, row) {
  saveEdit(
    todoID,
    row.querySelector('.diag-edit-input')?.value.trim(),
    checkedTypeIDs(row.querySelector('.diag-edit-types')),
    specialChecked(row.querySelector('.diag-edit-types')),
    row.querySelector('.diag-edit-link')?.value || '',
  );
}

async function saveEdit(todoID, text, typeIDs, appliesSpecial, linkedField) {
  if (!text) return;

  try {
    await apiJson(`/api/todos.php?id=${todoID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({
        todoText:       text,
        typeIDs:        typeIDs || [],
        appliesSpecial: !!appliesSpecial,
        linkedField:    linkedField || '',
      }),
    });
    showToast('To-do updated!', 'success');
    await loadTypes();
    await loadTodos();
  } catch (err) {
    console.error(err);
    showToast(err.message, 'error');
  }
}

// -- Database -----------------------------------------------------------------
// Which sql/ migrations still have a table or column missing, and a button that
// runs them. The server works out the list both times (api/db-migrations.php),
// so the button never sends a file name.

async function loadDbStatus() {
  const loading = document.getElementById('dbLoading');
  loading.style.display = 'flex';
  try {
    renderDbStatus(await apiJson('/api/db-migrations.php'));
  } catch (err) {
    console.error(err);
    renderDbStatus(null, err.message);
  } finally {
    loading.style.display = 'none';
  }
}

function renderDbStatus(status, errorMessage = '') {
  const box = document.getElementById('dbStatus');

  if (!status) {
    box.innerHTML = `<div class="db-status db-status-error">
      <span class="db-status-icon" aria-hidden="true">!</span>
      <span>${escapeHtml(errorMessage || 'Could not check the database.')}</span>
    </div>`;
    return;
  }

  if (status.upToDate) {
    box.innerHTML = `<div class="db-status db-status-ok">
      <span class="db-status-icon" aria-hidden="true">✓</span>
      <span>Database up to date</span>
    </div>`;
    return;
  }

  const items = status.pending.map(m => {
    const parts = [
      ...m.tables.map(t => `<li><span class="db-kind">Table</span> <code>${escapeHtml(t)}</code></li>`),
      ...m.columns.map(c => `<li><span class="db-kind">Column</span> <code>${escapeHtml(c.table)}.${escapeHtml(c.column)}</code></li>`),
    ].join('');
    return `<div class="db-migration">
      <div class="db-migration-file">${escapeHtml(m.file)}</div>
      <ul class="db-missing-list">${parts}</ul>
    </div>`;
  }).join('');

  const failed = errorMessage
    ? `<p class="db-run-error">${escapeHtml(errorMessage)}</p>`
    : '';

  box.innerHTML = `<div class="db-status db-status-warn">
      <span class="db-status-icon" aria-hidden="true">!</span>
      <span>${status.pending.length} migration${status.pending.length === 1 ? '' : 's'} not applied</span>
    </div>
    ${failed}
    <div class="db-migrations">${items}</div>
    <div class="db-actions">
      <button class="btn btn-primary" id="dbUpdateBtn">Update Database</button>
    </div>`;

  document.getElementById('dbUpdateBtn').addEventListener('click', updateDb);
}

async function updateDb() {
  const btn = document.getElementById('dbUpdateBtn');
  btn.disabled = true;
  btn.textContent = 'Updating...';

  // Read the body even on a 500: a failed run still reports how far it got.
  let status;
  try {
    const res = await fetch('/api/db-migrations.php', { method: 'POST' });
    status = await res.json();
  } catch (err) {
    showToast('Could not reach the server - the database may be partly updated.', 'error');
    loadDbStatus();
    return;
  }

  if (status.error) {
    const detail = status.detail ? ` (${status.detail})` : '';
    const where  = status.failed ? ` Statement: ${status.failed.statement}` : '';
    const msg    = `${status.error}${detail}${where}`;
    showToast(status.error, 'error');
    if (status.pending) renderDbStatus(status, msg);
    else renderDbStatus(null, msg);
    return;
  }

  const n = (status.ran || []).length;
  showToast(`Database updated - ran ${n} migration${n === 1 ? '' : 's'}.`, 'success');
  renderDbStatus(status);
}

// -- Password -----------------------------------------------------------------
// The sign-in password (lib/app-password.php), stored only as a hash in the
// AppSettings table. It starts as the default `abc123`, and this panel warns
// until it is changed. Below the form: last sign-in and recent attempts
// (LoginLog, sql/054; lib/login-throttle.php).

let pwMinLength = 10;

const PW_DOORS = { login: 'Sign-in page', oauth: 'Connector approval', change: 'Password change' };

async function loadPasswordStatus() {
  const el = document.getElementById('pwStatus');
  try {
    const s = await apiJson('/api/auth.php?action=status');
    pwMinLength = s.minLength || pwMinLength;
    const where = s.storedIn === 'database' && s.algorithm
      ? `Stored in the database as a ${s.algorithm} hash, never as plain text.`
      : 'The database could not be read just now.';
    const lock = s.maxAttempts
      ? ` After ${s.maxAttempts} wrong tries from one address, sign-in is locked for ${s.lockMinutes} minutes.`
      : '';
    el.innerHTML = (s.isDefault
        ? `<strong class="pw-warning">You are still using the default password. Change it now.</strong> `
        : '')
      + escapeHtml(where + (s.changedAt && !s.isDefault ? ` Last changed ${s.changedAt}.` : '') + lock)
      + ` You will need the current password to change it (at least ${pwMinLength} characters).`;
    renderLoginHistory(s.history);
  } catch (err) {
    el.textContent = err.message;
  }
}

function renderLoginHistory(h) {
  const el = document.getElementById('pwHistory');
  if (!h) {
    el.innerHTML = '<p class="diag-section-desc">Sign-in history starts once the database update '
      + '(<code>sql/054_login_security.sql</code>) has run — see Database below.</p>';
    return;
  }
  const prev = h.previousLogin
    ? `Previous sign-in: <strong>${escapeHtml(h.previousLogin.attemptedAt)}</strong> from ${escapeHtml(h.previousLogin.ip)}.`
    : 'No earlier sign-in on record.';
  const fails = h.failedSincePrevious
    ? ` <strong class="pw-warning">${h.failedSincePrevious} wrong password${h.failedSincePrevious === 1 ? '' : 's'} since then.</strong>`
    : ' No wrong passwords since then.';
  const rows = (h.recent || []).slice(0, 5).map(r => `
    <tr>
      <td>${escapeHtml(r.at)}</td>
      <td class="${r.success ? 'pw-ok' : 'pw-fail'}">${r.success ? 'OK' : 'Wrong password'}</td>
      <td>${escapeHtml(PW_DOORS[r.door] || r.door)}</td>
      <td title="${escapeAttr(r.userAgent || '')}">${escapeHtml(r.ip)}</td>
    </tr>`).join('');
  el.innerHTML = `
    <p class="diag-section-desc">${prev}${fails}</p>
    ${rows ? `<table class="pw-history-table">
      <thead><tr><th>When</th><th>Result</th><th>Where</th><th>Address</th></tr></thead>
      <tbody>${rows}</tbody>
    </table>` : ''}`;
}

async function changePassword(e) {
  e.preventDefault();
  const current = document.getElementById('pwCurrent').value;
  const next    = document.getElementById('pwNew').value;
  const confirm = document.getElementById('pwConfirm').value;

  if (next.trim().length < pwMinLength) {
    showToast(`The new password must be at least ${pwMinLength} characters.`, 'error');
    return;
  }
  if (next !== confirm) {
    showToast('The new passwords do not match.', 'error');
    return;
  }

  const btn = document.getElementById('pwSaveBtn');
  btn.disabled = true;
  try {
    await apiJson('/api/auth.php?action=change', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ currentPassword: current, newPassword: next }),
    });
    document.getElementById('pwForm').reset();
    showToast('Password changed. Use the new one next time you sign in.', 'success');
    loadPasswordStatus();
  } catch (err) {
    showToast(err.message, 'error');
  } finally {
    btn.disabled = false;
  }
}

function showToast(message, type = 'info') {
  const toast = document.getElementById('toast');
  toast.textContent = message;
  toast.className = `toast toast-${type} show`;
  setTimeout(() => toast.classList.remove('show'), 3500);
}

document.addEventListener('DOMContentLoaded', async () => {
  // Independent of the rest, and the rest may fail precisely BECAUSE a
  // migration is missing — so don't let it wait on them.
  loadDbStatus();

  // The password form is wired FIRST, before anything that waits on the
  // server. These two lines used to sit inside updateDb()'s error branch, so
  // they ran only when a database update failed to reach the server: on every
  // ordinary visit the button had no handler, pressing it just reloaded the
  // page, and no password change ever reached api/auth.php.
  document.getElementById('pwForm').addEventListener('submit', changePassword);
  loadPasswordStatus();

  document.getElementById('newTodoField').innerHTML = linkFieldOptionsHtml();

  // Types first: the to-do rows and both pickers are rendered from them.
  await loadTypes();
  await loadTodos();

  document.getElementById('addTypeBtn').addEventListener('click', addType);

  document.getElementById('newTypeInput').addEventListener('keydown', e => {
    if (e.key === 'Enter') addType();
  });

  document.getElementById('typeList').addEventListener('click', e => {
    const btn = e.target.closest('[data-action]');
    if (!btn) return;
    const row    = btn.closest('.diag-todo-row');
    const typeID = row?.dataset.id;
    if (!typeID) return;

    const action = btn.dataset.action;
    if (action === 'edit')   startTypeEdit(typeID);
    if (action === 'delete') deleteType(typeID);
    if (action === 'save')   saveTypeEdit(
      typeID,
      row.querySelector('.diag-edit-input')?.value.trim(),
      row.querySelector('.diag-edit-parent')?.value,
    );
    if (action === 'cancel') renderTypes();
  });

  document.getElementById('todoTypeFilter').addEventListener('change', loadTodos);

  document.getElementById('addTodoBtn').addEventListener('click', addTodo);

  document.getElementById('newTodoInput').addEventListener('keydown', e => {
    if (e.key === 'Enter') addTodo();
  });

  document.getElementById('todoList').addEventListener('click', e => {
    const btn = e.target.closest('[data-action]');
    if (!btn) return;
    const row    = btn.closest('.diag-todo-row');
    const todoID = row?.dataset.id;
    if (!todoID) return;

    const action = btn.dataset.action;
    if (action === 'edit')   startEdit(todoID);
    if (action === 'delete') deleteTodo(todoID);
    if (action === 'save')   saveEditRow(todoID, row);
    if (action === 'cancel') renderTodos();
  });

  document.getElementById('headerBackBtn').addEventListener('click', () => {
    window.location.href = '/';
  });
});
