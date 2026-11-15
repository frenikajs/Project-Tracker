// ============================================================
// The registry's health banner on the grid and the board
// (docs/Registry_Spec.md §12). Asks api/registry.php for the warning
// counts (cached 10 minutes on the server) and, when there are any, shows
// one line linking to Registry > Health. Silent on any failure: a banner
// must never get in the way of the page it sits on.
// ============================================================
(function () {
  const el = document.getElementById('registryHealthBanner');
  if (!el) return;
  fetch('/api/registry.php?resource=health-summary', { credentials: 'same-origin' })
    .then(r => (r.ok ? r.json() : null))
    .then(d => {
      if (!d || !d.warn) return;
      const top = Object.entries(d.codes || {}).sort((a, b) => b[1] - a[1]).slice(0, 3)
        .map(([code, n]) => `${code.replace(/_/g, ' ')} (${n})`).join(', ');
      el.innerHTML = '';
      const a = document.createElement('a');
      a.href = 'registry.php';
      a.textContent = `Registry: ${d.warn} warning${d.warn === 1 ? '' : 's'} — ${top}. Open Registry › Health`;
      a.addEventListener('click', () => { try { localStorage.setItem('registryTab', 'health'); } catch (e) { /* storage blocked */ } });
      el.appendChild(a);
      el.hidden = false;
    })
    .catch(() => {});
})();
