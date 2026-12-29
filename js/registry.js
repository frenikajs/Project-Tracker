// ============================================================
// Registry page — brands, channels, platforms, accounts, aliases, product-type
// defaults, seasons and holidays, and the Health list. docs/Registry_Spec.md §6.
// Talks only to api/registry.php. js/csrf.js (loaded first) adds the CSRF
// header to every write.
// ============================================================

const API = '/api/registry.php';
let R = null;                       // the last resource=all answer
let EG = null;                      // the last resource=events-giveaways answer
let healthRows = [];
let seasonYear = new Date().getFullYear();

const LABELS = {
  frontDoorStatus: { live: 'Live', building: 'Building', open_decision: 'Open decision' },
  lifecycle: { active: 'Active', dormant: 'Dormant', planned: 'Planned' },
  kind: { sales: 'Sales', membership: 'Membership', social: 'Social', email: 'Email', owned_media: 'Owned media', event: 'Event' },
  automation: { auto: 'Automated', manual: 'Manual', none: 'None' },
  status: { active: 'Active', planned: 'Planned', pending_rename: 'Pending rename', inactive: 'Inactive' },
  spine: { early_access: 'Early access (Patreon first)', teaser_only: 'Teaser → launch → sustain', evergreen: 'Evergreen', none: 'None' },
  engine: { recurring: 'Recurring', high_ticket: 'High ticket', catalog: 'Catalog' },
  role: { early_access: 'Early access', launch: 'Launch', sustain: 'Sustain', sale: 'Sale' },
  rangeRule: { none: 'No dates (Anytime)', fixed: 'Fixed range', around_holidays: 'Around its holidays', manual: 'Entered each year' },
  dateRule: { fixed: 'Fixed date', nth_weekday: 'Nth weekday of a month', easter: 'Easter Sunday', offset: 'Days after another holiday', manual: 'Entered each year' },
};
const MONTHS = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const NTH = { 1: '1st', 2: '2nd', 3: '3rd', 4: '4th', 5: 'Last' };

// ── Plumbing ──────────────────────────────────────────────────────────────────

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
    if ([502, 503, 504, 508].includes(res.status)) {
      throw new Error(`The server is busy (HTTP ${res.status}) and gave no answer, so a change may not have been saved. Reload to check.`);
    }
    if (body.trimStart().startsWith('<')) throw new Error('api/registry.php is missing on the server - upload it, then reload.');
    throw new Error(`api/registry.php returned a non-JSON response (HTTP ${res.status}).`);
  }
  let data;
  try { data = JSON.parse(body); } catch (err) { throw new Error('api/registry.php returned malformed JSON.'); }
  if (!res.ok) {
    const extra = data.hint ? ` ${data.hint}` : (data.detail ? ` (${data.detail})` : '');
    throw new Error((data.error || `HTTP ${res.status}`) + extra);
  }
  return data;
}

function post(action, body) {
  return apiJson(`${API}?action=${encodeURIComponent(action)}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body || {}),
  });
}

function escapeHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function showToast(message, type = 'info') {
  const toast = document.getElementById('toast');
  toast.textContent = message;
  toast.className = `toast toast-${type} show`;
  setTimeout(() => toast.classList.remove('show'), 4500);
}

function fmtDate(d) {
  if (!d) return '';
  const [y, m, day] = d.split('-').map(Number);
  return `${MONTHS[m]} ${day}, ${y}`;
}

function byId(list, key, id) {
  return list.find(x => Number(x[key]) === Number(id)) || null;
}

function aliasesFor(type, id) {
  return (R.aliases || []).filter(a => a.entityType === type && Number(a.entityID) === Number(id));
}

// ── The form modal ────────────────────────────────────────────────────────────
//
// fields: [{ name, label, type: text|number|select|checkbox|textarea|date|rows,
//            options: [[value, label]], hint, show: values => bool, required }]

let modalSave = null;
let modalGen = 0;                   // bumped by every openForm, so a save that opens another form keeps it open

function openForm(title, fields, values, onSave, saveLabel = 'Save') {
  modalGen++;
  document.getElementById('regModalTitle').textContent = title;
  document.getElementById('regModalSave').textContent = saveLabel;
  document.getElementById('regModalSave').hidden = false;       // openInfo() hides it
  document.getElementById('regModalCancel').textContent = 'Cancel';
  const body = document.getElementById('regModalBody');
  body.innerHTML = fields.map(f => fieldHtml(f, values)).join('');
  modalSave = onSave;
  const refresh = () => {
    const v = readForm(fields);
    fields.forEach(f => {
      if (!f.show) return;
      const el = body.querySelector(`[data-field="${f.name}"]`);
      if (el) el.hidden = !f.show(v);
    });
    updateActionRules();
  };
  // Assigned, not added: the body is reused by every form, and a listener left
  // over from an earlier one would apply its own show rules to this one (the
  // account form's channelID rule hid the giveaway form's Channel).
  body.onchange = refresh;
  refresh();
  document.getElementById('regModal').style.display = 'flex';
  const first = body.querySelector('input, select, textarea');
  if (first) first.focus();
}

// The same dialog as a read-only panel: no Save, and Cancel reads Close.
// Returns the generation, so a caller that fills it in later can tell whether
// another dialog has opened since (infoHtml() then does nothing).
function openInfo(title, html) {
  const gen = ++modalGen;
  modalSave = null;
  document.getElementById('regModalTitle').textContent = title;
  document.getElementById('regModalSave').hidden = true;
  document.getElementById('regModalCancel').textContent = 'Close';
  const body = document.getElementById('regModalBody');
  body.onchange = null;
  body.innerHTML = html;
  document.getElementById('regModal').style.display = 'flex';
  return gen;
}
function infoHtml(gen, html) {
  if (gen !== modalGen || document.getElementById('regModal').style.display === 'none') return;
  document.getElementById('regModalBody').innerHTML = html;
}

function fieldHtml(f, values) {
  const v = values[f.name];
  const id = `rf_${f.name}`;
  const hint = f.hint ? `<p class="form-hint">${f.hint}</p>` : '';
  let input;
  if (f.type === 'select') {
    input = `<select class="form-input form-select" id="${id}" name="${f.name}">`
      + f.options.map(([ov, ol]) => `<option value="${escapeHtml(ov)}" ${String(ov) === String(v ?? '') ? 'selected' : ''}>${escapeHtml(ol)}</option>`).join('')
      + '</select>';
  } else if (f.type === 'checkbox') {
    return `<div class="form-group" data-field="${f.name}"><label class="reg-check"><input type="checkbox" id="${id}" name="${f.name}" ${v && Number(v) !== 0 ? 'checked' : ''}> ${escapeHtml(f.label)}</label>${hint}</div>`;
  } else if (f.type === 'textarea') {
    input = `<textarea class="form-input form-textarea" id="${id}" name="${f.name}" rows="3" ${f.maxLength ? `maxlength="${f.maxLength}"` : ''}>${escapeHtml(v ?? '')}</textarea>`;
  } else if (f.type === 'rows') {
    // A list of {platformID, role} rows (type default platforms). The spec is
    // registered here, not only in rowHtml(), or "+ Add" on an empty list (a
    // giveaway with no entry actions yet) finds no spec and does nothing.
    rowSpecs[f.name] = f;
    const rows = (v || []).map(r => rowHtml(f, r)).join('');
    return `<div class="form-group" data-field="${f.name}"><span class="form-label">${escapeHtml(f.label)}</span>
      <div class="reg-rows" id="${id}">${rows}</div>
      <button type="button" class="btn btn-secondary btn-sm" onclick="addRow('${f.name}')">+ Add</button>${hint}</div>`;
  } else {
    const type = f.type || 'text';
    input = `<input class="form-input" type="${type}" id="${id}" name="${f.name}" value="${escapeHtml(v ?? '')}" ${f.required ? 'required' : ''} ${f.readonly ? 'readonly' : ''} ${f.min !== undefined ? `min="${f.min}"` : ''} ${f.max !== undefined ? `max="${f.max}"` : ''}>`;
  }
  return `<div class="form-group" data-field="${f.name}"><label class="form-label" for="${id}">${escapeHtml(f.label)}</label>${input}${hint}</div>`;
}

const rowSpecs = {};
function rowHtml(f, r) {
  rowSpecs[f.name] = f;
  if (f.rowKind === 'actions') return actionRowHtml(r);
  if (f.rowKind === 'prizes') return prizeRowHtml(f, r);
  return `<div class="reg-row">
    <select class="form-input form-select" data-k="platformID" data-num="1">${f.platformOptions.map(([ov, ol]) => `<option value="${ov}" ${Number(ov) === Number(r.platformID) ? 'selected' : ''}>${escapeHtml(ol)}</option>`).join('')}</select>
    <select class="form-input form-select" data-k="role">${Object.entries(LABELS.role).map(([ov, ol]) => `<option value="${ov}" ${ov === r.role ? 'selected' : ''}>${ol}</option>`).join('')}</select>
    <button type="button" class="btn btn-secondary btn-sm" onclick="this.parentElement.remove()" aria-label="Remove">✕</button>
  </div>`;
}

function addRow(name) {
  const f = rowSpecs[name];
  if (f.rowKind === 'actions' && !(EG?.socialPlatforms || []).length) {
    showToast('There is no active Social platform in the registry to host an entry action. Add one under Platforms first.', 'error');
    return;
  }
  const blank = f.rowKind === 'actions' ? { platformID: EG?.socialPlatforms?.[0]?.platformID, action: 'comment', bonusEntries: 1, instruction: '', url: '' }
    : f.rowKind === 'prizes' ? { projectID: '' }
    : { platformID: f.platformOptions[0]?.[0], role: 'launch' };
  document.getElementById(`rf_${name}`).insertAdjacentHTML('beforeend', rowHtml(f, blank));
  updateActionRules();
}

// One prize product. A saved product that is no longer offered (iced since)
// stays as its own option, so opening the form can't quietly swap the prize.
function prizeRowHtml(f, r) {
  const opts = f.productOptions.slice();
  if (r.projectID && !opts.some(([id]) => Number(id) === Number(r.projectID))) opts.push([r.projectID, r.projectName || `Project ${r.projectID}`]);
  return `<div class="reg-row reg-row-prize">
    <select class="form-input form-select" data-k="projectID" data-num="1" aria-label="Prize product">
      <option value="">— Pick a product —</option>${opts.map(([ov, ol]) => `<option value="${ov}" ${Number(ov) === Number(r.projectID) ? 'selected' : ''}>${escapeHtml(ol)}</option>`).join('')}</select>
    <button type="button" class="btn btn-secondary btn-sm" onclick="this.parentElement.remove()" aria-label="Remove">✕</button>
  </div>`;
}

// One giveaway entry action: host platform, action, bonus entries, exact wording,
// and the platform's rule for it (from config/giveaways.php), updated as it changes.
const ACTION_LABELS = { comment: 'Comment', tag_friend: 'Tag a friend', share: 'Share', like: 'Like', follow: 'Follow' };
function actionRowHtml(r) {
  const plats = (EG?.socialPlatforms || []).map(p => `<option value="${p.platformID}" data-slug="${escapeHtml(p.slug)}" ${Number(p.platformID) === Number(r.platformID) ? 'selected' : ''}>${escapeHtml(p.name)}</option>`).join('');
  const acts = Object.entries(ACTION_LABELS).map(([k, l]) => `<option value="${k}" ${k === r.action ? 'selected' : ''}>${l}</option>`).join('');
  return `<div class="reg-row reg-row-action">
    <select class="form-input form-select" data-k="platformID" data-num="1" aria-label="Platform">${plats}</select>
    <select class="form-input form-select" data-k="action" aria-label="Action">${acts}</select>
    <input class="form-input" type="number" min="1" max="20" data-k="bonusEntries" data-num="1" value="${Number(r.bonusEntries) || 1}" aria-label="Bonus entries" title="Bonus entries">
    <button type="button" class="btn btn-secondary btn-sm" onclick="this.parentElement.remove()" aria-label="Remove">✕</button>
    <input class="form-input reg-action-instr" type="text" data-k="instruction" value="${escapeHtml(r.instruction || '')}" placeholder="Exact wording, e.g. Tag a friend in the comments" aria-label="Instruction">
    <input class="form-input reg-action-instr" type="url" data-k="url" value="${escapeHtml(r.url || '')}" placeholder="Link to the post or profile, e.g. https://www.instagram.com/p/…" aria-label="Link" title="The giveaway page shows Go to <platform> with this link">
    <span class="reg-action-rule" data-rule></span>
  </div>`;
}
function actionRule(slug, action) {
  const row = EG?.rules?.matrix?.[slug];
  if (!row) return 'not_host';
  return row[action] || 'not_allowed';
}
const RULE_TEXT = { allowed: '', verify: 'Unverified on this platform: check its rules first.',
  not_allowed: 'Not allowed on this platform: it will be flagged and never used.', not_host: 'Not a giveaway host platform.' };
function updateActionRules() {
  document.querySelectorAll('#regModalBody .reg-row-action').forEach(row => {
    const sel = row.querySelector('[data-k="platformID"]');
    const slug = sel.selectedOptions[0]?.dataset.slug || '';
    const rule = actionRule(slug, row.querySelector('[data-k="action"]').value);
    const el = row.querySelector('[data-rule]');
    el.textContent = RULE_TEXT[rule] || '';
    el.className = 'reg-action-rule ' + (rule === 'allowed' ? '' : rule === 'verify' ? 'reg-warn-text' : 'reg-error');
  });
}

function readForm(fields) {
  const out = {};
  fields.forEach(f => {
    const el = document.getElementById(`rf_${f.name}`);
    if (!el) return;
    if (f.type === 'checkbox') out[f.name] = el.checked ? 1 : 0;
    else if (f.type === 'rows') {
      // Every [data-k] control in a row becomes a key; data-num ones are numbers.
      out[f.name] = [...el.querySelectorAll('.reg-row')].map(row => {
        const o = {};
        row.querySelectorAll('[data-k]').forEach(c => { o[c.dataset.k] = c.dataset.num ? Number(c.value) : c.value; });
        return o;
      });
    } else out[f.name] = el.value.trim() === '' ? null : el.value.trim();
  });
  return out;
}

let modalFields = [];
function closeModal() {
  document.getElementById('regModal').style.display = 'none';
  modalSave = null;
}

// ── Loading ───────────────────────────────────────────────────────────────────

async function load() {
  try {
    const egReq = apiJson(`${API}?resource=events-giveaways`).catch(err => ({ error: err.message }));
    R = await apiJson(`${API}?resource=all`);
    EG = await egReq;
  } catch (err) {
    document.getElementById('regLoading').innerHTML = `<p class="reg-error">${escapeHtml(err.message)}</p>`;
    return;
  }
  document.getElementById('regLoading').style.display = 'none';
  const banner = document.getElementById('regSchemaBanner');
  if (R.schemaHint) {
    banner.hidden = false;
    banner.innerHTML = `${escapeHtml(R.schemaHint)} <a href="diagnostics.php">Open Diagnostics</a>`;
  } else banner.hidden = true;
  renderBrands();
  renderPlatforms();
  renderTypes();
  renderSeasons();
  renderEvents();
  renderGiveaways();
  loadPlan();
  loadHealth();
}

async function loadHealth() {
  try {
    healthRows = (await apiJson(`${API}?resource=health&fresh=1`)).health || [];
  } catch (err) {
    healthRows = [{ severity: 'warn', code: 'health_error', message: err.message, fix: '' }];
  }
  const warn = healthRows.filter(h => h.severity === 'warn').length;
  document.getElementById('regHealthCount').textContent = warn ? `(${warn})` : '';
  renderHealth();
}

async function saveAndReload(action, body, okMessage) {
  const res = await post(action, body);
  await load();
  if (res.renamed) {
    showRenamePanel(res.renamed);
  } else if (okMessage) showToast(okMessage, 'success');
  return res;
}

function showRenamePanel(r) {
  openForm('Renamed — apps that store the old name', [], {}, async () => {}, 'OK');
  document.getElementById('regModalBody').innerHTML =
    `<p>"${escapeHtml(r.from)}" is now "${escapeHtml(r.to)}". These store the name as text and need updating by hand:</p>
     <ul class="reg-list">${r.consumers.map(c => `<li>${escapeHtml(c)}</li>`).join('')}</ul>`;
}

// ── Aliases (shared) ──────────────────────────────────────────────────────────

function aliasChips(type, id) {
  const list = aliasesFor(type, id);
  const chips = list.map(a => `<span class="reg-chip" title="${escapeHtml(R.appKeys[a.appKey] || a.appKey)}">
      <span class="reg-chip-key">${escapeHtml(a.appKey)}</span> ${escapeHtml(a.aliasValue)}
      <button type="button" class="reg-chip-x" onclick="deleteAlias(${a.aliasID})" aria-label="Remove alias">×</button></span>`).join('');
  return `<div class="reg-chips">${chips}<button type="button" class="btn btn-secondary btn-sm" onclick="addAlias('${type}', ${Number(id)})">+ Alias</button></div>`;
}

function addAlias(type, id) {
  openForm('Add alias', [
    { name: 'appKey', label: 'Kind', type: 'select', options: Object.entries(R.appKeys) },
    { name: 'aliasValue', label: 'Value', required: true, hint: 'The exact string the other app uses.' },
    { name: 'notes', label: 'Notes' },
  ], { appKey: 'legacy' }, async v => saveAndReload('save_alias', { entityType: type, entityID: id, ...v }, 'Alias added.'));
}

async function deleteAlias(aliasID) {
  if (!await askConfirm('Remove this alias?', { ok: 'Remove', danger: true })) return;
  try { await saveAndReload('delete_alias', { aliasID }, 'Alias removed.'); } catch (e) { showToast(e.message, 'error'); }
}

// ── Brands & Channels ─────────────────────────────────────────────────────────

// Accounts, read-only, for the Brands & Channels tab. They are edited under
// Platforms & Accounts; here they answer "where does this brand/channel post?".
function ownedAccounts(ownerType, id) {
  return (R.accounts || []).filter(a => a.ownerType === ownerType
    && (ownerType === 'umbrella' || Number(ownerType === 'brand' ? a.brandID : a.channelID) === Number(id)));
}
function accountChip(a) {
  const label = escapeHtml(a.handle || a.url || '—');
  const link = a.url ? `<a href="${escapeHtml(a.url)}" target="_blank" rel="noopener">${label}</a>` : label;
  return `<span class="reg-chip reg-acc-chip${a.status === 'active' ? '' : ' reg-inactive'}" title="${escapeHtml(LABELS.status[a.status] || a.status)}">`
    + `<span class="reg-chip-key">${escapeHtml(a.platformName)}</span> ${link}</span>`;
}
// Only the accounts a channel has to itself. Those it shares are listed once, on
// its brand's card or the umbrella's, so one Instagram never looks like several.
// (The feed still gives each channel its inherited accounts; the apps need them.)
function channelAccountsHtml(c) {
  const key = a => `${a.platformID}|${String(a.handle || a.url || '').trim().toLowerCase()}`;
  const shared = new Set(ownedAccounts('brand', c.brandID).concat(ownedAccounts('umbrella', 0)).map(key));
  const chips = ownedAccounts('channel', c.channelID).filter(a => !shared.has(key(a))).map(accountChip);
  return chips.length ? `<div class="reg-chips"><span class="reg-muted">Only this channel:</span> ${chips.join('')}</div>` : '';
}
function ownerAccountsHtml(ownerType, id) {
  const chips = ownedAccounts(ownerType, id).map(accountChip);
  const label = ownerType === 'umbrella' ? 'Accounts shared by every brand:' : 'Accounts shared by its channels:';
  return `<div class="reg-chips"><span class="reg-muted">${label}</span> ${chips.join('') || '<span class="reg-muted">none</span>'}
    <button class="btn btn-secondary btn-sm" onclick="selectTab('platforms')">Edit under Platforms</button></div>`;
}

function renderBrands() {
  const el = document.getElementById('panel-brands');
  const brands = R.brands || [];
  const siteLink = url => `<a href="${escapeHtml(url)}" target="_blank" rel="noopener">${escapeHtml(url)}</a>`;
  const umbrella = `<div class="reg-card reg-umbrella">
      <div class="reg-card-head"><h2>${escapeHtml(R.umbrella)} <span class="reg-muted">(umbrella — not a brand)</span></h2>
        <button class="btn btn-secondary btn-sm" onclick="editUmbrella()">Edit umbrella</button></div>
      <p class="reg-muted">Website: ${R.umbrellaWebsite ? siteLink(R.umbrellaWebsite) : 'none yet'}</p>
      ${aliasChips('umbrella', 0)}
      ${ownerAccountsHtml('umbrella', 0)}</div>`;
  const cards = brands.map(b => {
    const chans = (R.channels || []).filter(c => Number(c.brandID) === Number(b.brandID));
    const rows = chans.map(c => `<tr class="${Number(c.isActive) ? '' : 'reg-inactive'}">
        <td><strong>${escapeHtml(c.name)}</strong><div class="reg-muted">${escapeHtml(c.slug)}</div></td>
        <td>${c.website && c.website !== b.website ? siteLink(c.website) : '<span class="reg-muted">—</span>'}</td>
        <td>${escapeHtml(c.frontDoorName || '—')}${c.frontDoorUrl ? `<div><a href="${escapeHtml(c.frontDoorUrl)}" target="_blank" rel="noopener">${escapeHtml(c.frontDoorUrl)}</a></div>` : ''}</td>
        <td><span class="reg-pill reg-fd-${c.frontDoorStatus}">${LABELS.frontDoorStatus[c.frontDoorStatus]}</span></td>
        <td>${LABELS.lifecycle[c.lifecycle]}${c.dormantUntil ? `<div class="reg-muted">until ${escapeHtml(c.dormantUntil)}</div>` : ''}</td>
        <td class="reg-actions"><button class="btn btn-secondary btn-sm" onclick="editChannel(${c.channelID})">Edit</button>
          <button class="btn btn-secondary btn-sm" onclick="deleteChannel(${c.channelID})">Delete</button></td>
      </tr>
      <tr class="reg-subrow"><td colspan="6">${aliasChips('channel', c.channelID)}${channelAccountsHtml(c)}</td></tr>`).join('');
    return `<div class="reg-card ${Number(b.isActive) ? '' : 'reg-inactive'}">
      <div class="reg-card-head"><h2>${escapeHtml(b.name)}</h2>
        <div><button class="btn btn-secondary btn-sm" onclick="editBrand(${b.brandID})">Edit brand</button>
             <button class="btn btn-secondary btn-sm" onclick="editChannel(null, ${b.brandID})">+ Channel</button></div></div>
      <p class="reg-muted">Website: ${b.website ? siteLink(b.website) : 'none yet'}</p>
      ${aliasChips('brand', b.brandID)}
      ${ownerAccountsHtml('brand', b.brandID)}
      <div class="reg-table-wrap"><table class="reg-table">
        <thead><tr><th>Channel</th><th>Own website</th><th>Front door</th><th>Status</th><th>Lifecycle</th><th></th></tr></thead>
        <tbody>${rows || '<tr><td colspan="6" class="reg-muted">No channels yet.</td></tr>'}</tbody></table></div>
    </div>`;
  }).join('');
  el.innerHTML = `<div class="reg-toolbar"><button class="btn btn-primary btn-sm" onclick="editBrand(null)">+ Brand</button></div>` + umbrella + cards;
}

function editUmbrella() {
  openForm(`Edit ${R.umbrella}`, [
    { name: 'website', label: 'Website', type: 'url', hint: 'The umbrella site, e.g. https://frenikadevon.com.' },
  ], { website: R.umbrellaWebsite || '' }, async v => saveAndReload('save_umbrella', v, 'Umbrella saved.'));
}

function editBrand(id) {
  const b = id ? byId(R.brands, 'brandID', id) : { isActive: 1, sortOrder: (R.brands.length + 1) };
  openForm(id ? `Edit ${b.name}` : 'New brand', [
    { name: 'name', label: 'Name', required: true, hint: 'No apostrophes. Other apps match this exactly.' },
    { name: 'slug', label: 'Slug', hint: 'Leave empty to make one from the name.' },
    { name: 'tagline', label: 'Tagline' },
    { name: 'website', label: 'Website', type: 'url', hint: 'The brand\'s own site. Its channels use it unless they have their own.' },
    { name: 'sortOrder', label: 'Order', type: 'number' },
    { name: 'notes', label: 'Notes', type: 'textarea' },
    { name: 'isActive', label: 'Active', type: 'checkbox' },
  ], b, async v => {
    const activeBrands = R.brands.filter(x => Number(x.isActive)).length;
    if (!id && activeBrands >= 3 && !await askConfirm('Freedom Constraint #3: no new brands through Year 2.\n\nCreate a fourth brand anyway?')) return false;
    return saveAndReload('save_brand', { brandID: id, ...v }, 'Brand saved.');
  });
}

function editChannel(id, brandID) {
  const c = id ? byId(R.channels, 'channelID', id) : { brandID, isActive: 1, frontDoorStatus: 'open_decision', lifecycle: 'active' };
  openForm(id ? `Edit ${c.name}` : 'New channel', [
    { name: 'brandID', label: 'Brand', type: 'select', options: R.brands.map(b => [b.brandID, b.name]) },
    { name: 'name', label: 'Name', required: true, hint: 'A product line. No apostrophes.' },
    { name: 'slug', label: 'Slug', hint: 'Leave empty to make one from the name. Must be unique.' },
    { name: 'description', label: 'Description', type: 'textarea' },
    { name: 'website', label: 'Website', type: 'url', hint: 'Only if this channel has its own site. Empty = it uses the brand\'s.' },
    { name: 'frontDoorName', label: 'Front door (the free offer)' },
    { name: 'frontDoorUrl', label: 'Front door link', type: 'url' },
    { name: 'frontDoorStatus', label: 'Front door status', type: 'select', options: Object.entries(LABELS.frontDoorStatus) },
    { name: 'lifecycle', label: 'Lifecycle', type: 'select', options: Object.entries(LABELS.lifecycle), hint: 'Dormant channels stay in every list but raise no warnings.' },
    { name: 'dormantUntil', label: 'Dormant until', show: v => v.lifecycle === 'dormant' },
    { name: 'sortOrder', label: 'Order', type: 'number' },
    { name: 'isActive', label: 'Active', type: 'checkbox', hint: 'Refused while projects that are not Done use it.' },
  ], c, async v => saveAndReload('save_channel', { channelID: id, ...v }, 'Channel saved.'));
}

// Refused by the server while any project, product type, giveaway, account or
// campaign task uses the channel.
async function deleteChannel(id) {
  const c = byId(R.channels, 'channelID', id);
  if (!await askConfirm(`Delete the channel "${c.name}"?\n\nThis can't be undone. Its aliases go with it, and any ideas filed under it stay with no product line.`, { ok: 'Delete', danger: true })) return;
  try { await saveAndReload('delete_channel', { channelID: id }, 'Channel deleted.'); } catch (e) { showToast(e.message, 'error'); }
}

// ── Platforms & Accounts ──────────────────────────────────────────────────────

function renderPlatforms() {
  const el = document.getElementById('panel-platforms');
  const prow = p => `<tr class="${Number(p.isActive) ? '' : 'reg-inactive'}">
      <td><strong>${escapeHtml(p.name)}</strong><div class="reg-muted">${escapeHtml(p.slug)}</div></td>
      <td>${LABELS.kind[p.kind] || p.kind}</td>
      <td>${LABELS.automation[p.automation]}${p.publisher ? `<div class="reg-muted">by ${escapeHtml(p.publisher)}</div>` : ''}</td>
      <td>${p.charLimit ?? ''}</td><td>${Number(p.needsImage) ? 'Yes' : ''}</td>
      <td>${escapeHtml(p.utmSource || '')}${p.utmMedium ? ` / ${escapeHtml(p.utmMedium)}` : ''}</td>
      <td class="reg-actions"><button class="btn btn-secondary btn-sm" onclick="editPlatform(${p.platformID})">Edit</button>
        <button class="btn btn-secondary btn-sm" onclick="editAccount(null, ${p.platformID})">+ Account</button></td></tr>
    ${accountRows(p)}`;
  // The accounts on one platform, each naming the brand, channel or umbrella it belongs to.
  const ownerName = a => a.ownerType === 'umbrella' ? R.umbrella
    : a.ownerType === 'brand' ? (byId(R.brands, 'brandID', a.brandID)?.name || '?') : (byId(R.channels, 'channelID', a.channelID)?.name || '?');
  const ownerKind = { umbrella: 'umbrella', brand: 'brand', channel: 'channel' };
  function accountRows(p) {
    const list = (R.accounts || []).filter(a => Number(a.platformID) === Number(p.platformID));
    if (!list.length) return '';
    const items = list.map(a => `<li class="reg-acc-item">
        <span class="reg-acc-owner"><strong>${escapeHtml(ownerName(a))}</strong> <span class="reg-muted">${ownerKind[a.ownerType] || a.ownerType}</span></span>
        <span class="reg-acc-handle">${escapeHtml(a.handle || '')}${a.url ? ` <a href="${escapeHtml(a.url)}" target="_blank" rel="noopener">${escapeHtml(a.url)}</a>` : ''}${a.notes ? `<div class="reg-muted">${escapeHtml(a.notes)}</div>` : ''}</span>
        <span class="reg-pill reg-acc-${a.status}">${LABELS.status[a.status]}</span>
        <span class="reg-actions"><button class="btn btn-secondary btn-sm" onclick="editAccount(${a.accountID})">Edit</button>
          <button class="btn btn-secondary btn-sm" onclick="deleteAccount(${a.accountID})">Remove</button></span></li>`).join('');
    return `<tr class="reg-subrow"><td colspan="7"><ul class="reg-acc-list">${items}</ul></td></tr>`;
  }
  // One card per group (config/registry.php PLATFORM_GROUPS), in that order.
  // The group is derived from the kind, so changing a platform's kind moves it.
  const groups = R.platformGroups || { all: { label: 'Platforms', kinds: Object.keys(LABELS.kind), blurb: '' } };
  const groupCards = Object.entries(groups).map(([key, g]) => {
    const rows = R.platformGroups ? (R.platforms || []).filter(p => p.group === key) : (R.platforms || []);
    return `<div class="reg-card"><div class="reg-card-head"><h2>${escapeHtml(g.label)}</h2><button class="btn btn-primary btn-sm" onclick="editPlatform(null, '${key}')">+ Platform</button></div>
      <p class="reg-muted">${escapeHtml(g.blurb || '')} A platform with a UTM source is used when campaign links are built. Each platform lists its accounts (handles and public links only, never a token or password); a channel without its own account uses its brand's, then the umbrella's.</p>
      ${rows.length ? `<div class="reg-table-wrap"><table class="reg-table"><thead><tr><th>Platform</th><th>Kind</th><th>Automation</th><th>Char limit</th><th>Needs image</th><th>UTM</th><th></th></tr></thead>
      <tbody>${rows.map(prow).join('')}</tbody></table></div>` : '<p class="reg-muted">None yet.</p>'}</div>`;
  }).join('');
  el.innerHTML = groupCards;
}

function editPlatform(id, group) {
  // A new platform starts with the first kind of the group whose + was pressed.
  const kind = R.platformGroups?.[group]?.kinds?.[0] || 'social';
  const p = id ? byId(R.platforms, 'platformID', id) : { isActive: 1, automation: 'manual', kind };
  openForm(id ? `Edit ${p.name}` : 'New platform', [
    { name: 'name', label: 'Name', required: true },
    { name: 'slug', label: 'Slug', hint: 'Leave empty to make one from the name.' },
    { name: 'kind', label: 'Kind', type: 'select', options: Object.entries(LABELS.kind),
      hint: 'Sets the group: Sales, Membership, Event = Sales Platforms; Social = Social Media; Email, Owned media = Email & Owned Media.' },
    { name: 'automation', label: 'Automation', type: 'select', options: Object.entries(LABELS.automation) },
    { name: 'publisher', label: 'Published by', show: v => v.automation === 'auto', hint: 'content_generator or tracker.' },
    { name: 'charLimit', label: 'Character limit', type: 'number' },
    { name: 'needsImage', label: 'Needs an image', type: 'checkbox' },
    { name: 'utmSource', label: 'UTM source', hint: 'lowercase, e.g. threads. Empty = not used for campaign links.' },
    { name: 'utmMedium', label: 'UTM medium', hint: 'social, email, referral, product…' },
    { name: 'notes', label: 'Notes', type: 'textarea' },
    { name: 'sortOrder', label: 'Order', type: 'number' },
    { name: 'isActive', label: 'Active', type: 'checkbox' },
  ], p, async v => saveAndReload('save_platform', { platformID: id, ...v }, 'Platform saved.'));
}

function editAccount(id, platformID) {
  const a = id ? byId(R.accounts, 'accountID', id) : { ownerType: 'brand', status: 'active', platformID: platformID ?? R.platforms[0]?.platformID };
  const pName = byId(R.platforms, 'platformID', a.platformID)?.name;
  openForm(id ? `Edit ${pName || ''} account` : `New ${pName || ''} account`, [
    { name: 'platformID', label: 'Platform', type: 'select', options: R.platforms.map(p => [p.platformID, p.name]) },
    { name: 'ownerType', label: 'Owner', type: 'select', options: [['umbrella', R.umbrella + ' (umbrella)'], ['brand', 'A brand'], ['channel', 'A channel']] },
    { name: 'brandID', label: 'Brand', type: 'select', options: R.brands.map(b => [b.brandID, b.name]), show: v => v.ownerType === 'brand' },
    { name: 'channelID', label: 'Channel', type: 'select', options: R.channels.map(c => [c.channelID, `${c.name} (${c.brandName})`]), show: v => v.ownerType === 'channel' },
    { name: 'handle', label: 'Handle', hint: 'e.g. @simplycreativeexperiences' },
    { name: 'url', label: 'Link', type: 'url' },
    { name: 'status', label: 'Status', type: 'select', options: Object.entries(LABELS.status) },
    { name: 'notes', label: 'Notes' },
  ], a, async v => saveAndReload('save_account', { accountID: id, ...v }, 'Account saved.'));
}

async function deleteAccount(id) {
  if (!await askConfirm('Remove this account from the registry?', { ok: 'Remove', danger: true })) return;
  try { await saveAndReload('delete_account', { accountID: id }, 'Account removed.'); } catch (e) { showToast(e.message, 'error'); }
}

// ── Product Types ─────────────────────────────────────────────────────────────

function renderTypes() {
  const el = document.getElementById('panel-types');
  const chName = id => byId(R.channels, 'channelID', id)?.name || '';
  const rows = (R.productTypes || []).map(t => {
    if (t.isGroup) {
      return `<tr class="reg-group-row"><td colspan="7"><strong>${escapeHtml(t.typeName)}</strong> <span class="reg-muted">(heading — its types are below)</span></td></tr>`;
    }
    const derived = t.dodProfile ? '' : ' <span class="reg-muted" title="No profile set; derived from the type name">(from name)</span>';
    return `<tr>
      <td>${t.parentName ? '<span class="reg-indent">↳</span> ' : ''}<strong>${escapeHtml(t.typeName)}</strong></td>
      <td>${escapeHtml(R.profiles[t.effectiveProfile] ? t.effectiveProfile : '')}${derived}</td>
      <td>${escapeHtml(LABELS.spine[t.spineVariant] || '')}</td>
      <td>${escapeHtml(LABELS.engine[t.engine] || '')}</td>
      <td>${escapeHtml(chName(t.defaultChannelID))}</td>
      <td>${(t.defaultPlatforms || []).map(d => `${escapeHtml(d.platform)} <span class="reg-muted">(${LABELS.role[d.role]})</span>`).join(', ')}</td>
      <td class="reg-actions"><button class="btn btn-secondary btn-sm" onclick="editType(${t.typeID})">Edit</button></td></tr>`;
  }).join('');
  el.innerHTML = `<div class="reg-card"><div class="reg-card-head"><h2>Product types</h2>
      <a class="btn btn-secondary btn-sm" href="diagnostics.php">Add, rename or nest types (Diagnostics)</a></div>
    <p class="reg-muted">The Definition-of-Done profile is the set of rules a type is graded by before Review and Done.
      A type with no profile is graded by its name exactly as before. The default channel pre-fills a new project's channel.</p>
    <div class="reg-table-wrap"><table class="reg-table"><thead><tr><th>Type</th><th>DoD profile</th><th>Release spine</th><th>Engine</th><th>Default channel</th><th>Default platforms</th><th></th></tr></thead>
    <tbody>${rows}</tbody></table></div></div>`;
}

function editType(id) {
  const t = byId(R.productTypes, 'typeID', id);
  openForm(`Edit ${t.typeName}`, [
    { name: 'dodProfile', label: 'Definition-of-Done profile', type: 'select',
      options: [['', `(from the name: ${t.effectiveProfile})`], ...Object.entries(R.profiles)] },
    { name: 'spineVariant', label: 'Release spine', type: 'select', options: Object.entries(LABELS.spine) },
    { name: 'engine', label: 'Engine', type: 'select', options: [['', '—'], ...Object.entries(LABELS.engine)] },
    { name: 'defaultChannelID', label: 'Default channel', type: 'select', options: [['', '—'], ...R.channels.map(c => [c.channelID, `${c.name} (${c.brandName})`])] },
    { name: 'platforms', label: 'Default platforms', type: 'rows', platformOptions: R.platforms.map(p => [p.platformID, p.name]) },
  ], { ...t, platforms: (t.defaultPlatforms || []).map(d => ({ platformID: d.platformID, role: d.role })) },
  async v => saveAndReload('save_type', { typeID: id, ...v }, 'Type saved.'));
}

// ── Seasons & Holidays ────────────────────────────────────────────────────────

function ruleSummary(s) {
  if (s.rangeRule === 'fixed') return `${MONTHS[s.startMonth]} ${s.startDay} – ${MONTHS[s.endMonth]} ${s.endDay}`;
  if (s.rangeRule === 'around_holidays') return `${s.daysBefore} days before its holidays → ${s.daysAfter} after`;
  return LABELS.rangeRule[s.rangeRule];
}

function holidayRuleSummary(h) {
  if (h.dateRule === 'fixed') return `${MONTHS[h.ruleMonth]} ${h.ruleDay}${Number(h.durationDays) > 1 ? ` for ${h.durationDays} days` : ''}`;
  if (h.dateRule === 'nth_weekday') return `${NTH[h.ruleNth]} ${WEEKDAYS[h.ruleWeekday]} of ${MONTHS[h.ruleMonth]}`;
  if (h.dateRule === 'offset') return `${h.ruleOffsetDays} day(s) after ${h.ruleBaseKey}`;
  return LABELS.dateRule[h.dateRule];
}

function sourceBadge(src) {
  const map = { rule: ['reg-src-rule', 'rule'], manual: ['reg-src-manual', 'entered'], missing: ['reg-src-missing', 'missing'], none: ['reg-src-none', 'no dates'] };
  const [cls, label] = map[src] || ['', src];
  return `<span class="reg-pill ${cls}">${label}</span>`;
}

function renderSeasons() {
  const el = document.getElementById('panel-seasons');
  const cal = (R.calendar || {})[seasonYear] || [];
  const raw = Object.fromEntries((R.seasons || []).map(s => [s.seasonKey, s]));
  const rawH = Object.fromEntries((R.holidays || []).map(h => [h.holidayKey, h]));
  const years = Object.keys(R.calendar || {});
  const rows = cal.map(s => {
    const rs = raw[s.key] || {};
    const hs = s.holidays.map(h => `<li class="${h.outsideSeason ? 'reg-warn-text' : ''}">
        <strong>${escapeHtml(h.name)}</strong>${h.isPeak ? ' <span class="reg-muted">(peak)</span>' : ''}:
        ${h.start ? fmtDate(h.start) + (h.end ? ` – ${fmtDate(h.end)}` : '') : '<em>no date</em>'} ${sourceBadge(h.dateSource)}
        <span class="reg-muted">· ${escapeHtml(holidayRuleSummary(rawH[h.key] || {}))}</span>
        ${h.outsideSeason ? ' <span class="reg-warn-text">outside the season range</span>' : ''}
        <button class="btn btn-secondary btn-sm" onclick="editHoliday(${h.holidayID})">Edit</button>
        <button class="btn btn-secondary btn-sm" onclick="setHolidayDate(${h.holidayID})">Set ${seasonYear} date</button></li>`).join('');
    return `<div class="reg-season ${s.source === 'missing' ? 'reg-season-missing' : ''}">
      <div class="reg-card-head"><h3>${escapeHtml(s.label)} <span class="reg-muted">${escapeHtml(s.key)}</span></h3>
        <div>${s.seasonID ? `<button class="btn btn-secondary btn-sm" onclick="editSeason(${s.seasonID})">Edit</button>` : ''}
          ${s.seasonID && s.source !== 'none' ? `<button class="btn btn-secondary btn-sm" onclick="setSeasonRange(${s.seasonID})">Set ${seasonYear} range</button>` : ''}
          ${s.seasonID && s.source !== 'none' ? `<button class="btn btn-secondary btn-sm" onclick="editHoliday(null, ${s.seasonID})">+ Holiday</button>` : ''}</div></div>
      <div class="reg-season-line">${s.range ? `${fmtDate(s.range.start)} – ${fmtDate(s.range.end)}` : (s.source === 'none' ? 'No dates' : '<em>no range for ' + seasonYear + '</em>')}
        ${sourceBadge(s.source)} <span class="reg-muted">· ${escapeHtml(ruleSummary(rs))}</span></div>
      ${s.leadWindow ? `<div class="reg-muted">List seasonal products between ${fmtDate(s.leadWindow.from)} and ${fmtDate(s.leadWindow.to)}.</div>` : ''}
      ${hs ? `<ul class="reg-holidays">${hs}</ul>` : ''}
    </div>`;
  }).join('');
  el.innerHTML = `<div class="reg-card"><div class="reg-card-head"><h2>Seasons &amp; holidays</h2>
      <div><label class="reg-muted" for="seasonYear">Year</label>
        <select class="form-input form-select reg-inline-select" id="seasonYear">${years.map(y => `<option ${Number(y) === seasonYear ? 'selected' : ''}>${y}</option>`).join('')}</select>
        <button class="btn btn-primary btn-sm" onclick="editSeason(null)">+ Season</button></div></div>
    <p class="reg-muted">A <strong>season</strong> is a date range; projects link to a season (the Season field on the project form).
      A <strong>holiday</strong> is a date inside one season. Dates come from each rule unless one is entered for that year, which always wins.</p>
    ${rows || (R.ready ? '<p class="reg-muted">No seasons yet. Seed the registry from the Health tab.</p>' : '')}
  </div>`;
  document.getElementById('seasonYear').addEventListener('change', e => { seasonYear = Number(e.target.value); renderSeasons(); });
}

function editSeason(id) {
  const s = id ? byId(R.seasons, 'seasonID', id) : { rangeRule: 'fixed', leadWeeksMin: 6, leadWeeksMax: 10, isActive: 1 };
  openForm(id ? `Edit ${s.label}` : 'New season', [
    { name: 'label', label: 'Label', required: true },
    { name: 'seasonKey', label: 'Key', show: () => !id, hint: 'What projects store. Lowercase-hyphenated; cannot change later.' },
    { name: 'rangeRule', label: 'Date range', type: 'select', options: Object.entries(LABELS.rangeRule) },
    { name: 'startMonth', label: 'Starts (month)', type: 'select', options: MONTHS.slice(1).map((m, i) => [i + 1, m]), show: v => v.rangeRule === 'fixed' },
    { name: 'startDay', label: 'Starts (day)', type: 'number', min: 1, max: 31, show: v => v.rangeRule === 'fixed' },
    { name: 'endMonth', label: 'Ends (month)', type: 'select', options: MONTHS.slice(1).map((m, i) => [i + 1, m]), show: v => v.rangeRule === 'fixed' },
    { name: 'endDay', label: 'Ends (day)', type: 'number', min: 1, max: 31, show: v => v.rangeRule === 'fixed', hint: 'An end before the start crosses New Year.' },
    { name: 'daysBefore', label: 'Days before its first holiday', type: 'number', min: 0, show: v => v.rangeRule === 'around_holidays' },
    { name: 'daysAfter', label: 'Days after its last holiday', type: 'number', min: 0, show: v => v.rangeRule === 'around_holidays' },
    { name: 'leadWeeksMin', label: 'List products at least … weeks before the peak', type: 'number', min: 0, max: 52 },
    { name: 'leadWeeksMax', label: '… and at most … weeks before', type: 'number', min: 0, max: 52 },
    { name: 'sortOrder', label: 'Order', type: 'number' },
    { name: 'notes', label: 'Notes', type: 'textarea' },
    { name: 'isActive', label: 'Active', type: 'checkbox' },
  ], s, async v => saveAndReload('save_season', { seasonID: id, ...v }, 'Season saved.'));
}

function editHoliday(id, seasonID) {
  const h = id ? byId(R.holidays, 'holidayID', id) : { seasonID, dateRule: 'fixed', durationDays: 1, isActive: 1, isPeak: 0 };
  const others = (R.holidays || []).filter(x => Number(x.holidayID) !== Number(id)).map(x => [x.holidayKey, x.name]);
  openForm(id ? `Edit ${h.name}` : 'New holiday', [
    { name: 'name', label: 'Name', required: true },
    { name: 'holidayKey', label: 'Key', show: () => !id, hint: 'Lowercase-hyphenated; cannot change later.' },
    { name: 'seasonID', label: 'Season', type: 'select', options: (R.seasons || []).map(s => [s.seasonID, s.label]) },
    { name: 'dateRule', label: 'Date', type: 'select', options: Object.entries(LABELS.dateRule) },
    { name: 'ruleMonth', label: 'Month', type: 'select', options: MONTHS.slice(1).map((m, i) => [i + 1, m]), show: v => v.dateRule === 'fixed' || v.dateRule === 'nth_weekday' },
    { name: 'ruleDay', label: 'Day', type: 'number', min: 1, max: 31, show: v => v.dateRule === 'fixed' },
    { name: 'ruleNth', label: 'Which week', type: 'select', options: Object.entries(NTH), show: v => v.dateRule === 'nth_weekday' },
    { name: 'ruleWeekday', label: 'Weekday', type: 'select', options: WEEKDAYS.map((d, i) => [i, d]), show: v => v.dateRule === 'nth_weekday' },
    { name: 'ruleBaseKey', label: 'Counted from', type: 'select', options: others, show: v => v.dateRule === 'offset' },
    { name: 'ruleOffsetDays', label: 'Days after it', type: 'number', show: v => v.dateRule === 'offset' },
    { name: 'durationDays', label: 'Lasts (days)', type: 'number', min: 1 },
    { name: 'isPeak', label: "The season's main holiday (the listing window counts back from it)", type: 'checkbox' },
    { name: 'sortOrder', label: 'Order', type: 'number' },
    { name: 'isActive', label: 'Active', type: 'checkbox' },
  ], h, async v => saveAndReload('save_holiday', { holidayID: id, ...v }, 'Holiday saved.'));
}

function setSeasonRange(seasonID) {
  const s = byId(R.seasons, 'seasonID', seasonID);
  const cal = ((R.calendar || {})[seasonYear] || []).find(x => Number(x.seasonID) === Number(seasonID));
  openForm(`${s.label}: ${seasonYear} range`, [
    { name: 'startDate', label: 'Starts', type: 'date' },
    { name: 'endDate', label: 'Ends', type: 'date', hint: 'Leave both empty to go back to the rule.' },
  ], { startDate: cal?.range?.source === 'manual' ? cal.range.start : '', endDate: cal?.range?.source === 'manual' ? cal.range.end : '' },
  async v => saveAndReload('set_season_date', { seasonID, year: seasonYear, ...v }, 'Range saved.'));
}

function setHolidayDate(holidayID) {
  const h = byId(R.holidays, 'holidayID', holidayID);
  let cur = null;
  ((R.calendar || {})[seasonYear] || []).forEach(s => s.holidays.forEach(x => { if (Number(x.holidayID) === Number(holidayID)) cur = x; }));
  openForm(`${h.name}: ${seasonYear} date`, [
    { name: 'startDate', label: 'Date (or first day)', type: 'date' },
    { name: 'endDate', label: 'Last day (for a span)', type: 'date', hint: 'Leave the date empty to go back to the rule.' },
  ], { startDate: cur?.dateSource === 'manual' ? cur.start : '', endDate: cur?.dateSource === 'manual' ? (cur.end || '') : '' },
  async v => saveAndReload('set_holiday_date', { holidayID, year: seasonYear, ...v }, 'Date saved.'));
}

// ── Health ────────────────────────────────────────────────────────────────────

// ── Events and giveaways (Registry_Spec.md §4.3, §4.3a, §11, §11a) ─────────

function egFail(panelId) {
  const el = document.getElementById(panelId);
  if (!EG || EG.error) {
    el.innerHTML = `<div class="reg-card"><p class="reg-error">${escapeHtml(EG?.error || 'Could not load.')}</p></div>`;
    return true;
  }
  return false;
}
function fmtRange(a, b) {
  if (!a) return '';
  return b && b !== a ? `${fmtDate(a)} – ${fmtDate(b)}` : fmtDate(a);
}

// A three-month calendar: each day lists what starts, runs or draws on it.
function egCalendar(items) {
  const today = EG.today;
  const first = new Date(today.slice(0, 7) + '-01T12:00:00');
  const months = [0, 1, 2].map(i => new Date(first.getFullYear(), first.getMonth() + i, 1, 12));
  const iso = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  return `<div class="reg-cal">${months.map(m => {
    const days = new Date(m.getFullYear(), m.getMonth() + 1, 0).getDate();
    const lead = m.getDay();
    let cells = '<div class="reg-cal-dow">S</div><div class="reg-cal-dow">M</div><div class="reg-cal-dow">T</div><div class="reg-cal-dow">W</div><div class="reg-cal-dow">T</div><div class="reg-cal-dow">F</div><div class="reg-cal-dow">S</div>';
    cells += '<div></div>'.repeat(lead);
    for (let d = 1; d <= days; d++) {
      const day = iso(new Date(m.getFullYear(), m.getMonth(), d, 12));
      const hits = items.filter(it => day >= it.start && day <= (it.end || it.start));
      const marks = items.filter(it => it.mark && it.mark === day);
      const title = hits.map(h => h.label).concat(marks.map(h => h.markLabel)).join('\n');
      cells += `<div class="reg-cal-day${day === today ? ' reg-cal-today' : ''}${hits.length ? ' reg-cal-busy' : ''}" title="${escapeHtml(title)}">
        <span>${d}</span>${hits.slice(0, 2).map(h => `<i class="reg-cal-bar reg-cal-${h.kind}"></i>`).join('')}${marks.length ? '<b class="reg-cal-mark">★</b>' : ''}</div>`;
    }
    return `<div class="reg-cal-month"><div class="reg-cal-head">${MONTHS[m.getMonth() + 1]} ${m.getFullYear()}</div><div class="reg-cal-grid">${cells}</div></div>`;
  }).join('')}</div>`;
}

function planCell(kind, row) {
  const id = kind === 'event' ? row.eventID : row.giveawayID;
  const made = row.planGeneratedAt
    ? `<span class="reg-pill reg-acc-active" title="Created ${escapeHtml(row.planGeneratedAt)}">Tasks made</span>`
    : `<span class="reg-pill reg-acc-planned">No tasks</span>`;
  const btn = `<button class="btn btn-secondary btn-sm" onclick="makePlan('${kind}', ${id})" title="Create (or re-check) its Priorities tasks; existing ones are skipped">${row.planGeneratedAt ? 'Re-check tasks' : 'Create tasks'}</button>`;
  const copy = row.copyDraftedAt ? '<div class="reg-muted">Copy drafted</div>' : '<div class="reg-muted">Copy not drafted</div>';
  return made + copy + btn;
}

async function makePlan(kind, id) {
  try {
    const r = await post('plan_tasks', { kind, id });
    const p = r.plan || {};
    if (p.created) showToast(`${p.imported} task(s) added to Priorities${p.skipped ? `, ${p.skipped} already there` : ''}.`, 'success');
    else showToast(p.reason || 'The tasks were not created.', 'error');
    await load();
  } catch (e) { showToast(e.message, 'error'); }
}

// After a cancel: list the plan's open Priorities tasks and offer to remove them.
async function offerCloseTasks(kind, id, tasks) {
  if (!tasks || !tasks.length) return;
  const list = tasks.map(t => `• ${t.dueDate || 'no date'}  ${t.title}`).join('\n');
  if (!await askConfirm(`Remove its open tasks? These ${tasks.length} task(s) in Priorities will be marked complete:\n\n${list}`)) return;
  try {
    const r = await post('close_tasks', { kind, id });
    showToast(`${r.closed} task(s) closed in Priorities.`, 'success');
  } catch (e) { showToast(e.message, 'error'); }
}

function showPlanResult(r, what) {
  const msgs = (r.warnings || []).slice();
  if (r.plan) {
    if (r.plan.created) msgs.unshift(`${r.plan.imported} task(s) added to Priorities.`);
    else msgs.push(r.plan.reason);
    (r.plan.warnings || []).forEach(w => msgs.push('Tasks: ' + w));
  }
  showToast(`${what} saved.` + (msgs.length ? ' ' + msgs.join(' | ') : ''), msgs.length && !(r.plan && r.plan.created) ? 'error' : 'success');
}

// ── Events ──

function renderEvents() {
  if (egFail('panel-events')) return;
  const el = document.getElementById('panel-events');
  const events = EG.events || [];
  const rows = events.map(e => `<tr class="${e.status === 'cancelled' || e.status === 'done' ? 'reg-inactive' : ''}">
      <td>${fmtRange(e.startDate, e.endDate)}${e.startTime ? `<div class="reg-muted">${escapeHtml(e.startTime.slice(0, 5))}${e.endTime ? '–' + escapeHtml(e.endTime.slice(0, 5)) : ''}</div>` : ''}</td>
      <td><strong>${escapeHtml(e.name)}</strong><div class="reg-muted">${escapeHtml(EG.eventTypes[e.eventType] || e.eventType)}${e.brandName ? ' · ' + escapeHtml(e.brandName) : ''}</div></td>
      <td>${escapeHtml([e.venue, e.city].filter(Boolean).join(', '))}${Number(e.captureKitChecked) ? '<div class="reg-muted">Capture kit checked</div>' : ''}</td>
      <td><span class="reg-pill reg-ev-${e.status}">${escapeHtml(EG.eventStatuses[e.status] || e.status)}</span></td>
      <td>${e.status === 'cancelled' ? '' : (e.status === 'booked' || e.planGeneratedAt ? planCell('event', e) : '<span class="reg-muted">Tasks are made once it is booked.</span>')}</td>
      <td class="reg-actions"><button class="btn btn-secondary btn-sm" onclick="editEvent(${e.eventID})">Edit</button></td></tr>`).join('');
  const cal = egCalendar(events.filter(e => e.status !== 'cancelled').map(e => ({ start: e.startDate, end: e.endDate || e.startDate, kind: 'event', label: e.name })));
  el.innerHTML = `<div class="reg-card"><div class="reg-card-head"><h2>Events</h2><button class="btn btn-primary btn-sm" onclick="editEvent(null)">+ Event</button></div>
      <p class="reg-muted">Pop-ups, markets and live events. A booked event gets its Priorities tasks at once: announce (T−14), capture-kit check (T−10), countdown (T−3), Stories each day, recap the day after.</p>
      ${cal}
      ${events.length ? `<div class="reg-table-wrap"><table class="reg-table"><thead><tr><th>When</th><th>Event</th><th>Where</th><th>Status</th><th>Plan</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>` : '<p class="reg-muted">No events yet.</p>'}
    </div>`;
}

function editEvent(id) {
  const e = id ? EG.events.find(x => Number(x.eventID) === Number(id)) : { status: 'booked', eventType: 'popup' };
  openForm(id ? `Edit ${e.name}` : 'New event', [
    { name: 'name', label: 'Name', required: true },
    { name: 'eventType', label: 'Type', type: 'select', options: Object.entries(EG.eventTypes) },
    { name: 'brandID', label: 'Brand', type: 'select', options: [['', '— (Simply Art & Designs) —']].concat(R.brands.map(b => [b.brandID, b.name])) },
    { name: 'startDate', label: 'Start date', type: 'date', required: true },
    { name: 'endDate', label: 'End date', type: 'date', hint: 'Leave empty for a one-day event.' },
    { name: 'startTime', label: 'Start time', type: 'time' },
    { name: 'endTime', label: 'End time', type: 'time' },
    { name: 'venue', label: 'Venue' },
    { name: 'city', label: 'City' },
    { name: 'status', label: 'Status', type: 'select', options: Object.entries(EG.eventStatuses), hint: 'Booked creates the tasks. Cancelled offers to remove the open ones.' },
    { name: 'captureKitChecked', label: 'Capture kit checked (QR sign, clipboard, cards, stock)', type: 'checkbox' },
    { name: 'notes', label: 'Notes', type: 'textarea' },
  ], { ...e, startTime: e.startTime ? e.startTime.slice(0, 5) : '', endTime: e.endTime ? e.endTime.slice(0, 5) : '' }, async v => {
    const r = await post('save_event', { eventID: id, ...v });
    await load();
    showPlanResult(r, 'Event');
    if (r.openTasks) offerCloseTasks('event', r.id, r.openTasks);
  });
}

// ── Giveaways ──

function giveawayActionsHtml(g) {
  if (!g.entryActions || !g.entryActions.length) return '<span class="reg-muted">Sign-up only</span>';
  return g.entryActions.map(a => {
    const cls = a.rule === 'allowed' ? '' : a.rule === 'verify' ? ' reg-warn-text' : ' reg-error';
    const flag = a.rule === 'allowed' ? '' : a.rule === 'verify' ? ' (unverified)' : ' (not allowed)';
    return `<div class="reg-muted${cls}">${escapeHtml(a.platformName)}: ${escapeHtml(ACTION_LABELS[a.action] || a.action)} +${a.bonusEntries}${flag}</div>`;
  }).join('');
}

function renderGiveaways() {
  if (egFail('panel-giveaways')) return;
  const el = document.getElementById('panel-giveaways');
  const list = EG.giveaways || [];
  const labelFor = { live: 'Mark live', drawn: 'Mark drawn', delivered: 'Mark delivered', planned: 'Back to planned' };
  const rows = list.map(g => {
    const next = (EG.statusNext[g.status] || []).map(s => `<button class="btn btn-secondary btn-sm" onclick="setGiveawayStatus(${g.giveawayID}, '${s}')">${labelFor[s] || s}</button>`).join(' ');
    const cancel = g.status !== 'cancelled' && g.status !== 'delivered' ? `<button class="btn btn-secondary btn-sm" onclick="setGiveawayStatus(${g.giveawayID}, 'cancelled')">Cancel</button>` : '';
    const prize = (g.prizes || []).length ? g.prizes.map(p => escapeHtml(p.projectName)).join('<br>') : escapeHtml(g.prizeText || '');
    const share = g.shareLink
      ? `<div><a href="${escapeHtml(g.shareLink)}" target="_blank" rel="noopener">${escapeHtml(g.shareLink.replace(/^https?:\/\//, ''))}</a>
         <button class="btn btn-secondary btn-sm" onclick="navigator.clipboard.writeText('${escapeHtml(g.shareLink)}').then(() => showToast('Share link copied', 'success'))">Copy</button></div>`
      : '<div class="reg-muted">No entry page yet, so no share link.</div>';
    const page = g.hasPage
      ? `<div class="reg-muted">Page: <a href="${escapeHtml(g.pageUrl)}" target="_blank" rel="noopener">${escapeHtml(g.pageUrl.replace(/^https?:\/\//, ''))}</a>
           · <a href="${escapeHtml(g.pageUrl)}#rules" target="_blank" rel="noopener">rules</a></div>`
      : '';
    const announce = g.status !== 'cancelled'
      ? `<button class="btn btn-secondary btn-sm" onclick="announceWinner(${g.giveawayID})" title="Copy the winner-announcement email, with a space for the winner's name and each prize's Etsy link">Announce Winner</button>`
      : '';
    const stats = `<button class="btn btn-secondary btn-sm" onclick="showGiveawayStats(${g.giveawayID})" title="Visits to the entry page and people who entered, by where they came from">Statistics</button>`;
    const makePage = !g.hasPage && (g.status === 'planned' || g.status === 'live')
      ? `<button class="btn btn-secondary btn-sm" onclick="createGiveawayPage(${g.giveawayID}, this)" title="Make ${escapeHtml(g.pageUrl)} the entry page, with the official rules on it">Create giveaway page</button>`
      : '';
    const shouldBeLive = g.status === 'planned' && g.startDate <= EG.today ? '<div class="reg-warn-text">Should be live</div>' : '';
    return `<tr class="${g.status === 'cancelled' || g.status === 'delivered' ? 'reg-inactive' : ''}">
      <td>${fmtRange(g.startDate, g.endDate)}<div class="reg-muted">Draw ${fmtDate(g.drawDate)}</div></td>
      <td><strong>${escapeHtml(g.title)}</strong><div class="reg-muted">${escapeHtml(g.slug)} · ${escapeHtml(EG.giveawayKinds[g.kind] || g.kind)}${g.linkedName ? ' · ' + escapeHtml(g.linkedName) : ''}</div>${share}${page}</td>
      <td>${escapeHtml(g.channelName)}<div class="reg-muted">List: ${escapeHtml(g.entryGroupName)}${Number(g.requireEmail) ? '' : ' (email not required)'}</div></td>
      <td>${prize}<div class="reg-muted">${escapeHtml(g.prizeKind)}${Number(g.winnerCount) > 1 ? ' · ' + g.winnerCount + ' winners' : ''}</div>${giveawayActionsHtml(g)}</td>
      <td><span class="reg-pill reg-gw-${g.status}">${escapeHtml(EG.giveawayStatuses[g.status] || g.status)}</span>${shouldBeLive}</td>
      <td>${g.status === 'cancelled' ? '' : planCell('giveaway', g)}
        <button class="btn btn-secondary btn-sm" onclick="toggleCopyDrafted(${g.giveawayID}, ${g.copyDraftedAt ? 'false' : 'true'})">${g.copyDraftedAt ? 'Copy not drafted' : 'Copy drafted'}</button></td>
      <td class="reg-actions"><button class="btn btn-secondary btn-sm" onclick="editGiveaway(${g.giveawayID})">Edit</button> ${stats} ${makePage} ${announce} ${next} ${cancel}</td></tr>`;
  }).join('');
  const items = [];
  list.filter(g => g.status !== 'cancelled').forEach(g => items.push({ start: g.startDate, end: g.endDate, kind: 'giveaway', label: g.title, mark: g.drawDate, markLabel: 'Draw: ' + g.title }));
  el.innerHTML = `<div class="reg-card"><div class="reg-card-head"><h2>Giveaways</h2><button class="btn btn-primary btn-sm" onclick="editGiveaway(null)">+ Giveaway</button></div>
      <p class="reg-muted">Each grows one channel's mailing list. Thursday to Wednesday by default, drawn the next day (★). <strong>Create giveaway page</strong> puts the entry page at
        <code>${escapeHtml(EG.pageBase || 'https://frenikadevon.com')}/&lt;slug&gt;</code> (after checking nothing is live there), with the official rules as its <code>#rules</code> section.
        An entry page makes the share link <code>${escapeHtml(EG.shareBase)}/giveaway-…</code>, and a complete planned giveaway gets its Priorities tasks. Entrants and winners are never stored here.</p>
      ${egCalendar(items)}
      ${list.length ? `<div class="reg-table-wrap"><table class="reg-table"><thead><tr><th>When</th><th>Giveaway</th><th>Channel</th><th>Prize &amp; entries</th><th>Status</th><th>Plan</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>` : '<p class="reg-muted">No giveaways yet.</p>'}
    </div>`;
}

function editGiveaway(id) {
  const g = id ? EG.giveaways.find(x => Number(x.giveawayID) === Number(id))
               : { kind: 'list_builder', prizeKind: 'digital', winnerCount: 1, requireEmail: 1, entryActions: [] };
  const products = [['', '—']].concat((EG.products || []).map(p => [p.projectID, p.projectName]));
  const channels = (EG.channels || []).filter(c => c.lifecycle !== 'dormant' && c.group)
    .map(c => [c.channelID, `${c.name} — list: ${c.group}`]);
  const seasons = [['', '—']].concat((R.seasons || []).filter(s => Number(s.isActive) && s.rangeRule !== 'none').map(s => [s.seasonID, s.label]));
  const values = { ...g, entryActions: (g.entryActions || []).map(a => ({ platformID: a.platformID, action: a.action, bonusEntries: a.bonusEntries, instruction: a.instruction, url: a.url })),
    // A new giveaway starts with one empty product row; a saved one with its products (none = a described prize).
    prizeProjectIDs: id ? (g.prizes || []).map(p => ({ projectID: p.projectID, projectName: p.projectName })) : [{ projectID: '' }] };
  openForm(id ? `Edit ${g.title}` : 'New giveaway', [
    { name: 'title', label: 'Title', required: true },
    { name: 'slug', label: 'Slug', readonly: !!g.hasPage,
      hint: g.hasPage ? `It is the address of the giveaway's page, ${escapeHtml(g.pageUrl)}, so it can't change now.`
                      : 'Leave empty for giveaway-&lt;title&gt;. It is the share link, the UTM campaign and the page address (frenikadevon.com/&lt;slug&gt;), so keep it once posts are out.' },
    { name: 'kind', label: 'Kind', type: 'select', options: Object.entries(EG.giveawayKinds) },
    { name: 'channelID', label: 'Channel (whose list it grows)', type: 'select', options: channels,
      hint: 'Only channels with a MailerLite group and not dormant. Entrants join that group.' },
    { name: 'linkedProjectID', label: 'Product it launches', type: 'select', options: products, show: v => v.kind === 'launch_teaser',
      hint: 'Teaser window T−21 to T−8, so the winner has the file when Patreon opens.' },
    { name: 'seasonID', label: 'Season', type: 'select', options: seasons, show: v => v.kind === 'seasonal' },
    { name: 'prizeProjectIDs', label: 'Prize: products', type: 'rows', rowKind: 'prizes', productOptions: products.slice(1),
      hint: 'One or more products from the catalog. Each winner gets all of them.' },
    { name: 'prizeText', label: 'Prize: or describe it', hint: 'Only when the prize is not a product, e.g. One month of Patreon. Leave the products empty then.' },
    { name: 'prizeKind', label: 'Prize kind', type: 'select', options: [['digital', 'Digital'], ['physical', 'Physical']] },
    { name: 'winnerCount', label: 'Winners', type: 'number', min: 1, max: 50 },
    { name: 'startDate', label: 'Starts (T, a Thursday)', type: 'date', required: true },
    { name: 'endDate', label: 'Ends (E, closes 11:59 pm Central)', type: 'date', required: true },
    { name: 'drawDate', label: 'Draw date', type: 'date', hint: 'Empty = the day after it ends.' },
    { name: 'entryUrl', label: 'Entry page', type: 'url',
      hint: g.hasPage ? 'This giveaway\'s own page. Its official rules are the #rules section on it, so there is no separate Rules page.'
                      : 'The sign-up page. Saving it makes the share link. <strong>Create giveaway page</strong> on the list fills this in for you.' },
    // On its own page the rules are that page's #rules (giveawaySave() sets it), so the field goes.
    ...(g.hasPage ? [] : [{ name: 'rulesUrl', label: 'Rules page', type: 'url', hint: 'Not needed once Create giveaway page has run: the rules are written on that page.' }]),
    { name: 'eligibility', label: 'Eligibility', type: 'textarea', maxLength: 255,
      hint: 'Who can enter, e.g. Open to US residents 18 and older. Shown in full as "Who can enter" and as the Eligibility section of the rules on the entry page. Up to 255 characters.' },
    { name: 'requireEmail', label: 'Email sign-up required to win (grows the list)', type: 'checkbox' },
    { name: 'entryActions', label: 'Social entry actions (bonus entries)', type: 'rows', rowKind: 'actions',
      hint: 'Only what the platform allows; a flagged one is saved but never used by the skills.' },
    { name: 'notes', label: 'Notes', type: 'textarea' },
  ], values, async v => {
    const r = await post('save_giveaway', { giveawayID: id, ...v });
    await load();
    showPlanResult(r, 'Giveaway');
  });
}

// The giveaway's own entry page, frenikadevon.com/<slug>. The server checks
// the address is free (nothing live there, no file of that name, no project
// with that slug) before frenikadevon writes anything.
async function createGiveawayPage(id, btn) {
  const g = EG.giveaways.find(x => Number(x.giveawayID) === Number(id));
  if (!g) return;
  if (!(g.eligibility || '').trim()) {
    showToast('Fill in Eligibility first (Edit): it becomes the Eligibility section of the rules on the page.', 'error');
    return;
  }
  if (!await askConfirm(`Create the entry page ${g.pageUrl}?\n\nIt is checked first: nothing may already be live at that address.\n`
    + 'The page shows the giveaway as it is in the registry, with the official rules (eligibility, dates, prize, entry actions) as its #rules section. '
    + 'It becomes this giveaway\'s Entry page and Rules page, and the slug can\'t change afterwards.')) return;
  if (btn) btn.disabled = true;
  try {
    const r = await post('create_giveaway_page', { giveawayID: id });
    await load();
    const msgs = (r.warnings || []).slice();
    if (r.plan && r.plan.created) msgs.unshift(`${r.plan.imported} task(s) added to Priorities.`);
    showToast(`${r.created ? 'Page created' : 'Page already there, now linked'}: ${r.url.replace(/^https?:\/\//, '')}` + (msgs.length ? ' | ' + msgs.join(' | ') : ''), 'success');
  } catch (e) {
    showToast(e.message, 'error');
    if (btn) btn.disabled = false;
  }
}

// Statistics: visits to the giveaway's entry page and the people who entered,
// by where they came from. frenikadevon.com counts them; the server asks it on
// every press (api/registry.php?resource=giveaway-stats), nothing is stored here.
function giveawayStatsHtml(g, s) {
  const head = `<p class="reg-muted">${escapeHtml(g.slug)} · ${fmtRange(g.startDate, g.endDate)} ·
    <span class="reg-pill reg-gw-${g.status}">${escapeHtml(EG.giveawayStatuses[g.status] || g.status)}</span></p>`;
  if (!s.available) return `${head}<p class="reg-error">The statistics could not be read: ${escapeHtml(s.reason || 'no answer')}</p>`;
  const pct = v => v === null || v === undefined ? '—' : `${v}%`;
  const tile = (n, label) => `<div class="reg-stat"><b>${n}</b><span>${label}</span></div>`;
  const tiles = `<div class="reg-stats">${tile(s.visits, 'page visits')}${tile(s.visitors, 'unique visitors')}${tile(s.entries, 'people entered')}
    ${tile(s.newSubscribers, 'new to the list')}${tile(pct(s.entryRate), 'of visitors entered')}</div>`;
  const sources = s.sources.length ? `<div class="reg-table-wrap"><table class="reg-table reg-stat-table">
      <thead><tr><th>Source</th><th>Visits</th><th>Unique visitors</th><th>Entered</th><th>New to list</th><th>Entered / visitors</th></tr></thead>
      <tbody>${s.sources.map(r => `<tr><td>${escapeHtml(r.source)}</td><td>${r.visits}</td><td>${r.visitors}</td><td>${r.entries}</td><td>${r.newSubscribers}</td><td>${pct(r.entryRate)}</td></tr>`).join('')}</tbody></table></div>` : '';
  const days = s.days.length ? `<details class="reg-stat-days"><summary>By day</summary><div class="reg-table-wrap"><table class="reg-table reg-stat-table">
      <thead><tr><th>Day (Central)</th><th>Visits</th><th>Entered</th></tr></thead>
      <tbody>${s.days.map(d => `<tr><td>${fmtDate(d.date)}</td><td>${d.visits}</td><td>${d.entries}</td></tr>`).join('')}</tbody></table></div></details>` : '';
  const none = s.counted ? '' : '<p class="reg-muted">No visit to this giveaway\'s entry page has been counted yet. Counting starts with the first visit.</p>';
  return `${head}${tiles}${none}${sources}${days}
    <p class="reg-muted">Counted by frenikadevon.com on the entry page. A source is the link's <code>utm_source</code>, otherwise the site the visitor clicked from, otherwise &ldquo;direct&rdquo;;
      an entry is credited to the source of the visit it was made on. Link-preview robots are not counted, and a person who enters twice counts once.</p>`;
}

async function showGiveawayStats(id) {
  const g = EG.giveaways.find(x => Number(x.giveawayID) === Number(id));
  if (!g) return;
  const gen = openInfo(`Statistics: ${g.title}`, '<p class="reg-muted">Asking frenikadevon.com…</p>');
  try {
    const r = await apiJson(`${API}?resource=giveaway-stats&id=${encodeURIComponent(id)}`);
    infoHtml(gen, giveawayStatsHtml({ ...g, status: r.status || g.status }, r.statistics));
  } catch (e) {
    infoHtml(gen, giveawayStatsHtml(g, { available: false, reason: e.message }));
  }
}

// The winner-announcement email, for the giveaway's list in MailerLite: a
// subject and preview line, a space for each winner's name, a closer look at
// every prize (its tagline and blurb) and its Etsy link for everyone who didn't
// win. Built from the saved giveaway, so save edits first. Copied as rich text
// (headings, working links) with a plain-text twin for editors that want that.
function winnerEmail(g) {
  const prizes = g.prizes || [];
  const winners = Math.max(1, Number(g.winnerCount) || 1);
  const names = winners > 1 ? Array.from({ length: winners }, (_, i) => `[WINNER ${i + 1} NAME]`) : ["[WINNER'S NAME]"];
  const andList = a => a.length < 3 ? a.join(' and ') : `${a.slice(0, -1).join(', ')} and ${a[a.length - 1]}`;
  const prizeLabel = prizes.length ? andList(prizes.map(p => p.projectName)) : (g.prizeText || 'the prize');
  const linked = prizes.filter(p => p.etsyLink);
  const physical = g.prizeKind === 'physical';

  const subject = `And the winner of ${g.title} is…`;
  const allLinked = linked.length > 0 && linked.length === prizes.length;
  const preview = `Plus a closer look at ${prizeLabel}${allLinked ? ', still on Etsy' : ''}.`;
  // Each block is [kind, text]: p = paragraph, h = a prize's name, t = its tagline, a = [label, url].
  const blocks = [
    ['p', 'Hi there,'],
    ['p', `The ${g.title} giveaway has closed and the ${winners > 1 ? 'winners have' : 'winner has'} been drawn. Congratulations to ${andList(names)}! 🎉`],
    ['p', `${winners > 1 ? 'Winners' : names[0]}, keep an eye on your inbox: ${physical ? "I'll be in touch by email to arrange delivery." : (prizes.length > 1 ? 'your prizes are on their way by email.' : 'your prize is on its way by email.')}`],
    ['p', `Thank you to everyone who entered. ${prizes.length ? `Here's a closer look at what was up for grabs${prizes.length > 1 && winners > 1 ? ' (every winner gets all of it)' : ''}:` : `The prize was ${prizeLabel}.`}`],
  ];
  prizes.forEach(p => {
    blocks.push(['h', p.projectName]);
    if ((p.tagline || '').trim()) blocks.push(['t', p.tagline.trim()]);
    if ((p.blurb || '').trim()) blocks.push(['p', p.blurb.trim()]);
    if (p.etsyLink) blocks.push(['a', [`Get ${p.projectName} on Etsy`, p.etsyLink]]);
  });
  if (linked.length) {
    const what = allLinked ? (linked.length > 1 ? 'any of them' : 'it') : andList(linked.map(p => p.projectName));
    blocks.push(['p', `Didn't win this time? You can still get ${what} on Etsy with the link${linked.length > 1 ? 's' : ''} above.`]);
  }
  blocks.push(['p', 'Keep an eye on your inbox for the next giveaway.'], ['p', `Thank you for being here,\nFrenika${g.brandName ? `\n${g.brandName}` : ''}`]);

  const text = `Subject: ${subject}\nPreview text: ${preview}\n\n———\n\n`
    + blocks.map(([k, v]) => k === 'a' ? `${v[0]}: ${v[1]}` : k === 'h' ? v.toUpperCase() : v).join('\n\n');
  const html = `<p><strong>Subject:</strong> ${escapeHtml(subject)}<br><strong>Preview text:</strong> ${escapeHtml(preview)}</p><hr>`
    + blocks.map(([k, v]) => k === 'h' ? `<h3>${escapeHtml(v)}</h3>`
      : k === 't' ? `<p><em>${escapeHtml(v)}</em></p>`
      : k === 'a' ? `<p><a href="${escapeHtml(v[1])}">${escapeHtml(v[0])}</a></p>`
      : `<p>${escapeHtml(v).replace(/\n/g, '<br>')}</p>`).join('');
  const missing = prizes.filter(p => !p.etsyLink).map(p => p.projectName);
  return { text, html, missing };
}

async function announceWinner(id) {
  const g = EG.giveaways.find(x => Number(x.giveawayID) === Number(id));
  if (!g) return;
  const { text, html, missing } = winnerEmail(g);
  try {
    if (window.ClipboardItem && navigator.clipboard.write) {
      await navigator.clipboard.write([new ClipboardItem({
        'text/html': new Blob([html], { type: 'text/html' }),
        'text/plain': new Blob([text], { type: 'text/plain' }),
      })]);
    } else {
      await navigator.clipboard.writeText(text);
    }
  } catch (e) {
    showToast('The browser would not copy to the clipboard: ' + e.message, 'error');
    return;
  }
  const names = Math.max(1, Number(g.winnerCount) || 1) > 1 ? 'each [WINNER n NAME]' : "[WINNER'S NAME]";
  showToast(`Winner email copied. Paste it into MailerLite and replace ${names}.`
    + (missing.length ? ` No Etsy link for: ${missing.join(', ')} (no Etsy listing saved on the project).` : ''), missing.length ? 'info' : 'success');
}

async function setGiveawayStatus(id, status) {
  if (status === 'cancelled' && !await askConfirm('Cancel this giveaway?', { ok: 'Cancel giveaway', cancel: 'Keep it', danger: true })) return;
  try {
    const r = await post('giveaway_status', { giveawayID: id, status });
    await load();
    const warn = r.warnings || [];
    showToast(`Giveaway ${status}.` + (warn.length ? ' ' + warn.join(' | ') : ''), warn.length ? 'error' : 'success');
    if (r.openTasks) offerCloseTasks('giveaway', id, r.openTasks);
  } catch (e) { showToast(e.message, 'error'); }
}

async function toggleCopyDrafted(id, drafted) {
  try {
    await post('giveaway_status', { giveawayID: id, copyDrafted: drafted });
    await load();
  } catch (e) { showToast(e.message, 'error'); }
}

function renderHealth() {
  const el = document.getElementById('panel-health');
  const groups = {};
  healthRows.forEach(h => { (groups[h.code] = groups[h.code] || []).push(h); });
  const items = Object.entries(groups).map(([code, list]) => `<details class="reg-health reg-health-${list[0].severity}" ${list[0].severity === 'warn' ? 'open' : ''}>
      <summary><span class="reg-pill reg-sev-${list[0].severity}">${list[0].severity === 'warn' ? 'Warning' : 'Info'}</span>
        <code>${escapeHtml(code)}</code> · ${list.length}</summary>
      <ul>${list.slice(0, 50).map(h => `<li>${escapeHtml(h.message)} <span class="reg-muted">${escapeHtml(h.fix)}</span></li>`).join('')}
        ${list.length > 50 ? `<li class="reg-muted">…and ${list.length - 50} more.</li>` : ''}</ul></details>`).join('');
  el.innerHTML = `
    <div class="reg-card"><div class="reg-card-head"><h2>Set-up</h2></div>
      <p class="reg-muted">Seeding inserts the starting brands, channels, platforms, accounts, aliases, type defaults, seasons and holidays that are missing.
        It never overwrites anything you have edited, so it is safe to press again.</p>
      <button class="btn btn-secondary btn-sm" id="seedBtn">Seed missing rows</button>
      <hr class="reg-hr">
      <p class="reg-muted">The channel backfill gives every project with no channel its type's default channel. Review the list (or download it) before applying.</p>
      <button class="btn btn-secondary btn-sm" id="backfillBtn">Preview channel backfill</button>
      <a class="btn btn-secondary btn-sm" href="${API}?resource=backfill&format=csv">Download CSV</a>
      <div id="backfillBox"></div>
    </div>
    <div class="reg-card"><div class="reg-card-head"><h2>Health</h2><button class="btn btn-secondary btn-sm" onclick="loadHealth()">Refresh</button></div>
      ${items || '<p>Nothing to report.</p>'}</div>`;
  document.getElementById('seedBtn').addEventListener('click', seed);
  document.getElementById('backfillBtn').addEventListener('click', previewBackfill);
}

async function seed() {
  const btn = document.getElementById('seedBtn');
  btn.disabled = true;
  try {
    const r = await post('seed');
    const added = Object.entries(r.inserted).filter(([, n]) => n).map(([k, n]) => `${n} ${k}`).join(', ');
    await load();
    showToast(added ? `Added ${added}.` : 'Nothing was missing.', 'success');
  } catch (e) {
    showToast(e.message, 'error');
  } finally { btn.disabled = false; }
}

async function previewBackfill() {
  const box = document.getElementById('backfillBox');
  try {
    const { rows } = await apiJson(`${API}?resource=backfill`);
    const todo = rows.filter(r => r.currentChannelID === null && r.proposedChannelID !== null);
    const none = rows.filter(r => r.currentChannelID === null && r.proposedChannelID === null);
    box.innerHTML = `<p>${todo.length} project(s) would get a channel; ${none.length} have no default for their type and stay empty.</p>
      <div class="reg-table-wrap"><table class="reg-table"><thead><tr><th>Project</th><th>Type</th><th>Status</th><th>Channel to set</th></tr></thead>
      <tbody>${todo.map(r => `<tr><td>${escapeHtml(r.projectName)}</td><td>${escapeHtml(r.productType || '')}</td><td>${escapeHtml(r.status || '')}</td><td>${escapeHtml(r.proposedChannel)}</td></tr>`).join('')}</tbody></table></div>
      ${todo.length ? '<button class="btn btn-primary btn-sm" id="backfillApply">Apply to these projects</button>' : ''}`;
    const apply = document.getElementById('backfillApply');
    if (apply) apply.addEventListener('click', async () => {
      if (!await askConfirm(`Set the channel on ${todo.length} project(s)? Projects that already have a channel are not touched.`)) return;
      try {
        const r = await post('backfill_apply', {});
        box.innerHTML = `<p>${r.updated} project(s) updated.</p>`;
        loadHealth();
      } catch (e) { showToast(e.message, 'error'); }
    });
  } catch (e) {
    box.innerHTML = `<p class="reg-error">${escapeHtml(e.message)}</p>`;
  }
}

// ── Planning (the yearly release plan, sql/074, lib/release-plan.php) ─────────
// Rows are built once per year from the seasons by the release rules, then
// edited here. "Add to Tracker" creates the project with the same requests the
// form makes (project, details, stores) and links the row to it, after which
// the row shows the project's own dates.

let PLAN = null;
let planYear = (() => { const d = new Date(); return d.getMonth() >= 9 ? d.getFullYear() + 1 : d.getFullYear(); })();
const DAY_ABBR = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

function planDay(d) {
  if (!d) return '';
  const [y, m, day] = d.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, day));
  return `${DAY_ABBR[dt.getUTCDay()]} ${MONTHS[m]} ${day}${y !== planYear ? `, ${y}` : ''}`;
}
function planAddDays(d, n) {
  const [y, m, day] = d.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, day + n));
  return dt.toISOString().slice(0, 10);
}
function planKindLabel(kind) { return (PLAN?.kinds?.[kind]?.label) || kind; }

async function loadPlan() {
  const el = document.getElementById('panel-planning');
  try {
    PLAN = await apiJson(`${API}?resource=plan&year=${planYear}`);
  } catch (err) {
    el.innerHTML = `<div class="reg-card"><p class="reg-error">${escapeHtml(err.message)}</p></div>`;
    return;
  }
  renderPlan();
}

function planStoreWord(row) {
  const t = row.projectType || row.productType || '';
  const kind = PLAN.typeKinds[t] || row.kind;
  if (kind === 'escape_room') return 'Early Release';
  if (kind === 'puzzle_book') return 'Amazon';
  if (t === 'Online Puzzle' || t === 'Interactive Mystery') return 'Shopify';
  return 'Etsy';
}

function planRowHtml(r) {
  const skipped = r.status === 'skipped';
  // A skipped release keeps its date (struck through) as the record of what was
  // decided against; the Patreon and Complete by lines no longer apply to it.
  let when = skipped ? `<s>${planDay(r.date || r.releaseDate)}</s>` : r.date ? `<strong>${planDay(r.date)}</strong> <span class="reg-muted">${escapeHtml(planStoreWord(r))}</span>` : '<em>no date</em>';
  if (skipped) { /* no dates to work toward */ }
  else if (r.patreonDate) when += `<div class="reg-muted">Patreon ${planDay(r.patreonDate)}</div>`;
  else if (r.kind === 'puzzle') when += '<div class="reg-muted">Etsy only (no Patreon)</div>';
  else if (r.kind === 'mystery') when += '<div class="reg-muted">No Patreon early access</div>';
  if (!skipped && !r.linked && r.idealDate && r.idealDate !== r.releaseDate) when += `<div class="reg-muted">Moved from ${planDay(r.idealDate)}</div>`;
  if ((r.kind === 'puzzle' || r.kind === 'mystery') && r.date && !r.linked && !skipped) when += `<div class="reg-muted">Complete by ${planDay(planAddDays(r.date, -28))}</div>`;

  const forCell = `${escapeHtml(r.label)}${r.holidayDate ? `<div class="reg-muted">${planDay(r.holidayDate)}</div>` : ''}`;
  const kindCell = `${escapeHtml(planKindLabel(r.kind))}<div class="reg-muted">${escapeHtml(r.projectType || r.productType || '')}</div>`;
  const proj = r.linked
    ? `<a href="project-form.php?id=${r.projectID}"><strong>${escapeHtml(r.projectName)}</strong></a> <span class="reg-pill">${escapeHtml(r.projectStatus || '')}</span>`
    : (r.workingName ? escapeHtml(r.workingName) : (skipped ? '' : '<span class="reg-muted">Name not set</span>'));
  const notes = r.notes ? `<div class="reg-muted">${escapeHtml(r.notes)}</div>` : '';
  const warn = r.warnings?.length ? `<ul class="reg-plan-warn">${r.warnings.map(w => `<li class="reg-warn-text">${escapeHtml(w)}</li>`).join('')}</ul>` : '';

  let actions;
  if (skipped) {
    actions = `<button class="btn btn-secondary btn-sm" onclick="undoSkipPlan(${r.planID})">Undo skip</button>`;
  } else if (r.linked) {
    actions = `<a class="btn btn-secondary btn-sm" href="project-form.php?id=${r.projectID}">Open</a>
      <button class="btn btn-secondary btn-sm" onclick="unlinkPlan(${r.planID})">Unlink</button>`;
  } else {
    actions = `<button class="btn btn-primary btn-sm" onclick="addPlanToTracker(${r.planID})">Add to Tracker</button>
      <button class="btn btn-secondary btn-sm" onclick="linkPlanExisting(${r.planID})">Link existing</button>
      <button class="btn btn-secondary btn-sm" onclick="editPlanRow(${r.planID})">Edit</button>
      <button class="btn btn-secondary btn-sm" onclick="skipPlanRow(${r.planID})" title="Not doing this one in ${r.planYear}">Skip</button>
      ${r.source === 'rule' ? '' : `<button class="btn btn-secondary btn-sm" onclick="removePlanRow(${r.planID})">Delete</button>`}`;
  }
  return `<tr class="${skipped ? 'reg-plan-skipped' : ''}"><td>${when}</td><td>${forCell}</td><td>${kindCell}</td>
    <td>${skipped ? `<span class="reg-pill reg-plan-skip-pill">Skipped</span> <span class="reg-muted">Not doing this in ${r.planYear}</span><div>${proj}</div>` : proj}${notes}${warn}</td><td class="reg-actions reg-plan-actions">${actions}</td></tr>`;
}

// The holiday lineup (2027_Plan.md): every holiday needs an elimination puzzle, a
// mystery, an escape room and a printable scavenger hunt. lib/release-plan.php decides what
// covers each one; a missing one is what the plan still owes.
const LINEUP_HEADS = { puzzle: 'Elimination puzzle', escape_room: 'Escape room', scavenger_hunt: 'Printable scavenger hunt' };
const LINEUP_STATES = { have: 'Finished', tracker: 'In the tracker', planned: 'Planned', missing: 'Missing' };

function planLineupHtml(built) {
  const lineup = PLAN.lineup || [];
  if (!lineup.length) return '';
  const kinds = PLAN.lineupKinds;
  const all = lineup.flatMap(h => kinds.map(k => h.cells[k]));
  const missing = all.filter(c => c.state === 'missing');
  const toAdd = missing.filter(c => !c.skipped).length;
  const cellHtml = c => {
    const items = c.items.map(i => {
      const name = i.projectID
        ? `<a href="project-form.php?id=${i.projectID}">${escapeHtml(i.name)}</a>`
        : escapeHtml(i.name || '');
      return `<div class="reg-muted">${[name, planDay(i.date)].filter(Boolean).join(' · ')}</div>`;
    }).join('');
    const label = c.state === 'missing' && c.skipped ? 'Skipped' : LINEUP_STATES[c.state];
    return `<td><span class="reg-pill reg-lineup-${c.state}">${label}</span>${items}</td>`;
  };
  const note = !missing.length ? 'Every holiday has all four.'
    : `<span class="reg-warn-text">${missing.length} missing.</span>` + (toAdd ? ` ${built ? 'Press <strong>Recheck dates</strong>' : `Press <strong>Build ${planYear} plan</strong>`} to add ${toAdd === 1 ? 'it' : 'them'}.` : '');
  return `<h3 class="reg-plan-month">Holiday lineup: ${all.length - missing.length} of ${all.length} covered</h3>
    <p class="reg-muted">${note} An online or a printable escape room counts; a scavenger hunt has to be a printable one. A product already in the tracker counts when its Season is set, so you can skip a planned one you don't need.</p>
    <div class="reg-table-wrap"><table class="reg-table reg-lineup-table"><thead><tr><th>Holiday</th>${kinds.map(k => `<th>${escapeHtml(LINEUP_HEADS[k] || planKindLabel(k))}</th>`).join('')}</tr></thead>
    <tbody>${lineup.map(h => `<tr><td><strong>${escapeHtml(h.label)}</strong></td>${kinds.map(k => cellHtml(h.cells[k])).join('')}</tr>`).join('')}</tbody></table></div>`;
}

// A planned type the registry doesn't have yet can't be given to a project.
function planTypeHint() {
  const t = PLAN.kinds.scavenger_hunt?.type;
  return t && !PLAN.typeKinds[t]
    ? `<p class="reg-warn-text">${escapeHtml(t)} is not a product type yet, so a planned one can't be added to the tracker. Run sql/079_scavenger_hunt_children.sql.</p>` : '';
}

function renderPlan() {
  const el = document.getElementById('panel-planning');
  const now = new Date().getFullYear();
  const years = [...new Set([now, now + 1, now + 2, ...(PLAN.years || []), planYear])].sort();
  const yearSel = `<label class="reg-muted" for="planYear">Year</label>
    <select class="form-input form-select reg-inline-select" id="planYear">${years.map(y => `<option ${y === planYear ? 'selected' : ''}>${y}</option>`).join('')}</select>`;
  if (!PLAN.ready) {
    el.innerHTML = `<div class="reg-card"><div class="reg-card-head"><h2>Release plan</h2><div>${yearSel}</div></div>
      <p class="reg-warn-text">${escapeHtml(PLAN.hint)} <a href="diagnostics.php">Open Diagnostics</a></p></div>`;
    document.getElementById('planYear').addEventListener('change', e => { planYear = Number(e.target.value); loadPlan(); });
    return;
  }
  const rows = PLAN.rows || [];
  const built = rows.some(r => r.source === 'rule');
  const byMonth = {};
  rows.forEach(r => {
    const d = r.firstDate || r.releaseDate;
    const key = d && Number(d.slice(0, 4)) === planYear ? Number(d.slice(5, 7)) : (d && d < `${planYear}` ? 0 : 13);
    (byMonth[key] = byMonth[key] || []).push(r);
  });
  const monthName = m => m === 0 ? `Before ${planYear}` : (m === 13 ? `After ${planYear}` : new Date(Date.UTC(planYear, m - 1, 1)).toLocaleString('en-US', { month: 'long', timeZone: 'UTC' }));
  const live = rows.filter(r => r.status !== 'skipped');
  const skippedCount = rows.length - live.length;
  const linkedCount = live.filter(r => r.linked).length;
  const warnCount = live.filter(r => r.warnings?.length).length;
  const tables = Object.keys(byMonth).map(Number).sort((a, b) => a - b).map(m => `
      <h3 class="reg-plan-month">${escapeHtml(monthName(m))}</h3>
      <div class="reg-table-wrap"><table class="reg-table reg-plan-table"><thead><tr><th>Launch</th><th>For</th><th>Kind</th><th>Project</th><th></th></tr></thead>
      <tbody>${byMonth[m].map(planRowHtml).join('')}</tbody></table></div>`).join('');
  const existing = (PLAN.existing || []).filter(e => e.date.slice(0, 4) === String(planYear));
  const existingHtml = existing.length ? `<details class="reg-plan-existing"><summary>${existing.length} project${existing.length === 1 ? '' : 's'} already launching in ${planYear} with no plan row</summary>
      <p class="reg-muted">The plan works around their weeks. Use <strong>Link existing</strong> on a row to attach one.</p>
      <ul>${existing.map(e => `<li>${planDay(e.date)}: <a href="project-form.php?id=${e.projectID}">${escapeHtml(e.label)}</a></li>`).join('')}</ul></details>` : '';

  el.innerHTML = `<div class="reg-card"><div class="reg-card-head"><h2>Release plan</h2>
      <div>${yearSel}
        ${built ? `<button class="btn btn-secondary btn-sm" onclick="recheckPlan()">Recheck dates</button>`
                : `<button class="btn btn-primary btn-sm" onclick="buildPlan()">Build ${planYear} plan</button>`}
        <button class="btn btn-secondary btn-sm" onclick="editPlanRow(null)">+ Add release</button></div></div>
    <p class="reg-muted">Every season gets a puzzle (Thursday, at least 7 days before the holiday) and a mystery (Tuesday, at least 14 days before).
      Every holiday in the lineup also gets an escape room and a printable scavenger hunt (Wednesday), at least 14 days before, in the weeks the others leave free.
      An escape room is planned as an online one (Saturday); use Edit to make it a printable one (Wednesday, like a scavenger hunt).
      Puzzle books launch on Friday. One launch a week where possible: a clash moves the earlier holiday's launch a week earlier.
      Patreon gets one elimination puzzle a month; months without one get an Anytime puzzle (Patreon 2nd Thursday, Etsy 3rd).
      Seasons come from the Seasons &amp; Holidays tab.</p>
    ${rows.length ? `<p class="reg-muted">${live.length} releases · ${linkedCount} in the tracker${skippedCount ? ` · ${skippedCount} skipped` : ''}${warnCount ? ` · <span class="reg-warn-text">${warnCount} with a warning</span>` : ''}</p>` : `<p class="reg-muted">No ${planYear} plan yet. <strong>Build ${planYear} plan</strong> fills it in from the seasons.</p>`}
    ${planTypeHint()}
    ${planLineupHtml(built)}
    ${existingHtml}
    ${tables}
  </div>`;
  document.getElementById('planYear').addEventListener('change', e => { planYear = Number(e.target.value); loadPlan(); });
}

function planRow(id) { return (PLAN.rows || []).find(r => r.planID === Number(id)); }

async function buildPlan() {
  try {
    const r = await post('plan_build', { year: planYear });
    showToast(`Built the ${planYear} plan: ${r.created} releases.` + (r.missingSeasons?.length ? ` No date for ${r.missingSeasons.join(', ')}: set them on Seasons & Holidays, then Recheck.` : ''), r.missingSeasons?.length ? 'warning' : 'success');
    loadPlan();
  } catch (e) { showToast(e.message, 'error'); }
}

async function recheckPlan() {
  let r;
  try { r = await apiJson(`${API}?resource=plan-recheck&year=${planYear}`); } catch (e) { showToast(e.message, 'error'); return; }
  if (!r.changes.length && !r.new.length) { showToast(`The ${planYear} plan already matches the seasons and rules.`, 'success'); return; }
  const ch = r.changes.map(c => `<li><label class="reg-check"><input type="checkbox" class="plan-recheck" value="${c.planID}" checked>
      ${escapeHtml(c.label)} ${escapeHtml(planKindLabel(c.kind))}: ${planDay(c.saved)} → <strong>${planDay(c.now)}</strong>
      ${c.patreonSaved !== c.patreonNow ? (c.patreonNow ? ' · gets Patreon early access' : ' · becomes Etsy only') : ''}</label></li>`).join('');
  const nw = r.new.map(n => `<li>${escapeHtml(n.label)} ${escapeHtml(planKindLabel(n.kind))}: ${planDay(n.releaseDate)}</li>`).join('');
  openForm(`Recheck the ${planYear} plan`, [], {}, async () => {
    const ids = [...document.querySelectorAll('.plan-recheck:checked')].map(x => Number(x.value));
    const addNew = document.getElementById('planRecheckNew')?.checked || false;
    const res = await post('plan_apply_recheck', { year: planYear, planIDs: ids, addNew });
    showToast(`Applied ${res.updated} change${res.updated === 1 ? '' : 's'} to the plan.`, 'success');
    loadPlan();
  }, 'Apply');
  document.getElementById('regModalBody').innerHTML = `<p class="reg-muted">What the rules give now, for rows not in the tracker yet. Rows already added keep their project's dates.</p>
    ${ch ? `<ul class="reg-plan-recheck">${ch}</ul>` : ''}
    ${nw ? `<p><label class="reg-check"><input type="checkbox" id="planRecheckNew" checked> Add the releases the plan doesn't have:</label></p><ul>${nw}</ul>` : ''}`;
}

function planTypeOptions(kind) {
  const leaves = (R?.productTypes || []).filter(t => !t.isGroup).map(t => t.typeName);
  const mine = leaves.filter(n => PLAN.typeKinds[n] === kind);
  const rest = leaves.filter(n => PLAN.typeKinds[n] !== kind);
  return [['', '— Not decided —'], ...mine.map(n => [n, n]), ...rest.map(n => [n, n])];
}

function editPlanRow(id) {
  const r = id ? planRow(id) : { kind: 'puzzle', label: '', status: 'planned', patreonEarly: false };
  const kinds = Object.entries(PLAN.kinds).map(([k, v]) => [k, v.label + (v.weekday ? ` (${PLAN.days[v.weekday]})` : '')]);
  const seasons = ((R?.calendar || {})[planYear] || []).map(s => [s.label, s.label]);
  openForm(id ? `Edit ${r.label} ${planKindLabel(r.kind)}` : `Add a ${planYear} release`, [
    { name: 'kind', label: 'Kind', type: 'select', options: kinds },
    id ? { name: 'label', label: 'For', hint: 'The season, holiday or occasion.' }
       : { name: 'label', label: 'For', type: 'select', options: [['Anytime', 'Anytime'], ...seasons.filter(s => s[0] !== 'Anytime'), ['Other', 'Other (describe in Notes)']] },
    { name: 'workingName', label: 'Working name', hint: 'Optional. Becomes the project name on Add to Tracker.' },
    { name: 'productType', label: 'Type', type: 'select', options: planTypeOptions(r.kind) },
    { name: 'releaseDate', label: 'Launch date', type: 'date', hint: 'Moved to the kind\'s release day on or before it, and a week earlier while that week already has a launch.' },
    { name: 'patreonEarly', label: 'Patreon early access a week before', type: 'checkbox', show: v => PLAN.kinds[v.kind]?.patreon },
    { name: 'notes', label: 'Notes', type: 'textarea', maxLength: 500 },
  ], { ...r, releaseDate: r.releaseDate || '', patreonEarly: r.patreonEarly ? 1 : 0, productType: r.productType || '' }, async v => {
    if (!v.releaseDate) throw new Error('A launch date is required.');
    if (!v.label) throw new Error('Say what the release is for.');
    const season = id ? null : ((R?.calendar || {})[planYear] || []).find(s => s.label === v.label);
    const res = await post('plan_save', {
      planID: id, year: planYear, ...v, status: r.status,
      seasonKey: id ? undefined : (season ? season.key : null),
      holidayDate: id ? undefined : (season ? season.peak : null),
    });
    const p = res.placed || {};
    if (p.movedFrom) showToast(`Saved on ${planDay(p.date)}: the week of ${planDay(p.movedFrom)} already has ${p.clashWith}, so it moved to the first week before it with no launch.`, 'warning');
    else if (p.snapped) showToast(`Saved on ${planDay(p.date)}, the ${planKindLabel(v.kind).toLowerCase()} release day.`, 'success');
    else showToast('Saved.', 'success');
    loadPlan();
  });
  // The kind and the type follow each other, so a row can't end up as one with
  // the other's type (an online escape room row typed Printable Escape Room).
  const kindEl = document.getElementById('rf_kind');
  const typeEl = document.getElementById('rf_productType');
  kindEl.addEventListener('change', () => {
    if (PLAN.typeKinds[typeEl.value] === kindEl.value) return;
    const want = PLAN.kinds[kindEl.value]?.type || '';
    typeEl.innerHTML = planTypeOptions(kindEl.value).map(([v, l]) => `<option value="${escapeHtml(v)}">${escapeHtml(l)}</option>`).join('');
    typeEl.value = PLAN.typeKinds[want] ? want : '';
  });
  typeEl.addEventListener('change', () => {
    const k = PLAN.typeKinds[typeEl.value];
    if (k && k !== 'other' && k !== kindEl.value) kindEl.value = k;
  });
}

async function removePlanRow(id) {
  const r = planRow(id);
  if (!await askConfirm(`Delete the ${r.label} ${planKindLabel(r.kind)} from the plan? To keep a record that you decided against it, use Skip instead.`, { ok: 'Delete', danger: true })) return;
  try { await post('plan_delete', { planID: id }); loadPlan(); } catch (e) { showToast(e.message, 'error'); }
}

// Skip = decided against it for THIS year. The row stays, marked Skipped, its
// week is free for another launch, and Recheck never puts it back. Another
// year's plan is its own set of rows, so it is not affected.
function skipPlanRow(id) {
  const r = planRow(id);
  const what = `${r.label} ${planKindLabel(r.kind)}`;
  openForm(`Skip the ${planYear} ${what}`, [
    { name: 'notes', label: 'Reason or notes (optional)', type: 'textarea', maxLength: 500,
      hint: `It stays on the ${planYear} plan marked Skipped, and Undo skip brings it back. Other years are not affected.` },
  ], { notes: r.notes || '' }, async v => {
    await post('plan_status', { planID: id, status: 'skipped', notes: v.notes });
    showToast(`${what} skipped for ${planYear}.`, 'success');
    loadPlan();
  }, 'Skip');
}

async function undoSkipPlan(id) {
  const r = planRow(id);
  try {
    await post('plan_status', { planID: id, status: 'planned' });
    showToast(`${r.label} ${planKindLabel(r.kind)} is back on the ${planYear} plan.`, 'success');
    loadPlan();
  } catch (e) { showToast(e.message, 'error'); }
}

async function unlinkPlan(id) {
  const r = planRow(id);
  if (!await askConfirm(`Unlink ${r.projectName} from the plan? The project is not changed; the row goes back to its planned dates.`)) return;
  try { await post('plan_link', { planID: id, projectID: null }); loadPlan(); } catch (e) { showToast(e.message, 'error'); }
}

function linkPlanExisting(id) {
  const r = planRow(id);
  const list = (PLAN.linkable || []).slice().sort((a, b) => {
    const sa = (a.season === r.seasonKey ? 0 : 1), sb = (b.season === r.seasonKey ? 0 : 1);
    return sa - sb || String(a.projectName).localeCompare(String(b.projectName));
  });
  if (!list.length) { showToast('Every project is already linked to a plan row.', 'info'); return; }
  openForm(`Link a project to ${r.label} ${planKindLabel(r.kind)}`, [
    { name: 'projectID', label: 'Project', type: 'select', options: list.map(p => [p.projectID,
      `${p.projectName}${p.productType ? ` · ${p.productType}` : ''}${p.releaseDate ? ` · ${p.releaseDate}` : ''}${p.season === r.seasonKey ? ' · same season' : ''}`]),
      hint: 'Projects in the same season are listed first. The row then shows the project\'s own dates.' },
  ], {}, async v => {
    await post('plan_link', { planID: id, projectID: Number(v.projectID) });
    showToast('Linked.', 'success');
    loadPlan();
  }, 'Link');
}

// ── Add to Tracker ───────────────────────────────────────────────────────────

function planTypeRow(name) { return (R?.productTypes || []).find(t => t.typeName === name) || null; }
function planPlatformSlug(id) { return (R?.platforms || []).find(p => Number(p.platformID) === Number(id))?.slug || ''; }

function addPlanToTracker(id) {
  const r = planRow(id);
  const type = r.productType || PLAN.kinds[r.kind]?.type || '';
  const channels = (R?.channels || []).filter(c => c.lifecycle !== 'dormant');
  const defChannel = planTypeRow(type)?.defaultChannelID ?? '';
  const isEscape = t => PLAN.typeKinds[t] === 'escape_room';
  const name = r.workingName || '';
  openForm(`Add ${r.label} ${planKindLabel(r.kind)} to the Tracker`, [
    { name: 'projectName', label: 'Project name', required: true },
    { name: 'slug', label: 'Slug', hint: 'Lowercase words and hyphens. Up to 27 characters (100 for an Online Puzzle or Interactive Mystery). Fills in from the name until you type in it.' },
    { name: 'productType', label: 'Type', type: 'select', options: planTypeOptions(r.kind).filter(o => o[0] !== '' || !PLAN.typeKinds[type]).map(o => o[0] ? o : ['', '— Pick a type —']) },
    { name: 'channelID', label: 'Product line', type: 'select', options: [['', '— None —'], ...channels.map(c => [c.channelID, c.name])] },
    { name: 'releaseDate', label: 'Launch date', type: 'date', hint: 'The public launch: Etsy, or the type\'s own store (Shopify, Amazon, the website).' },
    { name: 'patreonDate', label: 'Patreon early access', type: 'date', hint: 'Leave blank for no Patreon early access.', show: v => !isEscape(v.productType) && PLAN.typeKinds[v.productType] !== 'puzzle_book' },
    { name: 'accessLiveDate', label: 'Access Live', type: 'date', hint: 'An escape room\'s full price starts a week after Early Release.', show: v => isEscape(v.productType) },
  ], {
    projectName: name, slug: trackerSlug(name, type), productType: type, channelID: defChannel,
    releaseDate: r.releaseDate, patreonDate: r.patreonEarly ? planAddDays(r.releaseDate, -7) : '',
    accessLiveDate: planAddDays(r.releaseDate, 7),
  }, v => createFromPlan(r, v), 'Add');

  // The slug follows the name (and the type's limit) until it is typed in.
  const nameEl = document.getElementById('rf_projectName');
  const slugEl = document.getElementById('rf_slug');
  const typeEl = document.getElementById('rf_productType');
  let slugTouched = false;
  slugEl.addEventListener('input', () => { slugTouched = true; });
  const follow = () => { if (!slugTouched) slugEl.value = trackerSlug(nameEl.value, typeEl.value); };
  nameEl.addEventListener('input', follow);
  typeEl.addEventListener('change', () => {
    follow();
    const ch = planTypeRow(typeEl.value)?.defaultChannelID;
    if (ch) document.getElementById('rf_channelID').value = String(ch);
  });
  nameEl.focus();
}

async function createFromPlan(r, v) {
  const { project, problems } = await createTrackerProject({ ...v, season: r.seasonKey || null }, {
    kindOf: t => PLAN.typeKinds[t],
    defaultsOf: t => planTypeRow(t)?.defaultPlatforms || [],
    platforms: R?.platforms || [],
    link: { label: 'linking it to the plan', run: pid => post('plan_link', { planID: r.planID, projectID: pid }) },
  });
  if (problems.length) showToast(`Created ${project.projectName}, but ${problems.join(' and ')} failed. Open the project to finish.`, 'warning');
  else showToast(`Created ${project.projectName} in Backlog and linked it to the plan.`, 'success');
  loadPlan();
}

// ── Tabs and start-up ─────────────────────────────────────────────────────────

function selectTab(name) {
  document.querySelectorAll('.reg-tab').forEach(t => t.setAttribute('aria-selected', String(t.dataset.tab === name)));
  document.querySelectorAll('.reg-panel').forEach(p => { p.hidden = p.id !== `panel-${name}`; });
  try { localStorage.setItem('registryTab', name); } catch (e) { /* storage blocked */ }
}

document.addEventListener('DOMContentLoaded', () => {
  document.getElementById('headerBackBtn').addEventListener('click', () => { window.location.href = '/'; });
  document.querySelectorAll('.reg-tab').forEach(t => t.addEventListener('click', () => selectTab(t.dataset.tab)));
  let tab = 'brands';
  try { tab = localStorage.getItem('registryTab') || 'brands'; } catch (e) { /* storage blocked */ }
  if (!document.getElementById(`panel-${tab}`)) tab = 'brands';
  selectTab(tab);

  document.getElementById('regModalClose').addEventListener('click', closeModal);
  document.getElementById('regModalCancel').addEventListener('click', closeModal);
  document.getElementById('regModal').addEventListener('click', e => { if (e.target.id === 'regModal') closeModal(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });
  document.getElementById('regModalForm').addEventListener('submit', async e => {
    e.preventDefault();
    if (!modalSave) { closeModal(); return; }
    const fields = [...document.querySelectorAll('#regModalBody [data-field]')].map(el => el.dataset.field);
    const spec = fields.map(name => {
      const el = document.getElementById(`rf_${name}`);
      return { name, type: el?.type === 'checkbox' ? 'checkbox' : (el?.classList.contains('reg-rows') ? 'rows' : 'text') };
    });
    const values = readForm(spec);
    const btn = document.getElementById('regModalSave');
    btn.disabled = true;
    // The form stays open until the save succeeds, so a refusal (a bad date,
    // a missing prize) keeps everything typed. A save that opens another form
    // (the rename panel) leaves that one open.
    const gen = modalGen;
    try {
      const r = await modalSave(values);
      if (r === false) return;
      if (modalGen === gen) closeModal();
    } catch (err) {
      showToast(err.message, 'error');
    } finally { btn.disabled = false; }
  });

  load();
});
