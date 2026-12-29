// ============================================================================
// js/confirm-dialog.js — askConfirm(), the page's own "Are you sure?" dialog.
//
// window.confirm() is not used anywhere in this app: some app windows block
// browser dialogs, and confirm() then answers "cancel" at once without showing
// anything, so a button that asks first looked dead (Remove on the product
// image, 2026-12-11; Archive before that). askConfirm() draws the same
// .modal-overlay / .modal the rest of the app uses, built on first use, so a
// page only has to load this file (after js/csrf.js, before its own scripts).
//
//   if (!await askConfirm('Delete this?', { ok: 'Delete', danger: true })) return;
//
// Resolves true on the OK button, false on Cancel, ✕, Escape or a click
// outside. Enter presses OK. Line breaks in the message are kept. One dialog
// at a time: asking while one is open answers the open one "cancel" first.
// ============================================================================

(function () {
  let overlay = null;
  let pending = null;   // the open dialog's done(), or null

  function build() {
    overlay = document.createElement('div');
    overlay.className = 'modal-overlay';
    overlay.id = 'askConfirmModal';
    overlay.style.display = 'none';
    overlay.style.zIndex = '2000';   // above any modal that asked
    overlay.innerHTML =
      '<div class="modal" role="alertdialog" aria-modal="true" aria-labelledby="askConfirmTitle" aria-describedby="askConfirmMsg">'
      + '<div class="modal-header">'
      +   '<h2 class="modal-title" id="askConfirmTitle"></h2>'
      +   '<button type="button" class="modal-close" data-answer="no" aria-label="Close">\u2715</button>'
      + '</div>'
      + '<div class="modal-body"><p class="action-subtitle" id="askConfirmMsg" style="white-space: pre-line;"></p></div>'
      + '<div class="modal-footer">'
      +   '<button type="button" class="btn btn-secondary" data-answer="no" id="askConfirmCancel">Cancel</button>'
      +   '<button type="button" class="btn btn-primary" data-answer="yes" id="askConfirmOk">OK</button>'
      + '</div>'
      + '</div>';
    document.body.appendChild(overlay);
    overlay.addEventListener('click', e => {
      if (!pending) return;
      if (e.target === overlay) return pending(false);
      const b = e.target.closest('[data-answer]');
      if (b) pending(b.dataset.answer === 'yes');
    });
    document.addEventListener('keydown', e => {
      if (!pending) return;
      if (e.key === 'Escape') { e.preventDefault(); pending(false); }
      else if (e.key === 'Enter' && document.activeElement?.id !== 'askConfirmCancel') { e.preventDefault(); pending(true); }
    });
  }

  window.askConfirm = function (message, opts = {}) {
    if (!overlay) build();
    if (pending) pending(false);
    const ok = overlay.querySelector('#askConfirmOk');
    overlay.querySelector('#askConfirmTitle').textContent  = opts.title || 'Are you sure?';
    overlay.querySelector('#askConfirmMsg').textContent    = String(message ?? '');
    overlay.querySelector('#askConfirmCancel').textContent = opts.cancel || 'Cancel';
    ok.textContent = opts.ok || 'OK';
    ok.className   = 'btn ' + (opts.danger ? 'btn-danger' : 'btn-primary');
    const returnFocus = document.activeElement;
    overlay.style.display = 'flex';
    ok.focus();
    return new Promise(resolve => {
      pending = answer => {
        pending = null;
        overlay.style.display = 'none';
        if (returnFocus && typeof returnFocus.focus === 'function') returnFocus.focus();
        resolve(answer);
      };
    });
  };
})();
