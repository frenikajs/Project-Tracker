// ============================================================================
// js/links.js — the one-off links page.
//
// Paste "Name | URL" lines, get short frenikadevon.com/go/link/<slug> links on
// the clipboard. The server does the parsing (api/links.php -> lib/links.php),
// so there is one set of rules whether the lines were typed here or posted by
// something else later.
//
// The COPY-AS platform governs every Copy button on the page, including the
// automatic copy after adding. It selects between the plain short link and the
// tagged variants the server already sent with each row — nothing here builds
// a URL, so this file cannot disagree with config/utm.php about what a tagged
// link looks like.
// ============================================================================

// Same as js/diagnostics.js: a missing .php file is served as index.php by the
// SPA fallback, which passes res.ok and then fails as malformed JSON somewhere
// unrelated. Check the content type to tell "not uploaded" from a real error.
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
    if (body.trimStart().startsWith('<')) {
      const file = url.split('?')[0];
      throw new Error(`${file} is missing on the server - upload it, then reload.`);
    }
    throw new Error(`${url.split('?')[0]} returned a non-JSON response (HTTP ${res.status}).`);
  }

  let data;
  try {
    data = JSON.parse(body);
  } catch (err) {
    // "Malformed JSON" on its own is a dead end: the response claimed to be
    // JSON, so the cause is almost always something PRINTED ahead of it — a PHP
    // warning or deprecation notice on a host with display_errors on — or an
    // empty body from a json_encode() that failed. Show the start of what
    // actually arrived, which names the cause in one glance.
    const head = body.trim().slice(0, 200);
    const why  = head === ''
      ? 'the response was empty'
      : `the response begins: ${head}`;
    throw new Error(`${url.split('?')[0]} returned malformed JSON — ${why}`);
  }

  if (!res.ok) {
    const detail = data.detail ? ` (${data.detail})` : '';
    throw new Error(`${data.error || `HTTP ${res.status}`}${detail}`);
  }
  return data;
}

let links      = [];
let editingId  = null;
let slugUnlocked = false;

// '' means the plain, untagged short link.
let platform = '';

// ── Copy-as ─────────────────────────────────────────────────────────────────

/**
 * The URL for one link under the current platform.
 *
 * Falls back to the plain link when a platform has no row — which happens to
 * every link already on screen the moment a channel is added to
 * config/utm.php, until the page is reloaded. A plain link is always right;
 * an invented one would not be.
 */
function urlFor(link) {
  if (!platform) return link.prettyUrl;
  const tagged = (link.utm || []).find(u => u.channel === platform);
  return tagged ? tagged.url : link.prettyUrl;
}

function platformLabel(channel) {
  if (!channel) return 'Plain link';
  return channel.charAt(0).toUpperCase() + channel.slice(1);
}

function renderPlatformSelect() {
  const select = document.getElementById('platformSelect');
  select.innerHTML = '';

  const plain = document.createElement('option');
  plain.value = '';
  plain.textContent = 'Plain link (no tag)';
  select.appendChild(plain);

  Object.keys(window.UTM_CHANNELS || {}).forEach(channel => {
    const opt = document.createElement('option');
    opt.value = channel;
    opt.textContent = platformLabel(channel);
    select.appendChild(opt);
  });
}

// ── Clipboard ───────────────────────────────────────────────────────────────

/**
 * Copy text, with the selection fallback js/main.js uses — navigator.clipboard
 * needs a secure context and this app is reachable over plain http on a LAN.
 */
async function copyText(text) {
  if (!text) return false;

  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.cssText = 'position:fixed;opacity:0;pointer-events:none';
    document.body.appendChild(ta);
    ta.select();
    let ok = false;
    try {
      ok = document.execCommand('copy');
    } catch {
      ok = false;
    }
    document.body.removeChild(ta);
    return ok;
  }
}

/** Copy, and flash the button that asked for it. */
async function copyFromButton(text, button) {
  const ok = await copyText(text);
  if (!ok) {
    showToast('Could not copy — select the link and copy it manually.', 'error');
    return;
  }

  const original = button.dataset.label || button.textContent;
  button.dataset.label = original;
  button.textContent = 'Copied';
  button.classList.add('is-copied');
  clearTimeout(button._copyTimer);
  button._copyTimer = setTimeout(() => {
    button.textContent = original;
    button.classList.remove('is-copied');
  }, 1500);
}

// ── The list ────────────────────────────────────────────────────────────────

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str;
  return div.innerHTML;
}

function visibleLinks() {
  const q = document.getElementById('linkSearch').value.trim().toLowerCase();
  if (!q) return links;

  return links.filter(l =>
    l.name.toLowerCase().includes(q) ||
    l.slug.toLowerCase().includes(q) ||
    l.url.toLowerCase().includes(q)
  );
}

function renderLinks() {
  const list  = document.getElementById('linkList');
  const empty = document.getElementById('linkEmpty');
  const count = document.getElementById('linkCount');

  document.getElementById('linkLoading').style.display = 'none';

  const shown = visibleLinks();
  count.textContent = links.length
    ? `${shown.length} of ${links.length} link${links.length === 1 ? '' : 's'}`
    : '';

  list.innerHTML = '';

  if (shown.length === 0) {
    empty.textContent = links.length
      ? 'No links match that search.'
      : 'No links yet. Paste some above.';
    empty.style.display = 'block';
    return;
  }
  empty.style.display = 'none';

  shown.forEach(link => {
    const url = urlFor(link);

    const row = document.createElement('div');
    row.className = 'link-row';
    row.dataset.id = link.linkID;

    const name = document.createElement('span');
    name.className = 'link-name';
    name.textContent = link.name;
    name.title = link.name;

    // The short link, in the platform currently selected. The full value is in
    // the title and in the clipboard; the row ellipsises rather than wrapping.
    const short = document.createElement('span');
    short.className = 'utm-url link-short';
    short.textContent = url;
    short.title = url;

    // Where it actually goes. Shown small and second: it is the thing being
    // hidden behind the short link, but it is also the only way to tell two
    // similarly-named links apart.
    const target = document.createElement('a');
    target.className = 'link-target';
    target.href = link.url;
    target.target = '_blank';
    target.rel = 'noopener noreferrer';
    target.textContent = link.url;
    target.title = `Open ${link.url}`;

    const actions = document.createElement('div');
    actions.className = 'link-actions';

    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'btn btn-secondary btn-sm utm-copy';
    copy.textContent = 'Copy';
    copy.title = `Copy the ${platformLabel(platform)} version`;
    copy.addEventListener('click', () => copyFromButton(urlFor(link), copy));

    const utm = document.createElement('button');
    utm.type = 'button';
    utm.className = 'btn btn-secondary btn-sm';
    utm.textContent = '🎯';
    utm.title = 'All platform links';
    utm.setAttribute('aria-label', `All platform links for ${link.name}`);
    utm.addEventListener('click', () => openUtmModal(link));

    const edit = document.createElement('button');
    edit.type = 'button';
    edit.className = 'btn btn-secondary btn-sm';
    edit.textContent = 'Edit';
    edit.addEventListener('click', () => openEditModal(link));

    actions.append(copy, utm, edit);
    row.append(name, short, target, actions);
    list.appendChild(row);
  });
}

async function loadLinks() {
  try {
    links = await apiJson('/api/links.php');
    renderLinks();
  } catch (err) {
    document.getElementById('linkLoading').style.display = 'none';
    showToast(err.message, 'error');
  }
}

// ── Adding ──────────────────────────────────────────────────────────────────

/**
 * Post the pasted block, then put the new links on the clipboard.
 *
 * The copy is the whole point of the page, so it happens without being asked
 * for — and it includes links that already existed, because re-pasting a list
 * to get it back onto the clipboard is exactly what someone would do.
 */
async function addLinks() {
  const input = document.getElementById('pasteInput');
  const text  = input.value.trim();

  if (!text) {
    showToast('Paste at least one link first.', 'error');
    input.focus();
    return;
  }

  const button = document.getElementById('addLinksBtn');
  button.disabled = true;
  button.textContent = 'Adding…';

  try {
    const res = await apiJson('/api/links.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ text }),
    });

    const landed = [...(res.added || []), ...(res.existing || [])];

    // Reload rather than splicing: the server decides the slugs (a clash gets
    // a -2), so what came back is the truth about what exists now.
    await loadLinks();

    if (landed.length) {
      const copied = await copyText(landed.map(urlFor).join('\n'));
      input.value = '';

      const what = `${landed.length} link${landed.length === 1 ? '' : 's'}`;
      const as   = platform ? ` (${platformLabel(platform)})` : '';
      const kept = (res.existing || []).length
        ? ` ${res.existing.length} already existed.`
        : '';

      showToast(
        copied ? `${what} copied${as}.${kept}` : `${what} added, but the clipboard was blocked.${kept}`,
        copied ? 'success' : 'error'
      );
    }

    // Bad lines are reported one by one and the good ones still landed, so the
    // box is only cleared when something worked. Nothing is silently dropped.
    if ((res.errors || []).length) {
      const first = res.errors[0];
      showToast(
        res.errors.length === 1
          ? `Line ${first.line}: ${first.error}`
          : `${res.errors.length} lines could not be added — first was line ${first.line}: ${first.error}`,
        'error'
      );
    }
  } catch (err) {
    showToast(err.message, 'error');
  } finally {
    button.disabled = false;
    button.textContent = 'Add & Copy';
  }
}

async function copyAllShown() {
  const shown = visibleLinks();
  if (!shown.length) {
    showToast('Nothing to copy.', 'error');
    return;
  }

  const button = document.getElementById('copyAllBtn');
  await copyFromButton(shown.map(urlFor).join('\n'), button);
}

// ── The platform-links dialog ───────────────────────────────────────────────

function openUtmModal(link) {
  document.getElementById('utmModalName').textContent = link.name;

  const list = document.getElementById('utmList');
  list.innerHTML = '';

  const rows = [
    { channel: '', url: link.prettyUrl },
    ...(link.utm || []),
  ];

  rows.forEach(entry => {
    const row = document.createElement('div');
    // puzzle-link-row wraps the URL instead of ellipsising it — these differ
    // only in their last parameter, which is exactly what an ellipsis eats.
    row.className = 'utm-row puzzle-link-row';

    const label = document.createElement('span');
    label.className = 'utm-channel';
    label.textContent = platformLabel(entry.channel);

    const url = document.createElement('span');
    url.className = 'utm-url';
    url.textContent = entry.url;
    url.title = entry.url;

    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'btn btn-secondary btn-sm utm-copy';
    copy.textContent = 'Copy';
    copy.addEventListener('click', () => copyFromButton(entry.url, copy));

    // Saves a PNG of THIS row's link, tag included, so a printed symbol
    // carries the same attribution the copied link does.
    const qr = document.createElement('button');
    qr.type = 'button';
    qr.className = 'btn btn-secondary btn-sm btn-qr';
    qr.textContent = '▦';
    qr.title = `Save a QR code for the ${platformLabel(entry.channel)} link`;
    qr.setAttribute('aria-label', qr.title);
    qr.addEventListener('click', () => downloadLinkQr(link, entry.channel, qr));

    row.append(label, url, copy, qr);
    list.appendChild(row);
  });

  setUtmMsg('');
  document.getElementById('utmModal').style.display = 'flex';
  // A long list opened after a scrolled one must start at the top.
  document.querySelector('#utmModal .modal-body').scrollTop = 0;
}

function setUtmMsg(text, kind = '') {
  const el = document.getElementById('utmMsg');
  el.textContent = text;
  el.className = `landing-modal-msg${kind ? ' ' + kind : ''}`;
}

/**
 * Save one link's QR code as a PNG.
 *
 * Fetched as a blob rather than pointed at with <a download>: the endpoint
 * answers text/plain on failure, and a plain link would navigate away to that
 * message. Same arrangement as downloadPuzzleQr() in js/project-form.js.
 */
async function downloadLinkQr(link, channel, button) {
  const label = platformLabel(channel);
  button.disabled = true;
  setUtmMsg(`Building the ${label} QR code…`);

  try {
    const res = await fetch(`/api/link-qr.php?id=${link.linkID}&channel=${encodeURIComponent(channel)}`);
    if (!res.ok) throw new Error((await res.text()) || `HTTP ${res.status}`);

    const blob = await res.blob();
    // The server's filename (slug-channel-qr.png) keeps a folder of saved
    // symbols sortable.
    const match    = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '');
    const fileName = match ? match[1] : `${link.slug}${channel ? '-' + channel : ''}-qr.png`;

    const href = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href     = href;
    a.download = fileName;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(href);

    setUtmMsg(`Saved ${fileName}.`);
  } catch (err) {
    console.error(err);
    setUtmMsg(`Could not build that QR code: ${err.message}`, 'is-error');
  } finally {
    button.disabled = false;
  }
}

function closeUtmModal() {
  document.getElementById('utmModal').style.display = 'none';
}

// ── Editing ─────────────────────────────────────────────────────────────────

function setEditMsg(text, kind = '') {
  const el = document.getElementById('editMsg');
  el.textContent = text;
  el.className = `landing-modal-msg${kind ? ' ' + kind : ''}`;
}

function openEditModal(link) {
  editingId    = link.linkID;
  slugUnlocked = false;

  document.getElementById('editName').value = link.name;
  document.getElementById('editUrl').value  = link.url;

  const slug = document.getElementById('editSlug');
  slug.value    = link.slug;
  slug.disabled = true;

  document.getElementById('unlockSlugBtn').style.display = '';
  setEditMsg('');

  document.getElementById('editModal').style.display = 'flex';
  document.getElementById('editName').focus();
}

function closeEditModal() {
  document.getElementById('editModal').style.display = 'none';
  editingId = null;
}

async function saveLink() {
  if (editingId === null) return;

  const payload = {
    name: document.getElementById('editName').value.trim(),
    url:  document.getElementById('editUrl').value.trim(),
  };

  // The slug is only ever SENT when it was deliberately unlocked. Omitting it
  // is what makes a rename leave every posted copy of the link working — see
  // the PUT handler in api/links.php.
  if (slugUnlocked) {
    payload.slug = document.getElementById('editSlug').value.trim();
  }

  const button = document.getElementById('saveLinkBtn');
  button.disabled = true;

  try {
    await apiJson(`/api/links.php?id=${editingId}`, {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });

    closeEditModal();
    await loadLinks();
    showToast('Link saved.', 'success');
  } catch (err) {
    setEditMsg(err.message, 'is-error');
  } finally {
    button.disabled = false;
  }
}

async function deleteLink() {
  if (editingId === null) return;

  const link = links.find(l => l.linkID === editingId);
  const name = link ? link.name : 'this link';

  // Said plainly: there is no undo, and the damage is out in the world rather
  // than in this database.
  if (!await askConfirm(`Delete "${name}"?\n\nEvery copy of its short link already posted will stop working.`, { ok: 'Delete', danger: true })) {
    return;
  }

  try {
    await apiJson(`/api/links.php?id=${editingId}`, { method: 'DELETE' });
    closeEditModal();
    await loadLinks();
    showToast('Link deleted.', 'success');
  } catch (err) {
    setEditMsg(err.message, 'is-error');
  }
}

// ── Toast ───────────────────────────────────────────────────────────────────

function showToast(message, type = 'info') {
  const toast = document.getElementById('toast');
  toast.textContent = message;
  toast.className = `toast toast-${type} show`;
  setTimeout(() => toast.classList.remove('show'), 3500);
}

// ── Wiring ──────────────────────────────────────────────────────────────────

document.addEventListener('DOMContentLoaded', () => {
  renderPlatformSelect();
  loadLinks();

  document.getElementById('addLinksBtn').addEventListener('click', addLinks);
  document.getElementById('copyAllBtn').addEventListener('click', copyAllShown);

  // Ctrl/Cmd+Enter submits the paste box — it is a textarea, so Enter is a
  // newline and has to stay one.
  document.getElementById('pasteInput').addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
      e.preventDefault();
      addLinks();
    }
  });

  document.getElementById('platformSelect').addEventListener('change', (e) => {
    platform = e.target.value;
    renderLinks();
  });

  document.getElementById('linkSearch').addEventListener('input', renderLinks);

  document.getElementById('closeUtmModal').addEventListener('click', closeUtmModal);
  document.getElementById('utmDoneBtn').addEventListener('click', closeUtmModal);

  document.getElementById('closeEditModal').addEventListener('click', closeEditModal);
  document.getElementById('cancelEditBtn').addEventListener('click', closeEditModal);
  document.getElementById('saveLinkBtn').addEventListener('click', saveLink);
  document.getElementById('deleteLinkBtn').addEventListener('click', deleteLink);

  document.getElementById('unlockSlugBtn').addEventListener('click', async () => {
    if (!await askConfirm('Changing the slug changes the link itself.\n\nEvery copy of the old one already posted will stop working. Continue?')) {
      return;
    }
    slugUnlocked = true;
    const slug = document.getElementById('editSlug');
    slug.disabled = false;
    slug.focus();
    document.getElementById('unlockSlugBtn').style.display = 'none';
    setEditMsg('The old link will stop working once you save.');
  });

  // Click the backdrop or press Escape to dismiss either dialog.
  [['editModal', closeEditModal], ['utmModal', closeUtmModal]].forEach(([id, close]) => {
    document.getElementById(id).addEventListener('click', (e) => {
      if (e.target.id === id) close();
    });
  });

  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (document.getElementById('editModal').style.display === 'flex') closeEditModal();
    if (document.getElementById('utmModal').style.display === 'flex') closeUtmModal();
  });

  document.getElementById('headerBackBtn').addEventListener('click', () => {
    window.location.href = '/';
  });

  document.getElementById('logoutBtn').addEventListener('click', async () => {
    await fetch('/api/auth.php?action=logout', { method: 'POST' });
    window.location.href = '/login.html';
  });
});
