// js/needs-you.js — a project's Needs You list: what a person still has to do for it.
// Used by the grid's project summary (js/main.js) and the project form
// (js/project-form.js), which both define showToast().
// Data: api/project-action-items.php, which reads and checks off Priorities tasks.

const NeedsYou = (() => {
  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = text;
    return node;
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

  /** Fill `box` with the project's list. Calling it again for another project replaces it. */
  async function load(box, projectId) {
    const mine = Symbol();
    box.needsYou = mine;               // a slower answer for the last project is dropped
    box.replaceChildren(el('p', 'needs-note', 'Loading tasks...'));
    const url = `/api/project-action-items.php?projectId=${projectId}`;
    let tasks, today;
    const folded = new Map();          // kind => whether the person folded it

    // Days until a task is due: negative when it is late, Infinity without a date.
    const daysLeft = due => due ? Math.round((new Date(`${due}T12:00:00`) - new Date(`${today}T12:00:00`)) / 86400000) : Infinity;

    async function complete(task, cb) {
      cb.disabled = true;
      try {
        const res = await fetch(`${url}&itemId=${task.itemID}`, {
          method: 'PUT',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ completed: true }),
        });
        if (!res.ok) throw new Error((await res.json().catch(() => ({}))).error || `HTTP ${res.status}`);
        tasks = tasks.filter(t => t !== task);
        if (box.needsYou === mine) render();
        showToast('Checked off in Priorities.', 'success');
      } catch (err) {
        cb.checked = false;
        cb.disabled = false;
        showToast(`Not checked off: ${err.message}`, 'error');
      }
    }

    function card(task) {
      const row = el('div', 'needs-task');
      const cb = el('input', 'checkbox-input');
      cb.type = 'checkbox';
      cb.setAttribute('aria-label', `Done: ${task.title}`);
      cb.addEventListener('change', () => complete(task, cb));
      const body = el('details', 'needs-body');
      const head = el('summary');
      head.append(el('span', 'needs-title', task.title));
      if (task.dueDate) {
        const year = task.dueDate.slice(0, 4) === today.slice(0, 4) ? {} : { year: 'numeric' };
        head.append(el('span', `needs-due${daysLeft(task.dueDate) < 0 ? ' needs-overdue' : ''}`,
          new Date(`${task.dueDate}T12:00:00`).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', ...year })));
      }
      if (task.campaign) {
        const tag = el('span', 'needs-due', `Shared: ${task.campaign}`);
        tag.title = 'One task for every product in this campaign. Checking it off completes it for all of them.';
        head.append(tag);
      }
      body.append(head);
      if (task.description) body.append(describe(task.description));
      const comment = String(task.description || '').split('First comment to paste:\n')[1];
      if (comment) {
        const copy = el('button', 'btn btn-secondary btn-sm needs-copy', 'Copy the comment');
        copy.type = 'button';          // the form's list sits inside #projectForm
        copy.addEventListener('click', () => navigator.clipboard.writeText(comment.trim())
          .then(() => showToast('Comment copied.', 'success'), () => showToast('Could not copy. Select the text instead.', 'error')));
        body.append(copy);
      }
      // A comment has to be read to be pasted: show it without a click.
      if (task.kind === 'comment' && daysLeft(task.dueDate) <= 0) body.open = true;
      row.append(cb, body);
      return row;
    }

    const lateCount = list => list.filter(t => daysLeft(t.dueDate) < 0).length;

    function render() {
      box.replaceChildren();
      if (!tasks.length) {
        box.append(el('p', 'needs-note', 'Nothing needs you on this project.'));
        return;
      }
      const total = el('p', 'needs-note', `${tasks.length} ${tasks.length === 1 ? 'task' : 'tasks'} to do by hand`);
      if (lateCount(tasks)) total.append(', ', el('span', 'needs-overdue', `${lateCount(tasks)} overdue`));
      box.append(total);
      // The server sends the tasks in group order, soonest first within each.
      [...new Set(tasks.map(t => t.kind))].forEach(kind => {
        const group = tasks.filter(t => t.kind === kind);
        const section = el('details', 'needs-section');
        // Open to start with: what is due within a week.
        section.open = folded.has(kind) ? !folded.get(kind) : daysLeft(group[0].dueDate) <= 7;
        const head = el('summary', 'needs-group', `${group[0].label} (${group.length})`);
        head.addEventListener('click', () => folded.set(kind, section.open));
        if (lateCount(group)) head.append(el('span', 'needs-overdue', `${lateCount(group)} overdue`));
        section.append(head, ...group.map(card));
        box.append(section);
      });
    }

    try {
      const res = await fetch(url);
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
      ({ tasks, today } = data);
      if (box.needsYou === mine) render();
    } catch (err) {
      if (box.needsYou === mine) box.replaceChildren(el('p', 'needs-note needs-overdue', err.message));
    }
  }

  return { load };
})();
