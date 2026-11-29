// Wraps window.fetch for every authenticated page. Loaded before every other
// script, so none of the page scripts has to remember either job:
//
//  1. Adds this session's CSRF token to every same-origin fetch that changes
//     something. The token comes from <meta name="csrf-token">, printed by
//     csrfMetaTag() in config/auth_check.php; requireAuth() refuses a POST,
//     PUT or DELETE without it. A write refused because that token went stale
//     (`csrfExpired`) fetches the current one and is retried once.
//
//  2. Lets at most MAX_INFLIGHT requests to this app's /api/ run at once per
//     tab; the rest wait their turn. Every request holds a PHP process on the
//     shared host while it runs, and the project form alone fires ~16 on load,
//     so a few reloads in a row used to take every process the package had
//     ("the page you are looking for is temporarily unavailable"). A request
//     whose AbortSignal fires while it is still waiting never reaches the
//     server at all.
(function () {
  if (typeof window.fetch !== 'function') return;

  const meta = document.querySelector('meta[name="csrf-token"]');
  let token = meta ? meta.content : '';
  let refreshing = null;
  const nativeFetch = window.fetch.bind(window);
  const SAFE = ['GET', 'HEAD', 'OPTIONS'];
  const MAX_INFLIGHT = 4;

  let inflight = 0;
  const waiting = [];

  function pump() {
    while (inflight < MAX_INFLIGHT && waiting.length) {
      const job = waiting.shift();
      if (job.cancelled) continue;
      inflight++;
      job.start();
    }
  }

  function limited(input, init) {
    const signal = init && init.signal;
    return new Promise((resolve, reject) => {
      const job = {
        cancelled: false,
        start() {
          if (signal) signal.removeEventListener('abort', onAbort);
          nativeFetch(input, init)
            .then(resolve, reject)
            .finally(() => { inflight--; pump(); });
        },
      };
      function onAbort() {
        job.cancelled = true;
        reject(signal.reason || new DOMException('The operation was aborted.', 'AbortError'));
      }
      if (signal) {
        if (signal.aborted) { onAbort(); return; }
        signal.addEventListener('abort', onAbort, { once: true });
      }
      waiting.push(job);
      pump();
    });
  }

  window.fetch = function (input, init) {
    const isRequest = typeof Request !== 'undefined' && input instanceof Request;
    const method = String((init && init.method) || (isRequest ? input.method : 'GET')).toUpperCase();
    let url;
    try {
      url = new URL(isRequest ? input.url : String(input), window.location.href);
    } catch (e) {
      return nativeFetch(input, init);
    }
    if (url.origin !== window.location.origin) {
      return nativeFetch(input, init);
    }
    const send = url.pathname.startsWith('/api/') ? limited : nativeFetch;
    if (SAFE.includes(method) || (!token && isRequest)) {
      return send(input, init);
    }
    const withToken = () => {
      const headers = new Headers((init && init.headers) || (isRequest ? input.headers : undefined));
      if (token) headers.set('X-CSRF-Token', token);
      return Object.assign({}, init, { headers });
    };
    // A Request's body can be read only once, so only plain (url, init) calls
    // are retried; every page script here makes those.
    if (isRequest) return send(input, withToken());
    return (token ? Promise.resolve() : refreshToken())
      .then(() => send(input, withToken()))
      .then(res => retryIfExpired(res, () => send(input, withToken())));
  };

  // The page's token belongs to the session it was loaded in. Signing in again
  // in another tab (or through the connector's consent screen) starts a new
  // session with a new token, and every write from this tab then came back
  // "Security token missing or expired" until it was reloaded. Now a write
  // refused for that reason fetches the current token and is sent once more.
  function retryIfExpired(res, again) {
    if (res.status !== 403) return res;
    return res.clone().json().catch(() => ({})).then(body => {
      if (!body || !body.csrfExpired) return res;
      const before = token;
      return refreshToken().then(() => {
        if (!token || token === before) return res;
        return again().then(second => {
          if (second.status !== 403) return second;
          return second.clone().json().catch(() => ({})).then(b => {
            if (!b || !b.csrfExpired) return second;
            // A token the server handed out a moment ago was refused: the
            // session is not being saved between requests (a host problem),
            // which no reload would fix either.
            return new Response(JSON.stringify({
              error: 'The server refused a fresh security token, so it is not keeping your session between requests. Sign out and back in; if it persists, the host\'s session storage needs checking.',
              csrfExpired: true,
            }), { status: 403, headers: { 'Content-Type': 'application/json' } });
          });
        });
      });
    });
  }

  // One request for the current token, however many writes are waiting on it.
  function refreshToken() {
    if (!refreshing) {
      refreshing = nativeFetch('/api/csrf-token.php', { credentials: 'same-origin', cache: 'no-store' })
        .then(r => (r.ok ? r.json() : {}))
        .then(d => {
          if (d && typeof d.token === 'string' && d.token) {
            token = d.token;
            if (meta) meta.content = token;
          }
        })
        .catch(() => {})
        .finally(() => { refreshing = null; });
    }
    return refreshing;
  }
})();
