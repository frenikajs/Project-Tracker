// ============================================================================
// js/ideas.js — the Idea Board (ideas.php). Cards sit in stage columns and are
// dragged between them, or moved with the Stage select in the idea's dialog
// (the way on a phone, where drag and drop doesn't work). Used ideas are listed
// under the board. Data and rules: api/ideas.php and lib/ideas.php; creating
// the project: js/create-project.js, shared with Registry > Planning.
// ============================================================================

const API = '/api/ideas.php';
const $ = id => document.getElementById(id);

let ideas = [];
let lists = null;        // categories, stages, types, channels, platforms, seasons
let editing = null;      // the idea in the dialog, or null for a new one
let slugTouched = false;

function showToast(message, type = 'success') {
  const toast = $('toast');
  toast.textContent = message;
  toast.className = `toast toast-${type} show`;
  setTimeout(() => toast.classList.remove('show'), 4500);
}

function escapeHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

async function api(method, query = '', body) {
  let res;
  try {
    res = await fetch(API + query, body === undefined ? { method }
      : { method, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  } catch (err) {
    throw new Error('Network error - could not reach the server.');
  }
  const text = await res.text();
  let data;
  try { data = JSON.parse(text); } catch (err) {
    throw new Error([502, 503, 504, 508].includes(res.status)
      ? `The server is busy (HTTP ${res.status}), so a change may not have been saved. Reload to check.`
      : `api/ideas.php gave an unreadable answer (HTTP ${res.status}).`);
  }
  if (!res.ok) throw new Error((data.error || `HTTP ${res.status}`) + (data.detail ? ` (${data.detail})` : ''));
  return data;
}

// Put the server's copy of one idea into the list and repaint.
function keep(idea) {
  const i = ideas.findIndex(x => x.ideaID === idea.ideaID);
  if (i >= 0) ideas[i] = idea; else ideas.unshift(idea);
  render();
}

function shortDate(ts) {
  const d = new Date(String(ts || '').replace(' ', 'T'));
  return isNaN(d) ? '' : d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
}

// ── Board ─────────────────────────────────────────────────────────────────────

function visible() {
  const q = $('ideaSearch').value.trim().toLowerCase();
  const cat = $('ideaCategoryFilter').value;
  return ideas.filter(i => (!cat || i.category === cat)
    && (!q || [i.title, i.notes, i.productType, i.productLine, i.seasonLabel, i.projectName].some(v => String(v || '').toLowerCase().includes(q))));
}

function render() {
  const shown = visible();
  const filtering = shown.length !== ideas.length;
  const board = $('ideaBoard');
  board.innerHTML = '';
  for (const [stage, label] of Object.entries(lists.stages)) {
    const cards = shown.filter(i => i.stage === stage);
    const col = document.createElement('section');
    col.className = 'idea-column';
    col.innerHTML = `<h2 class="board-colhead"><span class="board-column-title">${escapeHtml(label)}</span>`
      + `<span class="board-column-count">${cards.length}</span></h2>`;
    const drop = document.createElement('div');
    drop.className = 'board-cards';
    cards.forEach(i => drop.appendChild(renderCard(i)));
    if (!cards.length) drop.insertAdjacentHTML('beforeend', `<p class="idea-empty">${filtering ? 'No matches' : 'No ideas here'}</p>`);
    drop.addEventListener('dragover', e => { e.preventDefault(); drop.classList.add('board-cards-over'); });
    drop.addEventListener('dragleave', () => drop.classList.remove('board-cards-over'));
    drop.addEventListener('drop', e => {
      e.preventDefault();
      drop.classList.remove('board-cards-over');
      moveIdea(Number(e.dataTransfer.getData('text/plain')), stage);
    });
    col.appendChild(drop);
    board.appendChild(col);
  }

  const used = shown.filter(i => i.stage === 'used');
  $('ideaUsed').hidden = !used.length;
  $('ideaUsedSummary').textContent = `Used ideas (${used.length})`;
  $('ideaUsedList').innerHTML = used.map(i => `<li class="idea-used-row">
      <button type="button" class="idea-title" data-open="${i.ideaID}">${escapeHtml(i.title)}</button>
      <span class="board-card-pill">${escapeHtml(i.categoryLabel)}</span>
      <span class="idea-used-project">${i.projectID
        ? `<a href="project-form.php?id=${i.projectID}">${escapeHtml(i.projectName)}</a> · ${escapeHtml(i.projectStatus || 'Backlog')}`
        : 'No project'}</span>
      <span class="idea-date">${escapeHtml(shortDate(i.usedAt))}</span>
    </li>`).join('');
}

function renderCard(i) {
  const card = document.createElement('article');
  card.className = 'board-card';
  card.draggable = true;
  // The card itself is the control: a <button> inside it can't start a drag in
  // every browser, and the title is where people grab.
  card.tabIndex = 0;
  card.setAttribute('role', 'button');
  const pills = [i.productType, i.productLine, i.seasonLabel].filter(Boolean)
    .map(t => `<span class="board-card-pill">${escapeHtml(t)}</span>`).join('');
  card.innerHTML =
    `<div class="idea-title">${escapeHtml(i.title)}</div>`
    + (i.notes ? `<p class="idea-notes">${escapeHtml(i.notes)}</p>` : '')
    + (pills ? `<div class="board-card-pills">${pills}</div>` : '')
    + `<div class="board-card-meta"><span class="idea-category idea-category-${escapeHtml(i.category)}">${escapeHtml(i.categoryLabel)}</span>`
    + `<span class="idea-date">${i.addedBy === 'AI' ? 'Claude · ' : ''}${escapeHtml(shortDate(i.createdAt))}</span></div>`;
  card.addEventListener('dragstart', e => {
    e.dataTransfer.setData('text/plain', String(i.ideaID));
    e.dataTransfer.effectAllowed = 'move';
    card.classList.add('board-card-dragging');
  });
  card.addEventListener('dragend', () => card.classList.remove('board-card-dragging'));
  card.addEventListener('click', () => openIdea(i));
  card.addEventListener('keydown', e => {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openIdea(i); }
  });
  return card;
}

async function moveIdea(id, stage) {
  const idea = ideas.find(i => i.ideaID === id);
  if (!idea || idea.stage === stage) return;
  const before = idea.stage;
  idea.stage = stage;
  render();
  try {
    keep((await api('PUT', `?id=${id}`, { stage })).idea);
  } catch (err) {
    idea.stage = before;
    render();
    showToast(err.message, 'error');
  }
}

// ── The idea dialog ───────────────────────────────────────────────────────────

function options(pairs, blank) {
  return (blank ? `<option value="">${escapeHtml(blank)}</option>` : '')
    + pairs.map(([v, l]) => `<option value="${escapeHtml(v)}">${escapeHtml(l)}</option>`).join('');
}

// Show a saved value the list no longer offers, so opening and saving an idea
// never drops it.
function setSelect(el, value, label) {
  const v = value == null ? '' : String(value);
  if (v && ![...el.options].some(o => o.value === v)) el.add(new Option(label || v, v));
  el.value = v;
}

function showProductFields() { $('ideaProductFields').hidden = $('ideaCategory').value !== 'product'; }

function fillLists() {
  const types = lists.types.map(t => [t.typeName, t.typeName]);
  const channels = lists.channels.map(c => [c.channelID, c.name]);
  $('ideaCategory').innerHTML = options(Object.entries(lists.categories));
  $('ideaStage').innerHTML = options(Object.entries(lists.stages));
  $('ideaType').innerHTML = options(types, '— Not decided —');
  $('ideaChannel').innerHTML = options(channels, '— Not decided —');
  $('ideaSeason').innerHTML = options(Object.entries(lists.seasons), '— Not decided —');
  $('npType').innerHTML = options(types, '— Pick a type —');
  $('npChannel').innerHTML = options(channels, '— None —');
}

function openIdea(i) {
  editing = i;
  const used = i?.stage === 'used';
  fillLists();
  $('ideaModalTitle').textContent = i ? 'Edit Idea' : 'New Idea';
  $('ideaTitle').value = i?.title || '';
  $('ideaNotes').value = i?.notes || '';
  $('ideaCategory').value = i?.category || $('ideaCategoryFilter').value || 'product';
  $('ideaStage').value = used ? 'ready' : (i?.stage || 'new');
  $('ideaStageGroup').hidden = used;
  setSelect($('ideaType'), i?.productType);
  setSelect($('ideaChannel'), i?.channelID, i?.productLine);
  setSelect($('ideaSeason'), i?.season, i?.seasonLabel);
  showProductFields();
  $('ideaDelete').hidden = !i;
  $('ideaActions').hidden = !i;
  $('ideaActions').innerHTML = !i ? '' : used
    ? (i.projectID ? `<a class="btn btn-secondary btn-sm" href="project-form.php?id=${i.projectID}">Open Project</a>` : '')
      + '<button type="button" class="btn btn-secondary btn-sm" data-act="reopen">Put Back on the Board</button>'
    : '<button type="button" class="btn btn-secondary btn-sm" data-act="project">Create Project</button>'
      + '<button type="button" class="btn btn-secondary btn-sm" data-act="use">Mark as Used</button>';
  openModal('ideaModal', 'ideaTitle');
}

function formValues() {
  const v = { title: $('ideaTitle').value, notes: $('ideaNotes').value, category: $('ideaCategory').value };
  if (editing?.stage !== 'used') v.stage = $('ideaStage').value;
  if (v.category === 'product') {
    v.productType = $('ideaType').value;
    v.channelID = $('ideaChannel').value;
    v.season = $('ideaSeason').value;
  }
  return v;
}

async function saveIdea() {
  const r = editing ? await api('PUT', `?id=${editing.ideaID}`, formValues()) : await api('POST', '', formValues());
  editing = r.idea;
  keep(r.idea);
  return r.idea;
}

// Create Project and Mark as Used act on what is on screen, so they save first.
async function ideaAction(act) {
  if (act === 'reopen') {
    keep((await api('POST', `?id=${editing.ideaID}&action=reopen`, {})).idea);
    closeModals();
    showToast('Back on the board, in Ready.');
    return;
  }
  const idea = await saveIdea();
  if (act === 'use') {
    keep((await api('POST', `?id=${idea.ideaID}&action=use`, {})).idea);
    closeModals();
    showToast(`“${idea.title}” is marked as used.`);
    return;
  }
  openProjectForm(idea);
}

async function deleteIdea() {
  const idea = editing;
  if (!await askConfirm(`Delete “${idea.title}”? This cannot be undone.`
    + (idea.projectID ? ' Its project is kept.' : ''), { title: 'Delete idea', ok: 'Delete', danger: true })) return;
  await api('DELETE', `?id=${idea.ideaID}`);
  ideas = ideas.filter(i => i.ideaID !== idea.ideaID);
  render();
  closeModals();
  showToast('Idea deleted.');
}

// ── Create Project ────────────────────────────────────────────────────────────

const typeRow = name => lists.types.find(t => t.typeName === name) || null;

function projectTypeChanged() {
  const type = $('npType').value;
  const kind = typeRow(type)?.kind;
  if (!slugTouched) $('npSlug').value = trackerSlug($('npName').value, type);
  $('npSlug').maxLength = trackerSlugMax(type);
  $('npSlugHint').textContent = `Lowercase words and hyphens, up to ${trackerSlugMax(type)} characters.`;
  $('npPatreonGroup').hidden = kind === 'escape_room' || kind === 'puzzle_book';
  $('npAccessGroup').hidden = kind !== 'escape_room';
}

function openProjectForm(idea) {
  closeModals();
  editing = idea;
  slugTouched = false;
  ['npDate', 'npPatreon', 'npAccess'].forEach(id => { $(id).value = ''; });
  $('npName').value = idea.title;
  setSelect($('npType'), idea.productType);
  setSelect($('npChannel'), idea.channelID ?? typeRow(idea.productType)?.defaultChannelID, idea.productLine);
  projectTypeChanged();
  openModal('projectModal', 'npName');
}

async function createProject() {
  const id = editing.ideaID;
  // Another tab may have used it already; a second project would be a duplicate.
  const fresh = (await api('GET', `?id=${id}`)).idea;
  if (fresh.stage === 'used') { keep(fresh); throw new Error('This idea has already been used. Nothing was created.'); }
  const { project, problems } = await createTrackerProject({
    projectName: $('npName').value.trim(), slug: $('npSlug').value.trim(), productType: $('npType').value,
    channelID: $('npChannel').value, season: fresh.season, notes: fresh.notes, releaseDate: $('npDate').value,
    patreonDate: $('npPatreon').value, accessLiveDate: $('npAccess').value,
  }, {
    kindOf: t => typeRow(t)?.kind,
    defaultsOf: t => typeRow(t)?.defaultPlatforms || [],
    platforms: lists.platforms,
    dateRequired: false,
    link: { label: 'linking it to the idea', run: async pid => keep((await api('POST', `?id=${id}&action=use`, { projectID: pid })).idea) },
  });
  closeModals();
  if (problems.length) showToast(`Created ${project.projectName}, but ${problems.join(' and ')} failed. Open the project to finish.`, 'warning');
  else showToast(`Created ${project.projectName} in Backlog.`);
}

// ── Dialogs and start-up ──────────────────────────────────────────────────────

let returnFocus = null;

function openModal(id, focusId) {
  returnFocus = document.activeElement;
  $(id).style.display = 'flex';
  $(focusId).focus();
}
function closeModals() {
  ['ideaModal', 'projectModal'].forEach(id => { $(id).style.display = 'none'; });
  if (returnFocus?.isConnected) returnFocus.focus();
  returnFocus = null;
}

// Run one save with its dialog's buttons off; a refusal keeps the dialog open.
async function busy(modalId, fn) {
  const buttons = [...$(modalId).querySelectorAll('button')].filter(b => !b.disabled);
  buttons.forEach(b => { b.disabled = true; });
  try { await fn(); } catch (err) { showToast(err.message, 'error'); } finally { buttons.forEach(b => { b.disabled = false; }); }
}

async function load() {
  try {
    const data = await api('GET');
    ideas = data.ideas;
    lists = data.lists;
    $('ideaCategoryFilter').innerHTML = options(Object.entries(lists.categories), 'All categories');
    render();
    $('ideaBoard').hidden = false;
    $('newIdeaBtn').disabled = false;
  } catch (err) {
    $('ideasError').textContent = err.message;
    $('ideasError').hidden = false;
  }
  $('ideasLoading').style.display = 'none';
}

document.addEventListener('DOMContentLoaded', () => {
  load();
  $('newIdeaBtn').addEventListener('click', () => openIdea(null));
  $('ideaSearch').addEventListener('input', () => { if (lists) render(); });
  $('ideaCategoryFilter').addEventListener('change', () => { if (lists) render(); });
  $('ideaUsedList').addEventListener('click', e => {
    const b = e.target.closest('[data-open]');
    if (b) openIdea(ideas.find(i => i.ideaID === Number(b.dataset.open)));
  });

  $('ideaCategory').addEventListener('change', showProductFields);
  // A type brings its usual product line along, only while none is picked.
  $('ideaType').addEventListener('change', () => {
    const ch = typeRow($('ideaType').value)?.defaultChannelID;
    if (ch && !$('ideaChannel').value) $('ideaChannel').value = String(ch);
  });
  $('ideaForm').addEventListener('submit', e => {
    e.preventDefault();
    busy('ideaModal', async () => { const isNew = !editing; await saveIdea(); closeModals(); showToast(isNew ? 'Idea added.' : 'Idea saved.'); });
  });
  $('ideaActions').addEventListener('click', e => {
    const act = e.target.closest('[data-act]')?.dataset.act;
    if (act) busy('ideaModal', () => ideaAction(act));
  });
  $('ideaDelete').addEventListener('click', () => busy('ideaModal', deleteIdea));

  $('npName').addEventListener('input', projectTypeChanged);
  $('npSlug').addEventListener('input', () => { slugTouched = true; });
  $('npType').addEventListener('change', () => {
    const ch = typeRow($('npType').value)?.defaultChannelID;
    if (ch && !$('npChannel').value) $('npChannel').value = String(ch);
    projectTypeChanged();
  });
  $('projectFromIdeaForm').addEventListener('submit', e => { e.preventDefault(); busy('projectModal', createProject); });

  document.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', closeModals));
  // Typed text is easy to lose, so a click outside the dialog does not close it.
  document.addEventListener('keydown', e => {
    const asking = $('askConfirmModal');
    if (e.key === 'Escape' && !(asking && asking.style.display !== 'none')) closeModals();
  });

  $('logoutBtn').addEventListener('click', async () => {
    await fetch('/api/auth.php?action=logout', { method: 'POST' });
    window.location.href = '/login.html';
  });
});
