let currentProject = null;
let currentDetails = null;
let archivedView   = false;   // true when viewing index.php?archived=1
let iceboxView     = false;   // true when viewing index.php?icebox=1

function formatDate(dateStr) {
  if (!dateStr) return '—';
  const date = new Date(dateStr);
  if (isNaN(date.getTime())) return dateStr;
  return new Intl.DateTimeFormat('en-US', {
    year: 'numeric', month: 'short', day: 'numeric',
    hour: '2-digit', minute: '2-digit', hour12: true,
    timeZone: 'America/Chicago',
  }).format(date);
}

// Format a bare YYYY-MM-DD date without timezone conversion (avoids off-by-one)
function formatDateOnly(dateStr) {
  if (!dateStr) return '—';
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(dateStr);
  if (!m) return dateStr;
  const date = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  return new Intl.DateTimeFormat('en-US', {
    year: 'numeric', month: 'short', day: 'numeric',
  }).format(date);
}

// Format a numeric price as "$12.00"; returns '—' when unset
function formatPrice(value) {
  if (value === null || value === undefined || value === '') return '—';
  const n = Number(value);
  if (isNaN(n)) return String(value);
  return '$' + n.toFixed(2);
}

// Keyed on the CURRENT type name. 'Online Sequence' was renamed to 'Online
// Mystery' by sql/031; a record still holding the old name is resolved through
// canonicalProductType() (js/dod.js) before it reaches this map.
const PRODUCT_LABELS = {
  'Online Mystery':      { accessCode: 'Access Code', sequenceLink: 'Sequence Link' },
  'Printable Mystery':   { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Interactive Mystery': { accessCode: 'Access Code', sequenceLink: 'Sequence Link' },
  'Combo Mystery':       { accessCode: 'Access Code', sequenceLink: 'Sequence Link' },
  'Online Escape Room':  { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Printable Escape Room': { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Online Scavenger Hunt': { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Printable Scavenger Hunt': { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Puzzle Book':         { accessCode: 'Access Code', sequenceLink: 'Link' },
  'Online Puzzle':      { accessCode: 'Puzzle Code', sequenceLink: 'Puzzle URL' },
  'Elimination Puzzle': { accessCode: 'Puzzle Code', sequenceLink: 'Puzzle URL' },
  'Combo Puzzle':       { accessCode: 'Puzzle Code', sequenceLink: 'Puzzle URL' },
  'Other':              { accessCode: 'Access Code', sequenceLink: 'Link' },
};

// The types mirrored into the Puzzles DB on import — must match PUZZLE_TYPES in
// config/dod.php, which api/puzzle-sync.php uses for the authoritative check.
const PUZZLE_PRODUCT_TYPES = ['Elimination Puzzle', 'Online Puzzle', 'Combo Puzzle'];

// The types played on the Puzzle Desk — must match DESK_TYPES in config/dod.php.
// An import seeds such a project's Vault row like any puzzle's, but its playable
// case is authored in the Desk admin, so the import says so (see syncPuzzle()).
const DESK_PRODUCT_TYPES = ['Online Puzzle', 'Combo Puzzle'];
// A Combo Puzzle is on the Desk AND in the Vault (two codes: accessCode for the
// Vault puzzle, deskCode for the Desk case). Mirrors COMBO_PUZZLE_TYPES in config/dod.php.
const COMBO_PRODUCT_TYPES = ['Combo Puzzle'];

// Type renames, and the fallback when a record names no type. 'Online Sequence'
// became 'Online Mystery' in sql/031 and every skill-generated Project Data.json
// still says the old name, so an import maps it rather than landing on a type
// that matches nothing.
//
// DUPLICATED from config/dod.php (and from js/dod.js, which this page does not
// load) — the same arrangement PUZZLE_PRODUCT_TYPES above already follows, and
// for the same reason: index.php pulls in main.js alone. Change all three.
const DEFAULT_PRODUCT_TYPE = 'Online Mystery';

const PRODUCT_TYPE_ALIASES = {
  'online sequence': 'Online Mystery',
  'escape room': 'Online Escape Room',   // a parent type since Dec 2026
  'book': 'Puzzle Book',                 // likewise
  'scavenger hunt': 'Printable Scavenger Hunt',   // likewise
};

function canonicalProductType(type) {
  const t = String(type ?? '').trim();
  if (t === '') return DEFAULT_PRODUCT_TYPE;
  return PRODUCT_TYPE_ALIASES[t.toLowerCase()] ?? t;
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str;
  return div.innerHTML;
}

// Render a value as a clickable link if it looks like a URL, otherwise plain text
function formatLink(value) {
  if (!value) return '—';
  if (/^https?:\/\//i.test(value)) {
    return `<a href="${escapeHtml(value)}" target="_blank" rel="noopener noreferrer">${escapeHtml(value)}</a>`;
  }
  return escapeHtml(value);
}

// Always render a value as a hyperlink (prepends https:// if no protocol given)
function formatAsLink(value) {
  if (!value) return '—';
  const href = /^https?:\/\//i.test(value) ? value : `https://${value}`;
  return `<a href="${escapeHtml(href)}" target="_blank" rel="noopener noreferrer">${escapeHtml(value)}</a>`;
}

function showLoading() {
  document.getElementById('loadingState').style.display = 'flex';
  document.getElementById('emptyState').style.display = 'none';
  document.getElementById('projectsTable').style.display = 'none';
  document.getElementById('resultsCount').textContent = '';
}

function showEmpty() {
  document.getElementById('loadingState').style.display = 'none';
  document.getElementById('emptyState').style.display = 'flex';
  document.getElementById('projectsTable').style.display = 'none';
}

function showTable() {
  document.getElementById('loadingState').style.display = 'none';
  document.getElementById('emptyState').style.display = 'none';
  document.getElementById('projectsTable').style.display = 'table';
}

async function loadThemeFilter() {
  try {
    const res    = await fetch('/api/themes.php');
    const themes = res.ok ? await res.json() : [];
    const sel    = document.getElementById('themeFilter');
    sel.innerHTML = '<option value="">All Themes</option>';
    themes.forEach(name => {
      const el       = document.createElement('option');
      el.value       = name;
      el.textContent = name;
      sel.appendChild(el);
    });
  } catch (err) {
    console.error('Failed to load theme filter', err);
  }
}

// The list request in flight, so a newer search can cancel it. Each one holds a
// PHP process on the shared host until it finishes; a stale one is pure waste.
let projectsRequest = null;

async function loadProjects(searchTerm = '', optionFilter = '') {
  if (projectsRequest) projectsRequest.abort();
  const request = projectsRequest = new AbortController();
  showLoading();
  try {
    const params = new URLSearchParams();
    if (searchTerm)   params.set('search', searchTerm);
    if (optionFilter) params.set('option', optionFilter);
    if (archivedView) params.set('archived', '1');
    if (iceboxView)   params.set('icebox', '1');
    const qs  = params.toString();
    const url = '/api/projects.php' + (qs ? `?${qs}` : '');
    const res = await fetch(url, { signal: request.signal });
    if (!res.ok) throw new Error('Failed to fetch');
    const projects = await res.json();
    if (request !== projectsRequest) return;   // a newer search already replaced it
    renderProjects(projects);
  } catch (err) {
    if (err.name === 'AbortError') return;
    console.error(err);
    showToast('Failed to load projects. Please try again.', 'error');
    showEmpty();
  }
}

// The rows exactly as the server sent them, and how the table is currently
// sorted. Sorting is CLIENT-SIDE: the grid already holds the whole result set
// (the search and the theme filter are what narrow it), so re-ordering is a
// re-render rather than a round trip, and `null` means "the server's own order"
// — which a third click on a header returns to.
let loadedProjects = [];
let sortState      = null;   // { key, type, dir: 'asc' | 'desc' }

// Compare two rows on the active sort. EMPTY VALUES ALWAYS SINK, in both
// directions: a project with no release date has not been scheduled, and
// sorting by release date to find what is coming next must not open with a
// screenful of blanks.
function compareProjects(a, b, { key, type, dir }) {
  const av = a[key];
  const bv = b[key];
  const aEmpty = av === null || av === undefined || String(av).trim() === '';
  const bEmpty = bv === null || bv === undefined || String(bv).trim() === '';
  if (aEmpty && bEmpty) return 0;
  if (aEmpty) return 1;
  if (bEmpty) return -1;

  let cmp;
  if (type === 'date') {
    // The API hands back 'YYYY-MM-DD' and 'YYYY-MM-DD HH:MM:SS', both of which
    // sort correctly as plain strings — no Date parsing, no timezone to get
    // wrong, and the two formats still order against each other.
    cmp = String(av).localeCompare(String(bv));
  } else {
    cmp = String(av).localeCompare(String(bv), undefined, { sensitivity: 'base' });
  }
  return dir === 'desc' ? -cmp : cmp;
}

// Click a header: ascending, then descending, then back to the server's order.
// The third state matters — without it there is no way to undo a sort short of
// reloading the page.
function onSortHeaderClick(th) {
  const key  = th.dataset.sort;
  const type = th.dataset.sortType || 'text';
  if (!key) return;

  if (!sortState || sortState.key !== key)      sortState = { key, type, dir: 'asc' };
  else if (sortState.dir === 'asc')             sortState = { key, type, dir: 'desc' };
  else                                          sortState = null;

  renderProjects(loadedProjects);
}

// Paint the arrow and the accessible state onto the headers.
function renderSortHeaders() {
  document.querySelectorAll('#projectsTable th[data-sort]').forEach(th => {
    const active = sortState && sortState.key === th.dataset.sort;
    th.classList.toggle('is-sorted', !!active);
    th.dataset.sortDir = active ? sortState.dir : '';
    th.setAttribute('aria-sort', active ? (sortState.dir === 'asc' ? 'ascending' : 'descending') : 'none');
  });
}

// The Next Release cell: the soonest release still to come on any store the
// project is sold on (api/projects.php addNextReleases()), labelled with that
// store. When every date has passed it shows the last one, muted, as
// "Released". The tooltip lists every release date the project has.
function nextReleaseHtml(p) {
  if (!p.nextReleaseDate) return '—';
  const all = (p.releaseDates || [])
    .map(x => `${x.platform}: ${formatDateOnly(x.date)}`).join('\n');
  const label = p.nextReleasePast ? `Released · ${p.nextReleasePlatform}` : p.nextReleasePlatform;
  return `<span class="next-release${p.nextReleasePast ? ' is-past' : ''}" title="${escapeHtml(all)}">` +
    `${formatDateOnly(p.nextReleaseDate)}` +
    `<span class="next-release-platform">${escapeHtml(label)}</span></span>`;
}

function renderProjects(projects) {
  const tbody   = document.getElementById('projectsTableBody');
  const countEl = document.getElementById('resultsCount');

  // Sort key for Next Release: upcoming dates first (soonest at the top when
  // ascending), then the ones already released.
  projects.forEach(p => {
    p.nextReleaseSort = p.nextReleaseDate ? (p.nextReleasePast ? '1' : '0') + p.nextReleaseDate : null;
  });

  loadedProjects = projects;
  renderSortHeaders();

  // Sorted on a COPY, so `loadedProjects` keeps the server's order and the
  // third click on a header can actually get back to it.
  if (sortState) {
    projects = projects.slice().sort((a, b) => compareProjects(a, b, sortState));
  }

  countEl.textContent = `${projects.length} result${projects.length !== 1 ? 's' : ''}`;

  if (projects.length === 0) {
    showEmpty();
    return;
  }

  tbody.innerHTML = '';
  projects.forEach(p => {
    const tr = document.createElement('tr');
    tr.className = 'project-row';
    tr.innerHTML = `
      <td class="td-name" data-label="Project">
        ${escapeHtml(p.projectName)}
        ${p.isIncomplete ? '<span class="incomplete-badge" title="Some details are missing">!</span>' : ''}
      </td>
      <td data-label="Status">${escapeHtml(p.status ?? '—')}</td>
      <td data-label="Theme">${escapeHtml(p.theme ?? '—')}</td>
      <td data-label="Next Release">${nextReleaseHtml(p)}</td>
      <td data-label="Updated">${formatDate(p.lastUpdated)}</td>
    `;
    tr.addEventListener('click', () => openModal(p));
    tbody.appendChild(tr);
  });

  showTable();
}

function openModal(project) {
  currentProject = project;
  currentDetails = null;
  document.getElementById('projectModal').style.display = 'flex';
  showSummaryView();
}

function showActionView() {
  document.getElementById('actionView').style.display = 'block';
  document.getElementById('summaryView').style.display = 'none';
  document.getElementById('modalBackBtn').style.display = 'none';
  document.getElementById('modalTitle').textContent = currentProject?.projectName ?? '';
}

async function showSummaryView() {
  if (!currentProject) return;

  document.getElementById('actionView').style.display = 'none';
  document.getElementById('summaryView').style.display = 'block';
  document.getElementById('modalBackBtn').style.display = 'inline-flex';
  document.getElementById('modalTitle').textContent = 'Project Summary';

  NeedsYou.load(document.getElementById('summaryNeedsYou'), currentProject.projectID);

  // Populate project fields immediately
  document.getElementById('summaryName').textContent    = currentProject.projectName;

  // Slug and Description are only shown when set
  const slugRow = document.getElementById('summarySlugRow');
  if (currentProject.slug) {
    document.getElementById('summarySlug').textContent = currentProject.slug;
    slugRow.style.display = '';
  } else {
    slugRow.style.display = 'none';
  }
  // Landing Page is only shown when set, rendered as a clickable link. Painted
  // from the project row now and again once Details land, since whether it is
  // a landing page at all depends on isSpecial.
  renderSummaryLandingRow(null);

  document.getElementById('summaryStatus').textContent  =
    (currentProject.status ?? '—') + (currentProject.blocked ? '  ⚑ Blocked' : '');
  document.getElementById('summaryCreated').textContent = formatDate(currentProject.dateCreated);
  document.getElementById('summaryUpdated').textContent = formatDate(currentProject.lastUpdated);
  document.getElementById('summaryReleaseDate').textContent = formatDateOnly(currentProject.releaseDate);
  document.getElementById('summaryPatreonReleaseDate').textContent = formatDateOnly(currentProject.patreonReleaseDate);
  document.getElementById('summaryPrice').textContent = formatPrice(currentProject.price);

  document.getElementById('summaryTheme').textContent = currentProject.theme ?? '—';

  // Hide tagline, blurb and access code rows until details load
  document.getElementById('summaryTaglineRow').style.display = 'none';
  document.getElementById('summaryTagline').textContent = '';
  document.getElementById('summaryBlurbRow').style.display = 'none';
  document.getElementById('summaryBlurb').textContent = '';
  document.getElementById('summaryAccessCodeRow').style.display = 'none';
  document.getElementById('summaryAccessCode').textContent = '';

  // Show loading spinner while fetching details
  document.getElementById('summaryDetailsLoading').style.display = 'flex';
  document.getElementById('summaryDetailsContent').style.display = 'none';
  hideEmptySummaryFields();

  try {
    const res = await fetch(`/api/details.php?id=${currentProject.projectID}`);
    currentDetails = res.ok ? await res.json() : null;
  } catch {
    currentDetails = null;
  }

  populateSummaryDetails(currentDetails);
  document.getElementById('summaryDetailsLoading').style.display = 'none';
  document.getElementById('summaryDetailsContent').style.display = 'block';
  hideEmptySummaryFields();

  loadSummaryTodos(currentProject.projectID);
  loadSummaryReleaseHistory(currentProject.projectID);
  loadSummaryPriceHistory(currentProject.projectID);
}

// The one row that changes what it MEANS with the project. A special project
// (Details.isSpecial, sql/036) has waived the standard launch, so it has no
// generated frenikadevon page — Special Page is where the thing actually lives,
// and it is what the Definition of Done requires of it in place of the rows it
// dropped. So for those the row becomes the Special Page, label and all.
//
// It falls back to the landing page when a special project has no Special Page
// saved yet: the value is still true, and a row that hides data because a
// different field is empty is worse than one that shows what it has.
//
// `detail` is null on the first paint (Details are fetched lazily), which is
// simply the not-special case — the row then repaints when they arrive.
function renderSummaryLandingRow(detail) {
  const row   = document.getElementById('summaryLandingPageRow');
  const label = document.getElementById('summaryLandingPageLabel');

  const specialPage = (detail?.isSpecial && detail?.specialPage) ? detail.specialPage : '';
  const value       = specialPage || currentProject.landingPage || '';

  label.textContent = specialPage ? 'Special Page' : 'Landing Page';
  document.getElementById('summaryLandingPage').innerHTML = value ? formatAsLink(value) : '';
  row.style.display = value ? '' : 'none';
}

function populateSummaryDetails(detail) {
  renderSummaryLandingRow(detail);

  // Product type drives the Type row and the Access Code / Sequence Link labels
  const type   = canonicalProductType(detail?.productType);
  const labels = PRODUCT_LABELS[type] || PRODUCT_LABELS[DEFAULT_PRODUCT_TYPE];
  document.getElementById('summaryType').textContent = type;
  document.getElementById('summaryAccessCodeLabel').textContent   = labels.accessCode;
  document.getElementById('summarySequenceLinkLabel').textContent = labels.sequenceLink;

  // Tagline — show row only when there is content
  const tagline    = detail?.tagline ?? '';
  const taglineRow = document.getElementById('summaryTaglineRow');
  document.getElementById('summaryTagline').textContent = tagline;
  taglineRow.style.display = tagline ? '' : 'none';

  // Blurb — show row only when there is content
  const blurb    = detail?.blurb ?? '';
  const blurbRow = document.getElementById('summaryBlurbRow');
  document.getElementById('summaryBlurb').textContent = blurb;
  blurbRow.style.display = blurb ? '' : 'none';

  // Access Code — show row only when there is content
  const accessCode    = detail?.accessCode ?? '';
  const accessCodeRow = document.getElementById('summaryAccessCodeRow');
  document.getElementById('summaryAccessCode').textContent = accessCode;
  accessCodeRow.style.display = accessCode ? '' : 'none';

  // Solution Code — the puzzle answer; same show-when-set rule as above. It is
  // the last row of the block, so the borderless "last" rule follows whichever
  // of the two codes is actually on screen.
  const solutionCode    = detail?.solutionCode ?? '';
  const solutionCodeRow = document.getElementById('summarySolutionCodeRow');
  document.getElementById('summarySolutionCode').textContent = solutionCode;
  solutionCodeRow.style.display = solutionCode ? '' : 'none';

  document.getElementById('summaryCanva').innerHTML       = formatAsLink(detail?.canva);
  document.getElementById('summaryDropbox').innerHTML     = formatAsLink(detail?.dropbox);
  document.getElementById('summaryMockUps').innerHTML     = formatLink(detail?.mockUps?.replaceAll(':', '/'));
  document.getElementById('summaryListing').innerHTML        = formatAsLink(detail?.listing);
  document.getElementById('summaryPatreonListing').innerHTML = formatAsLink(detail?.patreonListing);
  renderSummaryPrettyLink('etsy',    'summaryEtsyPrettyBtn',    detail?.listing);
  renderSummaryPrettyLink('patreon', 'summaryPatreonPrettyBtn', detail?.patreonListing);
  document.getElementById('summarySequenceLink').innerHTML = formatAsLink(detail?.sequenceLink);
  document.getElementById('summaryPatreonLive').textContent = detail?.patreonLive ? 'Yes' : 'No';
  document.getElementById('summarySpecial').textContent = detail?.isSpecial ? 'Yes' : 'No';
  document.getElementById('summaryPinterest').textContent  = detail?.pinterest ? 'Yes' : 'No';
  document.getElementById('summaryExpansion').textContent  = detail?.expansion  ? 'Yes' : 'No';
  document.getElementById('summaryHostPack').textContent   = detail?.hostPack   ? 'Yes' : 'No';
  document.getElementById('summaryAddOn').textContent      = Number(detail?.addOn ?? 0) ? 'Yes' : 'No';
  document.getElementById('summaryBlog').textContent       = detail?.blog       ? 'Yes' : 'No';
  document.getElementById('summaryEmail').textContent      = detail?.email      ? 'Yes' : 'No';
  document.getElementById('summarySocialMedia').textContent = detail?.socialMedia ? 'Yes' : 'No';
}

// The summary shows only what a project actually HAS. A row whose value came
// out blank, as the "—" placeholder, or as zero is hidden, and a section
// heading goes with it once nothing is left beneath. The
// yes/no flags are the exception and always show: an unticked Blog or Email is
// a launch task still to do, and "No" is exactly what needs to be seen. It
// works on the rendered text rather than the raw fields, so every row already
// formatted above follows one rule, and it toggles a class rather than
// style.display so it never fights the rows that manage their own visibility
// (Slug, Landing Page, Blurb, the codes) — and a row hidden for one project
// comes back for the next. Runs twice: once for the project fields, again when
// Details land (the Type row is blank until then).
const EMPTY_SUMMARY_VALUES = new Set(['', '—', '-', '0', '$0.00', 'null', 'undefined']);

function isEmptySummaryValue(el) {
  if (!el) return true;
  const text = el.textContent.replace(/\s+/g, ' ').trim();
  if (EMPTY_SUMMARY_VALUES.has(text)) return true;
  return /^\$?0+(\.0+)?$/.test(text);
}

function isShown(el) {
  return !el.classList.contains('summary-empty') && el.style.display !== 'none';
}

function hideEmptySummaryFields() {
  const view = document.getElementById('summaryView');
  if (!view) return;

  view.querySelectorAll('.summary-row').forEach(row => {
    if (row.closest('[id$="HistoryArea"]')) return;   // those build only real rows
    row.classList.toggle('summary-empty', isEmptySummaryValue(row.querySelector('.summary-value')));
  });

  const grid = view.querySelector('.summary-bool-grid');
  if (grid) grid.classList.toggle('summary-empty', ![...grid.children].some(isShown));

  view.querySelectorAll('.summary-fields:not([id$="HistoryArea"])').forEach(fields => {
    // Rows can sit one level down (Details wraps its rows in a content div).
    const rows = [...fields.querySelectorAll('.summary-row')];
    rows.forEach(r => r.classList.remove('summary-row-last'));
    const visible = rows.filter(isShown);
    const last = visible[visible.length - 1];
    // Only the final element drops its divider; a row followed by the flag
    // grid keeps the line that separates the two.
    if (last && !(grid && fields.contains(grid) && isShown(grid))) {
      last.classList.add('summary-row-last');
    }

    const loading = fields.querySelector('.summary-loading');
    const busy    = loading && loading.style.display !== 'none';
    const hasAny  = busy || visible.length > 0 || (grid && fields.contains(grid) && isShown(grid));
    fields.classList.toggle('summary-empty', !hasAny);
    const title = fields.previousElementSibling;
    if (title && title.classList.contains('summary-section-title')) {
      title.classList.toggle('summary-empty', !hasAny);
    }
  });
}

async function loadSummaryTodos(projectID) {
  const titleEl   = document.getElementById('summaryTodosTitle');
  const areaEl    = document.getElementById('summaryTodosArea');
  const loadingEl = document.getElementById('summaryTodosLoading');
  const contentEl = document.getElementById('summaryTodosContent');

  titleEl.style.display   = 'none';
  areaEl.style.display    = 'none';
  loadingEl.style.display = 'flex';
  contentEl.style.display = 'none';
  contentEl.innerHTML     = '';

  try {
    const res = await fetch(`/api/project-todos.php?projectId=${projectID}`);
    if (!res.ok) throw new Error('Failed to fetch');
    const todos = await res.json();
    const unchecked = todos.filter(t => !t.completed);

    if (unchecked.length === 0) return;

    titleEl.style.display = 'block';
    areaEl.style.display  = 'block';

    unchecked.forEach(todo => {
      const item = document.createElement('div');
      item.className = 'summary-todo-item';
      item.innerHTML = `<span class="summary-todo-bullet">&#x2022;</span><span>${escapeHtml(todo.todoText)}</span>`;
      contentEl.appendChild(item);
    });

    loadingEl.style.display = 'none';
    contentEl.style.display = 'block';
  } catch {
    titleEl.style.display  = 'none';
    areaEl.style.display   = 'none';
  }
}

async function loadSummaryReleaseHistory(projectID) {
  const titleEl = document.getElementById('summaryReleaseHistoryTitle');
  const areaEl  = document.getElementById('summaryReleaseHistoryArea');

  titleEl.style.display = 'none';
  areaEl.style.display  = 'none';
  areaEl.innerHTML      = '';

  try {
    const res = await fetch(`/api/release-history.php?projectId=${projectID}`);
    if (!res.ok) return;
    const history = await res.json();
    if (!Array.isArray(history) || history.length === 0) return;

    history.forEach((h, i) => {
      const row = document.createElement('div');
      row.className = 'summary-row' + (i === history.length - 1 ? ' summary-row-last' : '');
      const from = h.oldDate ? formatDateOnly(h.oldDate) : 'Not set';
      const to   = h.newDate ? formatDateOnly(h.newDate) : 'Cleared';
      row.innerHTML =
        `<span class="summary-label">${escapeHtml(formatDateOnly(h.changedAt))}</span>` +
        `<span class="summary-value">${escapeHtml(from)} &rarr; ${escapeHtml(to)}</span>`;
      areaEl.appendChild(row);
    });

    titleEl.style.display = 'block';
    areaEl.style.display  = 'block';
  } catch {
    titleEl.style.display = 'none';
    areaEl.style.display  = 'none';
  }
}

async function loadSummaryPriceHistory(projectID) {
  const titleEl = document.getElementById('summaryPriceHistoryTitle');
  const areaEl  = document.getElementById('summaryPriceHistoryArea');

  titleEl.style.display = 'none';
  areaEl.style.display  = 'none';
  areaEl.innerHTML      = '';

  try {
    const res = await fetch(`/api/price-history.php?projectId=${projectID}`);
    if (!res.ok) return;
    const history = await res.json();
    if (!Array.isArray(history) || history.length === 0) return;

    history.forEach((h, i) => {
      const row = document.createElement('div');
      row.className = 'summary-row' + (i === history.length - 1 ? ' summary-row-last' : '');
      const from = (h.oldPrice === null || h.oldPrice === undefined) ? 'Not set' : formatPrice(h.oldPrice);
      const to   = (h.newPrice === null || h.newPrice === undefined) ? 'Cleared'  : formatPrice(h.newPrice);
      row.innerHTML =
        `<span class="summary-label">${escapeHtml(formatDateOnly(h.changedAt))}</span>` +
        `<span class="summary-value">${escapeHtml(from)} &rarr; ${escapeHtml(to)}</span>`;
      areaEl.appendChild(row);
    });

    titleEl.style.display = 'block';
    areaEl.style.display  = 'block';
  } catch {
    titleEl.style.display = 'none';
    areaEl.style.display  = 'none';
  }
}

function closeModal() {
  document.getElementById('projectModal').style.display = 'none';
  currentProject = null;
  currentDetails = null;
}

// ── Pretty listing links ─────────────────────────────────────────────────────
// The short, slug-shaped link that 302s to the real listing — the same thing
// the project form offers, so you can grab it without opening the project for
// editing. Built from PRETTY_LINK_BASE (set by index.php from
// config/pretty-links.php) and the project's slug.
//
// The values here came straight from the server, so unlike the form there is no
// saved-vs-typed distinction: if the listing is set, the link resolves.
function prettyLinkFor(channel, slug) {
  const base = (window.PRETTY_LINK_BASE || '').replace(/\/+$/, '');
  const s    = (slug || '').trim();
  if (!base || !s) return '';
  return `${base}/${channel}/${encodeURIComponent(s)}`;
}

/** Show one channel's Copy button, or hide it when there is nothing to copy. */
function renderSummaryPrettyLink(channel, buttonId, listing) {
  const button = document.getElementById(buttonId);
  if (!button) return;

  const url = (listing || '').trim() ? prettyLinkFor(channel, currentProject?.slug) : '';

  button.style.display = url ? '' : 'none';
  button.dataset.url   = url;
  button.title         = url ? `Copy pretty link — ${url}` : '';
}

/** Copy one pretty link, with a brief in-button confirmation. */
async function copyPrettyLink(button) {
  const url = button.dataset.url || '';
  if (!url) return;

  // Captured before anything changes it, so a quick second click can't latch
  // the confirmation glyph in as the button's permanent label.
  const original = button.dataset.label || button.textContent;
  button.dataset.label = original;
  const copied = button.dataset.copiedLabel || 'Copied';

  const confirm = () => {
    button.textContent = copied;
    button.classList.add('is-copied');
    clearTimeout(button._copyTimer);
    button._copyTimer = setTimeout(() => {
      button.textContent = original;
      button.classList.remove('is-copied');
    }, 1500);
  };

  try {
    // navigator.clipboard needs a secure context; fall back to the selection
    // trick rather than failing on plain http.
    await navigator.clipboard.writeText(url);
    confirm();
  } catch {
    const ta = document.createElement('textarea');
    ta.value = url;
    ta.style.cssText = 'position:fixed;opacity:0;pointer-events:none';
    document.body.appendChild(ta);
    ta.select();
    try {
      document.execCommand('copy');
      confirm();
    } catch {
      showToast('Could not copy — select the link and copy it manually.', 'error');
    }
    document.body.removeChild(ta);
  }
}

async function copyDetails() {
  if (!currentProject) return;

  const text = currentDetails?.blurb ?? '';

  try {
    await navigator.clipboard.writeText(text);
  } catch {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.cssText = 'position:fixed;opacity:0;pointer-events:none';
    document.body.appendChild(ta);
    ta.select();
    document.execCommand('copy');
    document.body.removeChild(ta);
  }

  const btn = document.getElementById('copyBtn');
  const orig = btn.textContent;
  btn.textContent = '✓ Copied!';
  btn.classList.add('btn-success');
  setTimeout(() => {
    btn.textContent = orig;
    btn.classList.remove('btn-success');
  }, 2000);
}

function showToast(message, type = 'info') {
  const toast = document.getElementById('toast');
  toast.textContent = message;
  toast.className = `toast toast-${type} show`;
  setTimeout(() => toast.classList.remove('show'), 3500);
}

// ── Import project from JSON ────────────────────────────────────────────────
function openImportModal() {
  document.getElementById('importJsonInput').value = '';
  document.getElementById('importModal').style.display = 'flex';
  document.getElementById('importJsonInput').focus();
}

function closeImportModal() {
  document.getElementById('importModal').style.display = 'none';
}

async function importProject() {
  const raw = document.getElementById('importJsonInput').value.trim();
  if (!raw) {
    showToast('Paste JSON or choose a file first.', 'error');
    return;
  }

  let data;
  try {
    data = JSON.parse(raw);
  } catch (err) {
    showToast('Invalid JSON: ' + err.message, 'error');
    return;
  }

  // Two shapes are accepted:
  //   1. A single project object, or an array of project objects (the classic form).
  //   2. A tagged "bundle": an array whose elements each carry an `import_type`
  //      of "project" / "marketing" / "content_calendar" (as written by the puzzle
  //      skill's Project Data.json; "content" is also accepted as a legacy alias).
  //      Project sections go to this tracker; marketing and content sections are
  //      forwarded to the Priorities and Content DBs.
  // A bare Landing Page JSON (the skills' Landing Page.json, chosen beside
  // Project Data.json or pasted into the bundle) is tagged as a landing_page
  // section, and once anything is tagged a bare project object is tagged too.
  const asArray = (Array.isArray(data) ? data : [data])
    .map(el => looksLikeLandingPage(el) ? { import_type: 'landing_page', page: el } : el)
    // The skills' bare Threads Posts.json carries the Content app's own `type`.
    .map(el => el && el.import_type === undefined && el.type === 'threads_posts' ? { ...el, import_type: 'threads_posts' } : el);
  const isBundle = asArray.some(el => el && typeof el.import_type === 'string');
  if (isBundle) asArray.forEach(el => {
    if (el && el.import_type === undefined && typeof el.projectName === 'string') el.import_type = 'project';
  });

  const projectItems = isBundle
    ? asArray.filter(el => el && el.import_type === 'project')
    : asArray;
  const marketingSections = isBundle ? asArray.filter(el => el && el.import_type === 'marketing') : [];
  const contentSections   = isBundle ? asArray.filter(el => el && (el.import_type === 'content_calendar' || el.import_type === 'content')) : [];
  // Facebook posts: scheduled in the Content Generator with their project, drafts without one (Registry_Spec.md §10.2).
  const draftSections     = isBundle ? asArray.filter(el => el && el.import_type === 'post_drafts') : [];
  // Threads posts with their dates and times, for the Content Generator's Posts page.
  const threadsSections   = isBundle ? asArray.filter(el => el && el.import_type === 'threads_posts') : [];
  // Launch post captions alone, for a project already in the tracker (found by
  // slug): nothing else on it is touched, unlike a re-import of its project section.
  const launchSections    = isBundle ? asArray.filter(el => el && el.import_type === 'launch_posts') : [];
  // A giveaway proposed by a skill (Registry_Spec.md §10.4). One inside a project
  // section (a launch teaser) is sent after that project is saved.
  const giveawaySections  = isBundle ? asArray.filter(el => el && el.import_type === 'giveaway') : [];
  // The project's page in the Content Guide (scripts, shots, props), sent to the Content Generator.
  const guideSections     = isBundle ? asArray.filter(el => el && el.import_type === 'content_guide') : [];
  // The page itself, created on frenikadevon through api/landing-page.php once
  // its project is saved (landingPageFor() matches it to the project).
  const landingSections   = isBundle ? asArray.filter(el => el && (el.import_type === 'landing_page' || el.import_type === 'landing')) : [];

  if (!isBundle && asArray.length === 1 && data && data.import_type === undefined && data.title && !data.projectName && data.startDate) {
    showToast('That looks like a giveaway file: add "import_type": "giveaway" to it.', 'error');
    return;
  }
  if (projectItems.some(it => !it || typeof it.projectName !== 'string' || !it.projectName.trim())) {
    showToast('Each project needs a non-empty "projectName".', 'error');
    return;
  }
  if (isBundle && projectItems.length === 0 && marketingSections.length === 0 && contentSections.length === 0
      && draftSections.length === 0 && threadsSections.length === 0 && launchSections.length === 0 && giveawaySections.length === 0 && guideSections.length === 0) {
    showToast(landingSections.length
      ? 'A Landing Page JSON needs its project: choose Project Data.json and Landing Page.json together.'
      : 'Nothing to import: no project, marketing, content, post_drafts, threads_posts, launch_posts, content_guide or giveaway sections found.', 'error');
    return;
  }

  const btn = document.getElementById('importSubmitBtn');
  btn.disabled = true;
  btn.textContent = 'Importing...';

  let imported = 0;
  let updated = 0;
  let puzzlesCreated = 0;
  let puzzlesSkipped = 0;
  let hintsCreated = 0;
  const blogScheduled = [];
  const warnings = [];
  const importedProjects = [];   // {name, id}: the content section's pins are filed by product name
  const landingNotes = [];
  try {
    for (const item of projectItems) {
      const result = await importOne(item, landingPageFor(item, landingSections, projectItems.length));
      if (result.landing?.note)    landingNotes.push(result.landing.note);
      if (result.landing?.warning) warnings.push(result.landing.warning);
      importedProjects.push({ name: String(item.projectName || '').trim().toLowerCase(), id: result.projectID });
      imported++;
      if (result.updated) updated++;
      if (result.wipWarning)  warnings.push(result.wipWarning);
      if (result.dateWarning) warnings.push(result.dateWarning);
      if (result.patreonWarning) warnings.push(result.patreonWarning);
      if (result.emailWarning)   warnings.push(result.emailWarning);
      if (result.launchWarning)  warnings.push(result.launchWarning);
      if (result.blog?.warning)   warnings.push(result.blog.warning);
      (result.blog?.scheduled || []).forEach(s => blogScheduled.push(s));
      // Names the registry corrected or didn't know (channel, platforms, type, season).
      (result.registryWarnings || []).forEach(w => warnings.push(`${item.projectName}: ${w}`));
      // A launch teaser carried inside the project section.
      if (item.giveaway && typeof item.giveaway === 'object') {
        giveawaySections.push({ linkedProduct: item.projectName, kind: 'launch_teaser', ...item.giveaway, import_type: 'giveaway' });
      }
      if (result.puzzle === 'created')     { puzzlesCreated++; hintsCreated += (result.hints || 0); }
      else if (result.puzzle === 'skipped') puzzlesSkipped++;
      else if (result.puzzle === 'failed')  warnings.push(`${item.projectName}: puzzle sync failed (${result.reason})`);
      if (result.desk) warnings.push(result.combo
        ? `${item.projectName}: a Combo Puzzle's online case is played on the Puzzle Desk — author it in the Desk admin with the Desk Code ${result.code || 'from the project'} (not the Puzzle Code), then press List on the Desk on the form.`
        : `${item.projectName}: an Online Puzzle is played on the Puzzle Desk — author its case in the Desk admin with the code ${result.code || 'from the project'}, then press + on the form's Puzzle Desk row.`);
    }

    // Fan the marketing/content sections out to their own apps' databases.
    // Best-effort: a sync failure is a warning, never a failed import.
    let marketingImported = 0;
    let marketingJoined = 0;
    const campaignNotes = [];
    let contentImported = 0;
    for (const section of marketingSections) {
      const r = await syncMarketing(section);
      if (r.synced) { marketingImported += (r.imported || 0); marketingJoined += (r.joined || 0); }
      else if (r.reason) warnings.push(`Marketing sync failed (${r.reason})`);
      // Campaign tasks shared with another product's (lib/campaigns.php).
      (r.campaignNotes || []).forEach(n => campaignNotes.push(n));
      // What lib/priorities-sync.php corrected (a brand, a duration) — listed, not hidden.
      (r.warnings || []).forEach(w => warnings.push(`Tasks: ${w}`));
    }
    let pinsSaved = 0;
    for (const section of contentSections) {
      const r = await syncContent(section);
      if (r.synced) contentImported += (r.imported || 0);
      else if (r.reason) warnings.push(`Content sync failed (${r.reason})`);
      // The calendar's Pinterest entries also land on the project's Pinterest
      // card (api/project-pins.php), filed under the project named `product`
      // (or the only project in the bundle).
      const product = String(section.product || '').trim().toLowerCase();
      const target  = importedProjects.find(p => p.name === product) ?? (importedProjects.length === 1 ? importedProjects[0] : null);
      if (target?.id) {
        const p = await syncProjectPins(target.id, section.items);
        pinsSaved += p.saved;
        if (p.warning) warnings.push(p.warning);
      }
    }
    let guidesSent = 0;
    for (const section of guideSections) {
      const r = await syncGuide(section);
      if (r.synced) guidesSent++;
      else if (r.reason) warnings.push(`Content Guide not sent (${r.reason})`);
    }
    let giveawaysSaved = 0;
    for (const section of giveawaySections) {
      const r = await syncGiveaway(section);
      if (r.saved) giveawaysSaved++;
      (r.messages || []).forEach(w => warnings.push(`Giveaway ${section.title || ''}: ${w}`));
    }
    // A product's Facebook posts come with its project, and are scheduled on that
    // project's own Page. A section with no project beside it (an event, a giveaway)
    // still lands as drafts.
    let draftsImported = 0;
    let facebookScheduled = 0;
    for (const section of draftSections) {
      const product = String(section.product || '').trim().toLowerCase();
      const target  = importedProjects.find(p => p.name === product) ?? (importedProjects.length === 1 ? importedProjects[0] : null);
      const r = await syncPostDrafts(section, target?.id ?? null);
      if (r.synced) { draftsImported += (r.imported || 0) - (r.scheduled || 0); facebookScheduled += (r.scheduled || 0); }
      else if (r.reason) warnings.push(`Facebook posts not sent (${r.reason})`);
      (r.messages || []).forEach(w => warnings.push(`Facebook posts: ${w}`));
    }

    let threadsImported = 0;
    let threadsScheduled = 0;
    for (const section of threadsSections) {
      // The product's name goes along, so its tasks can be checked off once a post is out.
      const product = section.product || (importedProjects.length === 1 ? projectItems[0]?.projectName : null);
      const r = await syncThreads(product ? { ...section, product } : section);
      if (r.synced) { threadsImported += (r.imported || 0); threadsScheduled += (r.scheduled || 0); }
      else if (r.reason) warnings.push(`Threads posts not sent (${r.reason})`);
      (r.warnings || []).forEach(w => warnings.push(`Threads: ${w}`));
    }

    const launchSaved = [];
    for (const section of launchSections) {
      const r = await syncLaunchSection(section);
      if (r.saved) launchSaved.push(r.saved);
      if (r.warning) warnings.push(r.warning);
    }

    const created = imported - updated;
    let msg = '';
    if (imported || !launchSaved.length) {
      msg = `Imported ${imported} project${imported !== 1 ? 's' : ''}`;
      if (updated) msg += ` (${updated} updated, ${created} new)`;
      msg += '.';
    }
    if (puzzlesCreated) {
      msg += ` ${puzzlesCreated} puzzle${puzzlesCreated !== 1 ? 's' : ''} added to Puzzles DB`;
      msg += hintsCreated ? ` (${hintsCreated} hint${hintsCreated !== 1 ? 's' : ''}).` : '.';
    }
    if (puzzlesSkipped) msg += ` ${puzzlesSkipped} already in Puzzles DB (skipped).`;
    if (marketingImported) msg += ` ${marketingImported} marketing task${marketingImported !== 1 ? 's' : ''} added to Priorities.`;
    if (marketingJoined) msg += ` ${marketingJoined} combined with campaign task${marketingJoined !== 1 ? 's' : ''} already planned.`;
    if (contentImported) msg += ` ${contentImported} content post${contentImported !== 1 ? 's' : ''} added to Content Generator.`;
    if (guidesSent) msg += ` Content Guide sent to Content Generator.`;
    if (pinsSaved) msg += ` ${pinsSaved} pin${pinsSaved !== 1 ? 's' : ''} on the Pinterest card.`;
    if (facebookScheduled) msg += ` ${facebookScheduled} Facebook post${facebookScheduled !== 1 ? 's' : ''} scheduled.`;
    if (draftsImported) msg += ` ${draftsImported} draft post${draftsImported !== 1 ? 's' : ''} waiting for approval in Content Generator.`;
    if (threadsScheduled) msg += ` ${threadsScheduled} Threads post${threadsScheduled !== 1 ? 's' : ''} scheduled.`;
    if (threadsImported > threadsScheduled) msg += ` ${threadsImported - threadsScheduled} Threads post${threadsImported - threadsScheduled !== 1 ? 's' : ''} waiting as drafts in Content Generator > Posts.`;
    if (launchSaved.length) msg += ` Launch post captions saved for ${launchSaved.join(', ')}: press Images are ready on the project.`;
    if (giveawaysSaved) msg += ` ${giveawaysSaved} giveaway${giveawaysSaved !== 1 ? 's' : ''} saved (Registry > Giveaways).`;
    if (landingNotes.length) msg += ' ' + landingNotes.join(' ');
    if (blogScheduled.length) msg += ` ${blogScheduled.length === 1 ? 'Blog post' : 'Blog posts'} scheduled: ${blogScheduled.join('; ')}.`;
    if (campaignNotes.length) msg += ' Campaign: ' + campaignNotes.join(' | ');
    showToast(msg.trim(), 'success');
    if (warnings.length) showToast(warnings.join(' | '), 'error');
    closeImportModal();
    const { search, option } = getFilters();
    loadProjects(search, option);
    loadThemeFilter();
  } catch (err) {
    console.error(err);
    showToast(`Import failed after ${imported} project${imported !== 1 ? 's' : ''}: ${err.message}`, 'error');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Import';
  }
}

// Keep a content calendar's Pinterest entries on the project (the form's
// Pinterest card). Best-effort: returns { saved, warning }.
async function syncProjectPins(projectID, items) {
  if (!Array.isArray(items) || !items.some(i => String(i?.platform || '').toLowerCase() === 'pinterest')) return { saved: 0, warning: null };
  try {
    const res  = await fetch(`/api/project-pins.php?projectId=${projectID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ items }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return { saved: 0, warning: `Pins not saved to the Pinterest card (${data.detail || data.error || `HTTP ${res.status}`})` };
    return { saved: data.saved || 0, warning: (data.warnings || []).length ? `Pins: ${data.warnings.join('; ')}` : null };
  } catch (err) {
    return { saved: 0, warning: `Pins not saved to the Pinterest card (${err.message})` };
  }
}

// Forward a bundle's "marketing" section to the Priorities DB (best-effort).
// Returns { synced: bool, imported?: number, reason?: string }.
async function syncMarketing(section) {
  const items = Array.isArray(section.items) ? section.items : [];
  if (items.length === 0) return { synced: false, reason: 'no marketing items' };
  try {
    const res = await fetch('/api/marketing-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ items }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok)     return { synced: false, reason: data.detail || data.error || `HTTP ${res.status}` };
    if (data.synced) return { synced: true, imported: data.imported || 0, joined: data.joined || 0,
                              campaignNotes: data.campaignNotes || [], warnings: data.warnings || [] };
    return { synced: false, reason: data.reason };
  } catch (err) {
    return { synced: false, reason: err.message };
  }
}

// Forward a bundle's "content_calendar" section to the Content Generator DB (best-effort).
// Returns { synced: bool, imported?: number, reason?: string }.
async function syncContent(section) {
  const items = Array.isArray(section.items) ? section.items : [];
  if (items.length === 0) return { synced: false, reason: 'no content items' };
  try {
    const res = await fetch('/api/content-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ items, product: section.product ?? null }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok)     return { synced: false, reason: data.detail || data.error || `HTTP ${res.status}` };
    if (data.synced) return { synced: true, imported: data.imported || 0 };
    return { synced: false, reason: data.reason };
  } catch (err) {
    return { synced: false, reason: err.message };
  }
}

// Forward a bundle's "content_guide" section to the Content Generator's Guide page
// (best-effort). Returns { synced: bool, slug?, reason? }.
async function syncGuide(section) {
  if (!section.guide || typeof section.guide !== 'object') return { synced: false, reason: 'no guide in the section' };
  try {
    const res = await fetch('/api/guide-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ section }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok)     return { synced: false, reason: data.detail || data.error || `HTTP ${res.status}` };
    if (data.synced) return { synced: true, slug: data.slug };
    return { synced: false, reason: data.reason };
  } catch (err) {
    return { synced: false, reason: err.message };
  }
}

// Save a giveaway section through api/registry.php (lib/events-giveaways.php,
// import mode: fixable slips are warnings). Returns { saved, messages }.
async function syncGiveaway(section) {
  try {
    const res = await fetch('/api/registry.php?action=import_giveaway', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ section }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return { saved: false, messages: ['not saved: ' + (data.error || `HTTP ${res.status}`)].concat(data.warnings || []) };
    const msgs = (data.warnings || []).slice();
    if (data.plan && data.plan.created === false) msgs.push(data.plan.reason);
    if (data.plan && data.plan.created) (data.plan.warnings || []).forEach(w => msgs.push('tasks: ' + w));
    return { saved: true, messages: msgs };
  } catch (err) {
    return { saved: false, messages: ['not saved: ' + err.message] };
  }
}

// Forward a bundle's "post_drafts" section to the Content Generator, where the
// posts land as drafts with a proposed time or, given the project they belong to,
// are scheduled at it on that project's Page (best-effort). Returns
// { synced, imported?, scheduled?, reason?, messages: [refusals and warnings, readable] }.
async function syncPostDrafts(section, projectId = null) {
  const items = Array.isArray(section.items) ? section.items : [];
  if (items.length === 0) return { synced: false, reason: 'no draft items', messages: [] };
  try {
    const res = await fetch('/api/post-drafts-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify(projectId ? { section, projectId, schedule: true } : { section }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return { synced: false, reason: data.detail || data.error || `HTTP ${res.status}`, messages: [] };
    const messages = (data.refused || []).map(r =>
      `draft ${Number(r.index) + 1} refused: ${r.reason}${r.suggestion ? ' ' + r.suggestion : ''}`)
      .concat(data.warnings || []);
    if (data.synced) return { synced: true, imported: data.imported || 0, scheduled: data.scheduled || 0, messages };
    return { synced: false, reason: data.reason, messages };
  } catch (err) {
    return { synced: false, reason: err.message, messages: [] };
  }
}

// Forward a bundle's "threads_posts" section to the Content Generator, where the
// posts are scheduled at their times (best-effort); one that can't be waits there as
// a draft. Returns { synced, imported?, scheduled?, skipped?, reason?, warnings: [] }.
async function syncThreads(section) {
  const posts = Array.isArray(section.posts) ? section.posts : section.items;
  if (!Array.isArray(posts) || posts.length === 0) return { synced: false, reason: 'no posts in the section', warnings: [] };
  try {
    const res = await fetch('/api/threads-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ section }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return { synced: false, reason: data.detail || data.error || `HTTP ${res.status}`, warnings: [] };
    if (data.synced) return { synced: true, imported: data.imported || 0, scheduled: data.scheduled || 0, skipped: data.skipped || 0, warnings: data.warnings || [] };
    return { synced: false, reason: data.reason, warnings: [] };
  } catch (err) {
    return { synced: false, reason: err.message, warnings: [] };
  }
}

const WIP_LIMIT = 3; // must match api/projects.php WIP_LIMIT

// Upsert one project, then upsert its details.
//
// Imports are matched to an EXISTING project by `slug` (the identifier the skill
// requires): if a project with that slug exists it is UPDATED in place, otherwise
// a new project is created. Either way the project is moved into "In Progress" —
// unless that would exceed the WIP limit, in which case it is left in its current
// column and a warning is returned.
// The Patreon release date as the skills actually ship it.
//
// Every skill-generated `Project Data.json` already carries this date -- not as
// a field of its own, but as the `patreon_live` milestone ("the puzzle itself is
// posted on Patreon", T-7 in the marketing timeline). That IS the Patreon
// release date, so it is read from there rather than asking the skills to emit
// the same date twice under two names -- two copies of one date are two dates
// that can disagree.
//
// The milestone WINS over an explicit `patreonReleaseDate`, which only matters
// if a JSON contradicts itself by carrying both with different dates. It has to
// win somewhere, and it wins server-side regardless: syncImportantDates() runs
// after the project is saved, and api/project-dates.php writes the column from
// `patreon_live` as it stores the milestone. Preferring it here too means the
// import can't briefly show one date and settle on another.
//
// Accepts both shapes api/project-dates.php accepts: a flat
// { patreon_live: "YYYY-MM-DD" } map, or a list of { key, date } objects.
function patreonLiveFrom(dates) {
  if (!dates || typeof dates !== 'object') return null;

  if (Array.isArray(dates)) {
    const row = dates.find(d => d && (d.key ?? d.dateKey) === 'patreon_live');
    return row ? (row.date ?? row.dateValue ?? null) : null;
  }

  const v = dates.patreon_live;
  if (v && typeof v === 'object') return v.date ?? v.dateValue ?? null;
  return v ?? null;
}

/** The listed keys that are actually present on obj (null counts; missing doesn't). */
function pickPresent(obj, keys) {
  const out = {};
  keys.forEach(k => { if (obj && Object.prototype.hasOwnProperty.call(obj, k)) out[k] = obj[k]; });
  return out;
}

async function importOne(item, landingJson = null) {
  const slug = (item.slug ?? '').trim();

  // Find the existing project this import should update (by slug).
  let existing = null;
  if (slug) {
    try {
      const res = await fetch(`/api/projects.php?slug=${encodeURIComponent(slug)}`);
      if (res.ok) existing = await res.json();
    } catch { existing = null; }
  }

  const url    = existing ? `/api/projects.php?id=${existing.projectID}` : '/api/projects.php';
  const verb   = existing ? 'PUT' : 'POST';
  const fallbackStatus = existing ? (existing.status || 'Backlog') : 'Backlog';

  // Where the two release dates come from in a skill-generated bundle:
  //   Etsy    = `releaseDate` -- T, the launch Thursday (`etsyReleaseDate` is
  //             accepted as the clearer alias, and wins if both are sent).
  //   Patreon = the `patreon_live` milestone -- T-7, since early access is the
  //             whole Patreon pitch. An explicit `patreonReleaseDate` is used
  //             only when there is no milestone. See patreonLiveFrom() above.
  const importedDates = item.importantDates ?? (item.details ?? {}).importantDates ?? null;

  const projectBody = {
    projectName: item.projectName.trim(),
    slug:        item.slug ?? null,
    // The type decides the slug limit (an Online Puzzle may run past 27).
    productType: canonicalProductType((item.details ?? item).productType) || null,
    // With a Landing Page JSON the page is created below and api/landing-page.php
    // records its address, so a frenikadevon /<slug> URL in the bundle is not
    // stored first (it would point at a page that doesn't exist yet).
    landingPage: (landingJson && (!item.landingPage || isOwnLandingAddress(item.landingPage, slug)))
      ? null : (item.landingPage ?? null),
    status:      'In Progress',           // imports move the card into In Progress
    releaseDate: (item.etsyReleaseDate ?? item.releaseDate) || null,
    patreonReleaseDate: (patreonLiveFrom(importedDates) ?? item.patreonReleaseDate) || null,
    price:       (item.price ?? null),
  };

  const send = () => fetch(url, {
    method:  verb,
    headers: { 'Content-Type': 'application/json' },
    body:    JSON.stringify(projectBody),
  });

  let projectRes = await send();
  let wipWarning = null;

  // WIP full → retry leaving the card in its current column, and warn.
  if (projectRes.status === 409) {
    const d = await projectRes.json().catch(() => ({}));
    if (d.wipLimit) {
      wipWarning = `${item.projectName}: In Progress is full (max ${WIP_LIMIT}) — left in ${fallbackStatus}.`;
      projectBody.status = fallbackStatus;
      projectRes = await send();
    }
  }

  // Card is blocked → can't advance to In Progress; leave it where it is and warn.
  if (projectRes.status === 422) {
    const d = await projectRes.json().catch(() => ({}));
    if (d.blocked) {
      wipWarning = `${item.projectName}: blocked — left in ${fallbackStatus}.`;
      projectBody.status = fallbackStatus;
      projectRes = await send();
    }
  }

  if (!projectRes.ok) {
    const d = await projectRes.json().catch(() => ({}));
    throw new Error(d.detail || d.error || `HTTP ${projectRes.status}`);
  }

  const project = await projectRes.json();
  const details = item.details ?? item; // allow details nested under "details" or flat

  const detailRes = await fetch(`/api/details.php?id=${project.projectID}`, {
    method:  'PUT',
    headers: { 'Content-Type': 'application/json' },
    body:    JSON.stringify({
      theme:        details.theme        ?? null,
      productType:  canonicalProductType(details.productType),
      tagline:      details.tagline      ?? null,
      // `description` is the old project-level field, folded into blurb by
      // sql/024. An older bundle that still carries one lands it here rather
      // than dropping it; an explicit blurb always wins.
      blurb:        details.blurb ?? item.description ?? null,
      accessCode:   details.accessCode   ?? null,
      // The puzzle shelf card's badge and rating — frenikadevon's own keys
      // ('suspect' / 'code'; 'relaxing' … 'einstein'). Unknown values normalize
      // to "none" server-side. Documented in docs/import-project.md all along
      // but never sent until now.
      eliminationType: details.eliminationType ?? null,
      difficulty:      details.difficulty      ?? null,
      // The puzzle answer. `completionCode` is the name the puzzle skill has
      // always used for the same fact (it seeds the Puzzles DB's completion_code),
      // so either name fills the field and an older Project Data.json still works.
      solutionCode: details.solutionCode ?? details.completionCode ?? null,
      canva:        details.canva        ?? null,
      dropbox:      details.dropbox      ?? null,
      mockUps:      details.mockUps      ?? null,
      // `listing` is the Etsy listing; `etsyListing` is the clearer alias the
      // API also accepts, so a newer bundle can use either name (sql/021).
      listing:        details.etsyListing    ?? details.listing ?? null,
      patreonListing: details.patreonListing ?? null,
      // The Patreon gate (sql/029). Defaults FALSE when a bundle doesn't carry
      // it: an import is a plan, and nobody has looked at the Patreon page yet.
      patreonLive:  !!(details.patreonLive ?? item.patreonLive),
      // The exception flag (sql/036). Defaults FALSE: a bundle that does not
      // mention it is an ordinary launch, and waiving a gate is a claim.
      isSpecial:    !!(details.isSpecial ?? item.isSpecial),
      sequenceLink: details.sequenceLink ?? null,
      specialPage:  details.specialPage  ?? null,
      pinterest:    !!details.pinterest,
      expansion:    !!details.expansion,
      expansionLink: details.expansionLink ?? null,
      // The printable mystery's host pack (sql/028) — the boolean and the link
      // travel together, the same as expansion and expansionLink.
      hostPack:     !!details.hostPack,
      hostPackLink: details.hostPackLink ?? null,
      // Each pack's own Etsy SKU slug (sql/044), sent only when the bundle
      // has it so a re-import can't blank one set on the form.
      ...pickPresent(details, ['expansionSlug', 'hostPackSlug']),
      // The mysteries' Add-On (sql/068), only when the bundle has it: the
      // server writes it only when `addOn` is sent.
      ...pickPresent(details, ['addOn', 'addOnLink', 'addOnSlug']),
      // A Combo Puzzle's Desk case code (sql/073); only when the bundle has it.
      ...pickPresent(details, ['deskCode']),
      blog:         !!details.blog,
      email:        !!details.email,
      socialMedia:  !!details.socialMedia,
      // An escape room's own fields (sql/035). A bundle that carries them
      // lands them; anything else sends null, like every field above.
      roomNumber:        details.roomNumber        ?? null,
      betaStartDate:     details.betaStartDate     ?? null,
      betaEndDate:       details.betaEndDate       ?? null,
      earlyReleaseDate:  details.earlyReleaseDate  ?? null,
      earlyReleasePrice: details.earlyReleasePrice ?? null,
      accessLiveDate:    details.accessLiveDate    ?? null,
      // Written by their own guarded UPDATEs in api/details.php, which only
      // touch them when the key is sent — so they are sent ONLY when the
      // bundle carries them, and a re-import can't wipe a Short Blurb, free
      // gift, shelf tick, season or notes set by hand on the form.
      ...pickPresent(details, ['shortBlurb', 'freeOn', 'mysteryShelf', 'season', 'notes']),
      // The /puzzles card's facts (sql/081).
      ...pickPresent(details, ['eliminationCount', 'clueCount', 'clueType']),
      // The Etsy follow-up messages (sql/067) the skills write; Metrics'
      // follow-ups page copies them for this product's orders.
      ...pickPresent(details, ['followupMessage', 'sevenDayMessage', 'specialMessage', 'specialMessageDate']),
      // When Metrics lists the check-in (sql/076); never chosen = by type.
      ...pickPresent(details, ['sendCheckIn', 'checkInDays']),
      // The registry's per-product fields (sql/049), guarded the same way. An
      // older skill's `holiday` is resolved to its season by api/details.php.
      ...pickPresent(details, ['hook', 'audience', 'spineOverride', 'evergreenCadence']),
      ...(!Object.prototype.hasOwnProperty.call(details, 'season') ? pickPresent(details, ['holiday']) : {}),
      // The Puzzle Vault copy (sql/047) — not on the form; "Create in Vault"
      // sends it to the puzzle page. Older bundles call the last two
      // `hints` / `completionNote`, which api/details.php accepts as aliases.
      ...pickPresent(details, ['vaultDescription', 'vaultInstruction', 'vaultHints', 'vaultCompletionNote',
                               'hints', 'completionNote']),
    }),
  });

  if (!detailRes.ok) {
    const d = await detailRes.json().catch(() => ({}));
    throw new Error(d.detail || d.error || `HTTP ${detailRes.status} (details)`);
  }
  const importedDetail = await detailRes.json().catch(() => ({}));

  // The channel, other release platforms and warnings for names the registry
  // doesn't know (lib/registry-import.php). Never fails the import.
  const registryWarnings = await syncRegistryFields(item, project.projectID);
  if (importedDetail.checkInNotSaved) registryWarnings.push(importedDetail.checkInNotSaved);

  // Launch milestones for the Important Dates card. Best-effort, like the syncs
  // below: a date that won't save must not fail an otherwise-good import.
  const datesWarning = await syncImportantDates(item, project.projectID);

  // The landing page on frenikadevon.com, from the bundle's Landing Page JSON.
  // Best-effort like the rest: a failure is a warning, the project stays saved.
  let landing = null;
  if (landingJson) {
    landing = await syncLandingPage(item, project.projectID, landingJson);
  } else if (item.landingPage && isOwnLandingAddress(item.landingPage, slug)
             && String(existing?.landingPage || '').trim() !== String(item.landingPage).trim()) {
    landing = { warning: `${item.projectName}: Landing Page is set to ${item.landingPage}, but the import had no Landing Page JSON, `
                       + 'so that page was not created. Import Project Data.json and Landing Page.json together (Choose File… takes both).' };
  }

  // The project's own blog post (lib/blog-link.php), scheduled for the day
  // after the Etsy release. AFTER the dates, because it is scheduled from the
  // `blog_tips_post` one. Best-effort: the JSON is kept on the project, so a
  // failed create is retried on the project's next Save.
  const blog = await syncBlogPost(item, project.projectID);

  // The Patreon posts' copy (sql/058), shown on the form's Patreon Posts card.
  // Their dates come from the milestones saved just above. Best-effort.
  const patreonWarning = await syncPatreonPosts(item, project.projectID);
  // The launch emails' copy (sql/059), shown on the form's Emails card.
  const emailWarning = await syncProjectEmails(item, project.projectID);
  // The Instagram launch posts' captions (sql/080), for the form's Launch Posts
  // card. Nothing is scheduled until its "Images are ready" button is pressed.
  const launchWarning = await syncLaunchPosts(item, project.projectID);

  // For Online Puzzles, also seed a row in the separate Puzzles DB. Best-effort:
  // never let a Puzzles-DB hiccup fail an otherwise-successful tracker import.
  const result = await syncPuzzle(item);
  result.updated = !!existing;   // true = updated an existing project, false = created
  result.projectID = project.projectID;
  result.wipWarning  = wipWarning;
  result.dateWarning = datesWarning;
  result.patreonWarning = patreonWarning;
  result.emailWarning   = emailWarning;
  result.launchWarning  = launchWarning;
  result.blog        = blog;
  result.registryWarnings = registryWarnings;
  result.landing     = landing;
  return result;
}

// A skill's Landing Page.json: the page object frenikadevon's landing-api.php
// takes (title + theme + style, never a project or a tagged section).
function looksLikeLandingPage(el) {
  return !!el && typeof el === 'object' && !Array.isArray(el)
    && el.import_type === undefined && el.projectName === undefined
    && typeof el.title === 'string'
    && el.style && typeof el.style === 'object'
    && el.theme && typeof el.theme === 'object';
}

// Is url the address this slug's generated page gets on frenikadevon.com?
function isOwnLandingAddress(url, slug) {
  if (!slug) return false;
  try {
    const u = new URL(String(url).trim());
    return /(^|\.)frenikadevon\.com$/i.test(u.hostname) && u.pathname.replace(/\/+$/, '') === '/' + slug;
  } catch { return false; }
}

// The Landing Page JSON for one project item: its own (`landingPageJson`), else
// the landing_page section whose slug or product names it, else the only
// section when the bundle has one project.
function landingPageFor(item, sections, projectCount) {
  const own = item.landingPageJson ?? (item.details ?? {}).landingPageJson;
  if (own && typeof own === 'object') return own;
  const pageOf = s => (s.page && typeof s.page === 'object') ? s.page : (({ import_type, product, ...rest }) => rest)(s);
  const slug = String(item.slug ?? '').trim();
  const name = String(item.projectName ?? '').trim().toLowerCase();
  const hit = sections.find(s => slug && (s.slug === slug || pageOf(s).slug === slug))
           ?? sections.find(s => name && String(s.product ?? '').trim().toLowerCase() === name)
           ?? (projectCount === 1 && sections.length === 1 ? sections[0] : null);
  return hit ? pageOf(hit) : null;
}

// Create the project's landing page (api/landing-page.php: frenikadevon's
// landing-api.php, then Projects.landingPage and the campaign links). A page
// already on frenikadevon is kept, never overwritten. Returns { note } or { warning }.
async function syncLandingPage(item, projectID, page) {
  try {
    const res  = await fetch('/api/landing-page.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: projectID, page, fromImport: true }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) {
      return { warning: `${item.projectName}: landing page not created (${data.error || `HTTP ${res.status}`})` };
    }
    if (data.image && !data.image.ok) {
      return { warning: `${item.projectName}: the landing page is up at ${data.url}, but the project's image was not sent to it (${data.image.error}). Open the project and Save to retry.` };
    }
    return { note: data.existed
      ? `Landing page already on frenikadevon, kept as it is (edit it in landing-admin): ${data.url}.`
      : `Landing page created: ${data.url}.` };
  } catch (err) {
    return { warning: `${item.projectName}: landing page not created (${err.message})` };
  }
}

// POST the item to api/registry-import.php; returns readable warning strings.
async function syncRegistryFields(item, projectID) {
  try {
    const res  = await fetch('/api/registry-import.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: projectID, item }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.ok === false) return [`channel/platforms not saved (${data.reason || data.error || 'HTTP ' + res.status})`];
    return (data.warnings || []).map(w => w.message + (w.suggestion && !w.message.includes(w.suggestion) ? ` (did you mean "${w.suggestion}"?)` : ''));
  } catch (err) {
    return [`channel/platforms not saved (${err.message})`];
  }
}

// Send a project's blog posts to api/blog-sync.php, which creates them on the
// blog (lib/blog-link.php). The puzzle skill writes `blogPosts` (a list of
// {type, post}: craft / launch / tips / evergreen); an older bundle's single
// `blogPost` is sent as the tips post. Returns null when the item has none,
// else { scheduled: ['Label: when', ...], warning? }.
async function syncBlogPost(item, projectID) {
  const details = item.details ?? {};
  let posts = item.blogPosts ?? details.blogPosts ?? null;
  const single = item.blogPost ?? details.blogPost ?? null;
  if (!Array.isArray(posts) || !posts.length) {
    posts = (single && typeof single === 'object' && !Array.isArray(single)) ? [{ type: 'tips', post: single }] : null;
  }
  if (!posts) return null;
  try {
    const res  = await fetch('/api/blog-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ projectId: projectID, posts }),
    });
    const data = await res.json().catch(() => ({ ok: false, error: `HTTP ${res.status}` }));
    const scheduled = (data.posts || []).filter(p => p.created).map(p => `${p.label} ${p.publishAt ?? ''}`.trim());
    const problems  = [...(data.warnings || [])];
    if (!data.ok) problems.push(data.error || 'unknown error');
    return {
      scheduled,
      warning: problems.length ? `${item.projectName}: blog posts - ${problems.join('; ')}. Anything not created is kept on the project and retried on the next Save.` : null,
    };
  } catch (err) {
    return { warning: `${item.projectName}: blog posts not created (${err.message}) — retried on the project's next Save.` };
  }
}

// Store the project's Patreon post copy (`patreonPosts`, written by the puzzle
// skill: coming_soon / sneak_peek / sale / review) through api/patreon-posts.php.
// Returns a warning string on failure or skipped posts, null otherwise.
// Store the project's launch email copy (`emails`: teaser / launch, written by
// the puzzle skill) through api/project-emails.php. Same shape and posture as
// syncPatreonPosts() below: a warning string, or null.
async function syncProjectEmails(item, projectID) {
  const emails = item.emails ?? (item.details ?? {}).emails ?? null;
  if (!emails || typeof emails !== 'object' || Object.keys(emails).length === 0) return null;
  try {
    const res  = await fetch(`/api/project-emails.php?projectId=${projectID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ emails }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return `${item.projectName}: emails not saved (${data.detail || data.error || `HTTP ${res.status}`}).`;
    if (data.warnings && data.warnings.length) return `${item.projectName}: emails - ${data.warnings.join('; ')}.`;
    return null;
  } catch (err) {
    return `${item.projectName}: emails not saved (${err.message}).`;
  }
}

// A `launch_posts` section: { slug, launchPosts: [...] } for a project that is
// already here. Returns { saved: name | null, warning: string | null }.
async function syncLaunchSection(section) {
  const slug = String(section.slug ?? '').trim();
  if (!slug) return { saved: null, warning: 'Launch posts: the section has no "slug", so the project is unknown.' };
  try {
    const res = await fetch(`/api/projects.php?slug=${encodeURIComponent(slug)}`);
    const project = res.ok ? await res.json() : null;
    if (!project?.projectID) return { saved: null, warning: `Launch posts: ${res.ok || res.status === 404 ? `no project has the slug "${slug}"` : `HTTP ${res.status}`}.` };
    const posts = section.launchPosts ?? section.posts;
    if (!Array.isArray(posts) || !posts.length) return { saved: null, warning: `${project.projectName}: the launch_posts section has no posts.` };
    const warning = await syncLaunchPosts({ projectName: project.projectName, launchPosts: posts }, project.projectID);
    return { saved: warning && warning.includes('not saved') ? null : project.projectName, warning };
  } catch (err) {
    return { saved: null, warning: `Launch posts not saved (${err.message}).` };
  }
}

// Store the project's Instagram launch captions (`launchPosts`: coming_soon /
// available_now / last_call) through api/launch-posts.php. Same shape and
// posture as syncProjectEmails() above: a warning string, or null.
async function syncLaunchPosts(item, projectID) {
  const posts = item.launchPosts ?? (item.details ?? {}).launchPosts ?? null;
  if (!posts || typeof posts !== 'object' || Object.keys(posts).length === 0) return null;
  try {
    const res  = await fetch(`/api/launch-posts.php?projectId=${projectID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ posts }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return `${item.projectName}: launch posts not saved (${data.error || `HTTP ${res.status}`}).`;
    if (data.warnings && data.warnings.length) return `${item.projectName}: launch posts - ${data.warnings.join('; ')}.`;
    return null;
  } catch (err) {
    return `${item.projectName}: launch posts not saved (${err.message}).`;
  }
}

async function syncPatreonPosts(item, projectID) {
  const posts = item.patreonPosts ?? (item.details ?? {}).patreonPosts ?? null;
  if (!posts || typeof posts !== 'object' || Object.keys(posts).length === 0) return null;
  try {
    const res  = await fetch(`/api/patreon-posts.php?projectId=${projectID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ posts }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) return `${item.projectName}: Patreon posts not saved (${data.detail || data.error || `HTTP ${res.status}`}).`;
    if (data.warnings && data.warnings.length) return `${item.projectName}: Patreon posts - ${data.warnings.join('; ')}.`;
    return null;
  } catch (err) {
    return `${item.projectName}: Patreon posts not saved (${err.message}).`;
  }
}

// Upsert the project's Important Dates (Patreon Coming Soon / live / removal,
// blog post, the two emails, plus any custom key the skill sends). Accepts the
// dates nested under "importantDates" or inside "details". Returns a warning
// string on failure, null otherwise.
async function syncImportantDates(item, projectID) {
  const details = item.details ?? {};
  const dates   = item.importantDates ?? details.importantDates ?? null;
  if (!dates || typeof dates !== 'object') return null;
  if (Object.keys(dates).length === 0) return null;

  try {
    const res = await fetch(`/api/project-dates.php?projectId=${projectID}`, {
      method:  'PUT',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({ dates }),
    });
    const d = await res.json().catch(() => ({}));
    // Saving the dates also moves an Instagram launch post already scheduled.
    const launch = d.launchPosts?.warnings ?? [];
    if (res.ok) return launch.length ? `${item.projectName}: ${launch.join(' ')}` : null;
    return `${item.projectName}: important dates not saved (${d.detail || d.error || `HTTP ${res.status}`}).`;
  } catch (err) {
    return `${item.projectName}: important dates not saved (${err.message}).`;
  }
}

// Mirror an imported elimination puzzle into the Puzzles DB (puzzles.frenikadevon.com).
// Also carries the solver-facing content the puzzle skill generates: the per-clue
// hints (stored as the puzzle's notes), the completion note and the completion
// code that unlocks it. Elimination puzzles always request feedback.
// Returns { puzzle: 'n/a' | 'created' | 'skipped' | 'failed', reason? }.
async function syncPuzzle(item) {
  const details = item.details ?? item; // details may be nested or flat, as in importOne
  const productType = canonicalProductType(details.productType);
  if (!PUZZLE_PRODUCT_TYPES.includes(productType)) return { puzzle: 'n/a' };
  // An Online Puzzle is never put in the Puzzle Vault: its case is authored in
  // the Desk admin, which makes the vault row for its code itself.
  if (DESK_PRODUCT_TYPES.includes(productType) && !COMBO_PRODUCT_TYPES.includes(productType)) {
    return { puzzle: 'n/a', desk: true, code: String(details.accessCode ?? '').trim().toUpperCase() };
  }
  // A Combo Puzzle is seeded into the Vault (its printable half, by accessCode)
  // and ALSO has a Desk case, under its own deskCode, authored in the Desk admin.
  const desk = COMBO_PRODUCT_TYPES.includes(productType)
    ? { desk: true, combo: true, code: String(details.deskCode ?? '').trim().toUpperCase() }
    : {};

  try {
    const res = await fetch('/api/puzzle-sync.php', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify({
        productType,
        projectName:     item.projectName.trim(),
        accessCode:      details.accessCode     ?? null,
        theme:           details.theme          ?? null,
        // The vault copy — never the blurb (see puzzleVaultCopy()).
        vaultDescription:    details.vaultDescription ?? null,
        vaultInstruction:    details.vaultInstruction ?? null,
        vaultHints:          Array.isArray(details.vaultHints) ? details.vaultHints
                           : Array.isArray(details.hints) ? details.hints : [],
        vaultCompletionNote: details.vaultCompletionNote ?? details.completionNote ?? null,
        completionCode:  details.completionCode ?? details.solutionCode ?? null,
        requestFeedback: details.requestFeedback ?? true,
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok)     return { puzzle: 'failed',  reason: data.detail || data.error || `HTTP ${res.status}`, ...desk };
    if (data.synced) return { puzzle: 'created', hints: data.hints || 0, ...desk };
    return { puzzle: 'skipped', reason: data.reason, ...desk };
  } catch (err) {
    return { puzzle: 'failed', reason: err.message, ...desk };
  }
}

function navigateToEdit() {
  if (currentProject) window.location.href = `project-form.php?id=${currentProject.projectID}`;
}

function getFilters() {
  return {
    search: document.getElementById('searchInput').value.trim(),
    option: document.getElementById('themeFilter').value,
  };
}

document.addEventListener('DOMContentLoaded', () => {
  const qs     = new URLSearchParams(location.search);
  archivedView = qs.get('archived') === '1';
  iceboxView   = qs.get('icebox') === '1';
  if (archivedView) {
    document.getElementById('archiveBanner').style.display = 'flex';
    const title = document.querySelector('.results-title');
    if (title) title.textContent = 'Archived Projects';
  } else if (iceboxView) {
    document.getElementById('iceboxBanner').style.display = 'flex';
    const title = document.querySelector('.results-title');
    if (title) title.textContent = 'Icebox';
  }

  loadThemeFilter();
  loadProjects();

  // Delegated, because the headers are static markup in index.php while the
  // rows are not — one listener on the row of <th>s outlives every re-render.
  document.querySelectorAll('#projectsTable th[data-sort]').forEach(th => {
    th.addEventListener('click', () => onSortHeaderClick(th));
    th.addEventListener('keydown', e => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onSortHeaderClick(th); }
    });
    th.tabIndex = 0;
    th.setAttribute('role', 'button');
    th.setAttribute('aria-sort', 'none');
  });

  // Debounced: typing a name used to send one full list query per keystroke,
  // all running at once on the server. Now it waits for a pause in typing.
  let searchTimer = null;
  document.getElementById('searchInput').addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      const { search, option } = getFilters();
      loadProjects(search, option);
    }, 300);
  });

  document.getElementById('themeFilter').addEventListener('change', () => {
    const { search, option } = getFilters();
    loadProjects(search, option);
  });

  document.getElementById('clearBtn').addEventListener('click', () => {
    document.getElementById('searchInput').value = '';
    document.getElementById('themeFilter').value = '';
    loadProjects();
  });

  document.getElementById('viewSummaryBtn').addEventListener('click', showSummaryView);
  document.getElementById('modalBackBtn').addEventListener('click', showActionView);
  document.getElementById('closeModal').addEventListener('click', closeModal);
  document.getElementById('editBtn').addEventListener('click', navigateToEdit);
  document.getElementById('editFromSummaryBtn').addEventListener('click', navigateToEdit);
  document.getElementById('copyBtn').addEventListener('click', copyDetails);

  document.querySelectorAll('.summary-copy-pretty').forEach(btn => {
    btn.addEventListener('click', () => copyPrettyLink(btn));
  });

  document.getElementById('projectModal').addEventListener('click', e => {
    if (e.target === document.getElementById('projectModal')) closeModal();
  });

  // ── Import from JSON ──────────────────────────────────────────────────────
  document.getElementById('importBtn').addEventListener('click', openImportModal);
  document.getElementById('closeImportModal').addEventListener('click', closeImportModal);
  document.getElementById('importSubmitBtn').addEventListener('click', importProject);
  document.getElementById('importChooseFileBtn').addEventListener('click', () => {
    document.getElementById('importFileInput').click();
  });
  // Several files (Project Data.json + Landing Page.json, say) are joined into
  // one bundle array; importProject() tags each piece.
  document.getElementById('importFileInput').addEventListener('change', async function () {
    const files = Array.from(this.files || []);
    this.value = '';
    if (!files.length) return;
    const box = document.getElementById('importJsonInput');
    try {
      const texts = await Promise.all(files.map(f => f.text()));
      if (texts.length === 1) { box.value = texts[0]; return; }
      const parts = texts.map((t, i) => {
        try { return JSON.parse(t); }
        catch (err) { throw new Error(`${files[i].name}: ${err.message}`); }
      });
      box.value = JSON.stringify(parts.flatMap(p => Array.isArray(p) ? p : [p]), null, 2);
    } catch (err) {
      showToast('Could not read file: ' + err.message, 'error');
    }
  });
  document.getElementById('importModal').addEventListener('click', e => {
    if (e.target === document.getElementById('importModal')) closeImportModal();
  });

  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') { closeModal(); closeImportModal(); }
  });

  document.getElementById('logoutBtn').addEventListener('click', async () => {
    await fetch('/api/auth.php?action=logout', { method: 'POST' });
    window.location.href = '/login.html';
  });
});
