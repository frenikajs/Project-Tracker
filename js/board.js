// ── Kanban board: drag projects between status columns ──────────────────────
// The drawn columns. 'Icebox' is deliberately absent: it sits before the
// commitment point and is reached from the grid's Icebox view, not the board.
// api/projects.php already filters iced cards out of the list this page fetches,
// so nothing here has to exclude them — see the note in that endpoint.
const COLUMNS = ['Backlog', 'Next', 'In Progress', 'Review', 'Done'];
const WIP_LIMIT = 3;                 // must match api/projects.php WIP_LIMIT
const WIP_COLUMN = 'In Progress';
const AGING_DAYS = 14;               // highlight cards sitting in a column this long

// Canonical swimlanes (must match the form <select> in project-form.php). Any card
// whose lane isn't one of these (including none) falls into the Unassigned band.
const LANES = ['Lane 1 · Puzzles & Games', 'Lane 2 · Growth Bet', 'Lane 3 · Mindful & Shopify', 'Lane 4 · Business Support'];
const UNASSIGNED = 'Unassigned';

let projects = [];                   // all projects, refreshed after each move
const collapsedLanes = new Set();    // lane labels the user has collapsed

// Which swimlane a card belongs to (unknown/empty → Unassigned).
function laneOf(p) {
  return (p.lane && LANES.includes(p.lane)) ? p.lane : UNASSIGNED;
}

function showToast(message, type = 'success') {
  const toast = document.getElementById('toast');
  toast.textContent = message;
  toast.className = `toast toast-${type} show`;
  setTimeout(() => toast.classList.remove('show'), 3500);
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}

// Escape a value for safe use inside a double-quoted HTML attribute (e.g. title).
function escapeAttr(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;').replace(/"/g, '&quot;')
    .replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

// Whole days since the card last changed column (falls back to lastUpdated).
function ageDays(p) {
  const ts = p.statusChangedAt || p.lastUpdated;
  if (!ts) return 0;
  const then = new Date(String(ts).replace(' ', 'T'));
  if (isNaN(then.getTime())) return 0;
  return Math.floor((Date.now() - then.getTime()) / 86400000);
}

async function loadBoard() {
  document.getElementById('boardLoading').style.display = 'flex';
  document.getElementById('board').style.display = 'none';
  try {
    const res = await fetch('/api/projects.php');
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    projects = await res.json();
  } catch (err) {
    showToast('Failed to load board: ' + err.message, 'error');
    projects = [];
  }
  renderBoard();
  document.getElementById('boardLoading').style.display = 'none';
  document.getElementById('board').style.display = 'block';
}

function countIn(status) {
  return projects.filter(p => (p.status || 'Backlog') === status).length;
}

// One column cell (a drop target) holding a lane's cards for a given status.
function makeColumnCell(status, cards) {
  const cell = document.createElement('div');
  cell.className = 'board-cards';
  cell.dataset.status = status;
  for (const p of cards) cell.appendChild(renderCard(p));

  cell.addEventListener('dragover', e => {
    e.preventDefault();
    cell.classList.add('board-cards-over');
  });
  cell.addEventListener('dragleave', () => cell.classList.remove('board-cards-over'));
  cell.addEventListener('drop', e => {
    e.preventDefault();
    cell.classList.remove('board-cards-over');
    const id = e.dataTransfer.getData('text/plain');
    onDrop(Number(id), status);       // status only — the card keeps its lane
  });
  return cell;
}

function renderBoard() {
  const board = document.getElementById('board');
  board.innerHTML = '';

  // ── Sticky column-header row (global counts + WIP badge) ──
  const headRow = document.createElement('div');
  headRow.className = 'board-colhead-row';
  for (const status of COLUMNS) {
    const isWip   = status === WIP_COLUMN;
    const n       = countIn(status);
    const atLimit = isWip && n >= WIP_LIMIT;
    const count   = isWip ? `${n}/${WIP_LIMIT}` : String(n);
    const cell = document.createElement('div');
    cell.className = 'board-colhead' + (atLimit ? ' board-column-full' : '');
    cell.innerHTML =
      `<span class="board-column-title">${escapeHtml(status)}</span>` +
      `<span class="board-column-count">${count}</span>`;
    headRow.appendChild(cell);
  }
  board.appendChild(headRow);

  // ── One band per lane (Unassigned shown only when it holds cards) ──
  const laneCards = {};
  for (const lane of [...LANES, UNASSIGNED]) laneCards[lane] = [];
  for (const p of projects) laneCards[laneOf(p)].push(p);

  const lanesToShow = [...LANES];
  if (laneCards[UNASSIGNED].length) lanesToShow.push(UNASSIGNED);

  for (const lane of lanesToShow) {
    const cards     = laneCards[lane];
    const collapsed = collapsedLanes.has(lane);

    const band = document.createElement('div');
    band.className = 'swimlane' + (collapsed ? ' swimlane-collapsed' : '');

    const header = document.createElement('div');
    header.className = 'swimlane-header';
    header.innerHTML =
      `<span class="swimlane-caret">${collapsed ? '▸' : '▾'}</span>` +
      `<span class="swimlane-title">${escapeHtml(lane)}</span>` +
      `<span class="swimlane-count">${cards.length}</span>`;
    header.addEventListener('click', () => {
      if (collapsedLanes.has(lane)) collapsedLanes.delete(lane);
      else collapsedLanes.add(lane);
      renderBoard();
    });
    band.appendChild(header);

    const body = document.createElement('div');
    body.className = 'swimlane-body';
    for (const status of COLUMNS) {
      const inCell = cards.filter(p => (p.status || 'Backlog') === status);
      body.appendChild(makeColumnCell(status, inCell));
    }
    band.appendChild(body);

    board.appendChild(band);
  }
}

function renderCard(p) {
  const card = document.createElement('div');
  card.className = 'board-card';
  card.draggable = true;
  card.dataset.id = p.projectID;

  const status = p.status || 'Backlog';
  const age    = ageDays(p);
  const aging  = status !== 'Done' && age >= AGING_DAYS;
  if (p.blocked) card.classList.add('board-card-blocked');
  if (aging)     card.classList.add('board-card-aging');

  const badge = p.isIncomplete ? '<span class="board-card-badge" title="Incomplete">!</span>' : '';
  const flag  = p.blocked
    ? `<span class="board-card-flag" title="Blocked${p.blockedReason ? ': ' + escapeAttr(p.blockedReason) : ''}">⚑ Blocked</span>`
    : '';
  const slug  = p.slug ? `<div class="board-card-slug">${escapeHtml(p.slug)}</div>` : '';
  const theme = p.theme ? `<span class="board-card-theme">${escapeHtml(p.theme)}</span>` : '';

  // Readiness pill toward the next gate (Review, or Done once in Review).
  let pill = '';
  if (status !== 'Done') {
    const target  = status === 'Review' ? 'Done' : 'Review';
    const missing = dodMissing(target, p);
    pill = missing.length === 0
      ? `<span class="board-card-pill board-card-pill-ready" title="Meets every ${target} requirement">${target} ✓</span>`
      : `<span class="board-card-pill" title="Missing: ${escapeAttr(missing.join(', '))}">${target}: ${missing.length} left</span>`;
  }
  // Dwell pill: always shown for the active work columns (how long it's been sitting
  // in In Progress / Review), and for any card that has aged past the threshold.
  const showDwell = aging || status === 'In Progress' || status === 'Review';
  const agePill = showDwell
    ? `<span class="board-card-age${aging ? ' board-card-age-stale' : ''}" title="In ${escapeAttr(status)} for ${age} day${age === 1 ? '' : 's'}">${age}d in ${escapeAttr(status)}</span>`
    : '';

  card.innerHTML =
    `<div class="board-card-top">` +
      `<span class="board-card-name">${escapeHtml(p.projectName)}</span>${badge}${flag}` +
    `</div>` +
    slug +
    (pill || agePill ? `<div class="board-card-pills">${pill}${agePill}</div>` : '') +
    `<div class="board-card-meta">${theme}` +
      `<a class="board-card-edit" href="project-form.php?id=${p.projectID}">Edit ✎</a>` +
    `</div>`;

  // Block / Unblock control (doesn't start a drag).
  const meta = card.querySelector('.board-card-meta');
  const blockBtn = document.createElement('button');
  blockBtn.type = 'button';
  blockBtn.className = 'board-card-block';
  blockBtn.textContent = p.blocked ? 'Unblock' : 'Block';
  blockBtn.addEventListener('click', e => { e.stopPropagation(); toggleBlocked(p); });
  meta.insertBefore(blockBtn, meta.querySelector('.board-card-edit'));

  let dragged = false;
  card.addEventListener('dragstart', e => {
    dragged = true;
    e.dataTransfer.setData('text/plain', String(p.projectID));
    e.dataTransfer.effectAllowed = 'move';
    card.classList.add('board-card-dragging');
  });
  card.addEventListener('dragend', () => card.classList.remove('board-card-dragging'));

  // Clicking anywhere on the card opens the edit screen. Ignore clicks that were
  // really a drag, and clicks on the inner controls (Block button / Edit link),
  // which handle their own navigation.
  card.addEventListener('click', e => {
    if (dragged) { dragged = false; return; }
    if (e.target.closest('.board-card-block, .board-card-edit')) return;
    window.location.href = `project-form.php?id=${p.projectID}`;
  });

  return card;
}

// Toggle a card's blocked flag. Blocking prompts for an optional reason. Status
// is left unchanged, so this never trips the blocked-forward / DoD gates.
async function toggleBlocked(p) {
  const willBlock = !p.blocked;
  let reason = p.blockedReason ?? null;

  if (willBlock) {
    const entered = prompt('Reason this card is blocked (optional):', p.blockedReason || '');
    if (entered === null) return;                 // cancelled
    reason = entered.trim() || null;
  }

  try {
    const res = await fetch(`/api/projects.php?id=${p.projectID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({
        projectName:   p.projectName,
        slug:          p.slug ?? null,
        landingPage:   p.landingPage ?? null,
        status:        p.status,
        releaseDate:   p.releaseDate ?? null,
        price:         p.price ?? null,
        blocked:       willBlock,
        blockedReason: willBlock ? reason : null,
      }),
    });

    if (!res.ok) {
      const d = await res.json().catch(() => ({}));
      showToast(d.error || `Failed (HTTP ${res.status})`, 'error');
      return;
    }

    Object.assign(p, await res.json());
    renderBoard();
    showToast(willBlock ? `Blocked “${p.projectName}”.` : `Unblocked “${p.projectName}”.`, 'success');
  } catch (err) {
    showToast('Update failed: ' + err.message, 'error');
  }
}

async function onDrop(id, newStatus) {
  const project = projects.find(p => p.projectID === id);
  if (!project) return;
  const current = project.status || 'Backlog';
  if (current === newStatus) return;

  // Client-side WIP guard so the user gets instant feedback (server also enforces).
  if (newStatus === WIP_COLUMN && countIn(WIP_COLUMN) >= WIP_LIMIT) {
    showToast(`In Progress is full — max ${WIP_LIMIT} projects. Move one out first.`, 'error');
    return;
  }

  // Blocked cards can't move forward (server also enforces).
  if (project.blocked && kanbanOrder(newStatus) > kanbanOrder(current)) {
    showToast(`“${project.projectName}” is blocked${project.blockedReason ? ': ' + project.blockedReason : ''}. Unblock to advance.`, 'error');
    return;
  }

  // Definition of Done gate (server also enforces).
  if (newStatus === 'Review' || newStatus === 'Done') {
    const missing = dodMissing(newStatus, project);
    if (missing.length) {
      showToast(`Can't move “${project.projectName}” to ${newStatus} — missing: ${missing.join(', ')}.`, 'error');
      return;
    }
  }

  // Optimistic move, then persist.
  const prevStatus = project.status;
  project.status = newStatus;
  renderBoard();

  try {
    const res = await fetch(`/api/projects.php?id=${id}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({
        projectName:   project.projectName,
        slug:          project.slug ?? null,
        landingPage:   project.landingPage ?? null,
        status:        newStatus,
        releaseDate:   project.releaseDate ?? null,
        price:         project.price ?? null,
        blocked:       project.blocked ? true : false,
        blockedReason: project.blockedReason ?? null,
      }),
    });

    if (!res.ok) {
      const d = await res.json().catch(() => ({}));
      project.status = prevStatus;                 // revert
      renderBoard();
      showToast(d.error || `Move failed (HTTP ${res.status})`, 'error');
      return;
    }

    const updated = await res.json();
    Object.assign(project, updated);               // keep lastUpdated etc. fresh
    renderBoard();
    showToast(`Moved “${project.projectName}” to ${newStatus}.`, 'success');
  } catch (err) {
    project.status = prevStatus;
    renderBoard();
    showToast('Move failed: ' + err.message, 'error');
  }
}

document.addEventListener('DOMContentLoaded', () => {
  loadBoard();
  // js/dod.js fetches the registry's type -> Definition-of-Done profile map;
  // repaint the readiness pills when it lands (only if the board has drawn).
  window.addEventListener('dodprofiles', () => { if (Array.isArray(projects) && projects.length) renderBoard(); });
  document.getElementById('logoutBtn').addEventListener('click', async () => {
    await fetch('/api/auth.php?action=logout', { method: 'POST' });
    window.location.href = '/login.html';
  });
});
