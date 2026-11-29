document.addEventListener('DOMContentLoaded', () => {
  const form        = document.getElementById('loginForm');
  const passwordEl  = document.getElementById('password');
  const errorEl     = document.getElementById('loginError');
  const loginBtn    = document.getElementById('loginBtn');

  passwordEl.focus();

  form.addEventListener('submit', async (e) => {
    e.preventDefault();

    const password = passwordEl.value;
    errorEl.style.display  = 'none';
    loginBtn.disabled      = true;
    loginBtn.textContent   = 'Signing in...';

    try {
      const res = await fetch('/api/auth.php?action=login', {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({ password }),
      });

      if (res.ok) {
        window.location.href = '/';
        return;
      }
      // Only a 401 means the password was checked and was wrong. Everything
      // else used to print "Incorrect password" too, so a busy host (its
      // "temporarily unavailable" page is a 502/503/504) or the lockout after
      // too many tries (429) read as a wrong password nobody had typed.
      let message;
      if (res.status === 401) {
        message = 'Incorrect password. Please try again.';
        passwordEl.value = '';
      } else if (res.status === 429) {
        let data = {};
        try { data = await res.json(); } catch { /* not JSON */ }
        message = (data.error || 'Too many attempts.') + ' (Locked for 15 minutes after 8 wrong tries.)';
      } else {
        message = `The server is busy and did not check your password (HTTP ${res.status}). `
                + 'Wait a moment and try again.';
      }
      errorEl.textContent   = message;
      errorEl.style.display = 'block';
      passwordEl.focus();
    } catch {
      errorEl.textContent   = 'Connection error. Please try again.';
      errorEl.style.display = 'block';
    } finally {
      loginBtn.disabled     = false;
      loginBtn.textContent  = 'Sign In';
    }
  });
});
