// js/needs-you.js — the running list of hand work (needs-you.php).
// Data: api/needs-you.php, which reads and checks off Priorities tasks.

const $ = id => document.getElementById(id);
let tasks = [];
let today = '';

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text != null) node.textContent = text;
  return node;
}

function showToast(message, type = 'success') {
  const toast = $('toast');
  toast.textContent = message;
  toast.className = `toast toast-${type} show`;
  setTimeout(() => toast.classList.remove('show'), 4500);
}

const day = (iso, opts) => new Date(`${iso}T12:00:00`).toLocaleDateString('en-US', opts);

function groupOf(due) {
  if (!due) return 'No date';
  if (due < today) return 'Overdue';
  if (due === today) return 'Today';
  const days = Math.round((new Date(`${due}T12:00:00`) - new Date(`${today}T12:00:00`)) / 86400000);
  return days <= 7 ? 'Next 7 days' : day(due, { month: 'long', year: 'numeric' });
}

// The description as text, with its web addresses clickable.
function describe(text) {
  const box = el('div', 'needs-desc');
  String(text).split(/(https?:\/\/[^\s<>"]+)/).forEach((part, i) => {
    if (i % 2) {
      const a = el('a', '', part);
      a.href = part;
      a.target = '_blank';
      a.rel = 'noopener';
      box.appendChild(a);
    } else {
      box.appendChild(document.createTextNode(part));
    }
  });
  return box;
}

function card(task) {
  const row = el('div', 'needs-task');
  const cb = el('input', 'checkbox-input');
  cb.type = 'checkbox';
  cb.setAttribute('aria-label', `Done: ${task.title}`);
  cb.addEventListener('change', () => complete(task, cb));
  const body = el('details', 'needs-body');
  const head = el('summary');
  head.append(el('span', `needs-kind needs-kind-${task.kind}`, task.label), el('span', 'needs-title', task.title));
  if (task.dueDate) head.append(el('span', 'needs-due', day(task.dueDate, { weekday: 'short', month: 'short', day: 'numeric' })));
  body.append(head);
  if (task.description) body.append(describe(task.description));
  const comment = String(task.description || '').split('First comment to paste:\n')[1];
  if (comment) {
    const copy = el('button', 'btn btn-secondary btn-sm needs-copy', 'Copy the comment');
    copy.type = 'button';
    copy.addEventListener('click', () => navigator.clipboard.writeText(comment.trim())
      .then(() => showToast('Comment copied.'), () => showToast('Could not copy. Select the text instead.', 'error')));
    body.append(copy);
  }
  if (task.projectID) {
    const a = el('a', 'needs-project', `Open ${task.category}`);
    a.href = `project-form.php?id=${task.projectID}`;
    body.append(a);
  }
  // A comment has to be read to be pasted: show it without a click.
  if (task.kind === 'comment' && task.dueDate && task.dueDate <= today) body.open = true;
  row.append(cb, body);
  return row;
}

function render() {
  const kind = $('kindFilter').value;
  const product = $('productFilter').value;
  const shown = tasks.filter(t => (!kind || t.kind === kind) && (!product || t.category === product));
  const list = $('needsList');
  list.replaceChildren();
  if (!shown.length) list.append(el('p', 'todos-empty', tasks.length ? 'Nothing matches these filters.' : 'Nothing needs you right now.'));
  let group = null;
  shown.forEach(t => {
    const name = groupOf(t.dueDate);
    if (name !== group) {
      group = name;
      const count = shown.filter(x => groupOf(x.dueDate) === name).length;
      list.append(el('h2', `needs-group${name === 'Overdue' ? ' needs-overdue' : ''}`, `${name} (${count})`));
    }
    list.append(card(t));
  });
}

function fillFilter(select, pairs) {
  [...new Map(pairs)].sort((a, b) => a[1].localeCompare(b[1])).forEach(([value, label]) => select.append(new Option(label, value)));
}

async function complete(task, cb) {
  cb.disabled = true;
  try {
    const res = await fetch(`/api/needs-you.php?id=${task.itemID}`, {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ completed: true }),
    });
    if (!res.ok) throw new Error((await res.json().catch(() => ({}))).error || `HTTP ${res.status}`);
    tasks = tasks.filter(t => t !== task);
    render();
    showToast('Checked off in Priorities.');
  } catch (err) {
    cb.checked = false;
    cb.disabled = false;
    showToast(`Not checked off: ${err.message}`, 'error');
  }
}

document.addEventListener('DOMContentLoaded', async () => {
  $('kindFilter').addEventListener('change', render);
  $('productFilter').addEventListener('change', render);
  $('logoutBtn').addEventListener('click', async () => {
    await fetch('/api/auth.php?action=logout', { method: 'POST' });
    window.location.href = '/login.html';
  });
  try {
    const res = await fetch('/api/needs-you.php');
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    ({ tasks, today } = data);
    fillFilter($('kindFilter'), tasks.map(t => [t.kind, t.label]));
    fillFilter($('productFilter'), tasks.filter(t => t.category).map(t => [t.category, t.category]));
    render();
  } catch (err) {
    $('needsError').textContent = err.message;
    $('needsError').hidden = false;
  } finally {
    $('needsLoading').style.display = 'none';
  }
});
