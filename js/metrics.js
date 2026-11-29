// ── Flow metrics: time-in-status, current dwell, and lead time per project ───

function showToast(message, type = 'info') {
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

// Human-readable duration from seconds: "3d 4h", "5h 20m", "45m", or "—".
function formatDuration(sec) {
  if (sec === null || sec === undefined) return '—';
  sec = Math.max(0, Math.floor(sec));
  const d = Math.floor(sec / 86400);
  const h = Math.floor((sec % 86400) / 3600);
  const m = Math.floor((sec % 3600) / 60);
  if (d > 0) return `${d}d ${h}h`;
  if (h > 0) return `${h}h ${m}m`;
  if (m > 0) return `${m}m`;
  return '<1m';
}

async function loadMetrics() {
  try {
    const res = await fetch('/api/metrics.php');
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const data = await res.json();
    render(data);
  } catch (err) {
    console.error(err);
    showToast('Failed to load metrics: ' + err.message, 'error');
  }
  document.getElementById('metricsLoading').style.display = 'none';
  document.getElementById('metricsContent').style.display = 'block';
}

function render(data) {
  const avg = data.averages || {};
  const cards = [
    { label: 'Avg time In Progress', value: formatDuration(avg.timeInProgressSec) },
    { label: 'Avg time In Review',   value: formatDuration(avg.timeInReviewSec) },
    { label: 'Avg lead time (Next→Done)', value: formatDuration(avg.leadTimeSec) },
  ];
  document.getElementById('metricsAverages').innerHTML = cards.map(c =>
    `<div class="metric-card">` +
      `<span class="metric-value">${escapeHtml(c.value)}</span>` +
      `<span class="metric-label">${escapeHtml(c.label)}</span>` +
    `</div>`
  ).join('');

  const projects = data.projects || [];
  document.getElementById('metricsCount').textContent =
    `${projects.length} project${projects.length !== 1 ? 's' : ''}`;

  const tbody = document.getElementById('metricsTableBody');
  tbody.innerHTML = '';
  projects.forEach(p => {
    const tr = document.createElement('tr');
    // Emphasise dwell for cards actively sitting in In Progress / Review.
    const dwellCls = (p.currentStatus === 'In Progress' || p.currentStatus === 'Review')
      ? ' class="metric-dwell-active"' : '';
    tr.innerHTML =
      `<td data-label="Project">${escapeHtml(p.projectName)}</td>` +
      `<td data-label="Lane">${escapeHtml(p.lane || '—')}</td>` +
      `<td data-label="Status">${escapeHtml(p.currentStatus || '—')}</td>` +
      `<td data-label="In Current Status"${dwellCls}>${escapeHtml(formatDuration(p.currentDwellSec))}</td>` +
      `<td data-label="Time In Progress">${escapeHtml(formatDuration(p.timeInProgressSec))}</td>` +
      `<td data-label="Time In Review">${escapeHtml(formatDuration(p.timeInReviewSec))}</td>` +
      `<td data-label="Lead Time">${escapeHtml(formatDuration(p.leadTimeSec))}</td>`;
    tbody.appendChild(tr);
  });
}

document.addEventListener('DOMContentLoaded', () => {
  loadMetrics();
  document.getElementById('logoutBtn').addEventListener('click', async () => {
    await fetch('/api/auth.php?action=logout', { method: 'POST' });
    window.location.href = '/login.html';
  });
});
