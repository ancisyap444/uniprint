/* api.js: the one place the frontend calls the UniPrint API.

   Sign-in: the server keeps the session in httpOnly cookies, which JavaScript cannot read,
   so an XSS bug cannot steal it. The browser sends them by itself. When the 15-minute access
   token expires the API answers 401; we call /api/auth/refresh once (it rotates the refresh
   cookie) and repeat the request. Only the user's public profile is kept in localStorage,
   for drawing the page.

   Retries: requests that change data can carry an Idempotency-Key. If the network drops,
   the same request is sent again with the same key, and the server makes sure it only runs once. */

class ApiError extends Error {
  constructor(status, code, message, fields = {}) {
    super(message);
    this.status = status;   // HTTP status code, e.g. 422
    this.code = code;       // machine-readable code, e.g. "validation_failed"
    this.fields = fields;   // per-field messages, e.g. { email: "Enter a valid email address." }
  }
}

const API = {
  // Same server that serves the pages, so the base is empty ("/api/..." is relative).
  base: '',

  USER_KEY: 'uniprint.user',

  // ---- Who is signed in (public profile only; the session itself is in httpOnly cookies) ----
  user() {
    try { return JSON.parse(localStorage.getItem(this.USER_KEY) || 'null'); } catch { return null; }
  },
  setUser(user) { localStorage.setItem(this.USER_KEY, JSON.stringify(user)); },
  clearUser() { localStorage.removeItem(this.USER_KEY); },

  /** A random id for Idempotency-Key (crypto.randomUUID needs HTTPS, so fall back to getRandomValues). */
  newKey() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const b = crypto.getRandomValues(new Uint8Array(16));
    return [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
  },

  // ---- The core request function ----
  /**
   * options: form (FormData upload), raw (return the Response), redirectOn401,
   *          idempotencyKey (string) or idempotent: true (make a key for this call)
   */
  async request(method, path, body = undefined, options = {}) {
    const { form = null, raw = false, redirectOn401 = true } = options;
    const key = options.idempotencyKey || (options.idempotent ? this.newKey() : null);
    const headers = { Accept: 'application/json' };
    if (key) headers['Idempotency-Key'] = key;

    let payload;
    if (form) {
      payload = form;                      // FormData (file upload): the browser sets the multipart header itself
    } else if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      payload = JSON.stringify(body);
    }

    // Safe to repeat after a network error: reads, and writes protected by an Idempotency-Key.
    const canRetry = method === 'GET' || !!key;
    let res;
    for (let attempt = 0; ; attempt++) {
      try {
        res = await fetch(this.base + path, { method, headers, body: payload, credentials: 'same-origin' });
        break;
      } catch (networkError) {
        if (!canRetry || attempt >= 2) {
          throw new ApiError(0, 'network_error', 'Cannot reach the UniPrint server. Check your connection and that the server is running.');
        }
        await new Promise((r) => setTimeout(r, 600 * (attempt + 1) ** 2));
      }
    }

    // Access token expired? Refresh the session once and repeat the request.
    if (res.status === 401 && !options._refreshed && !path.startsWith('/api/auth/') && this.user()) {
      if (await this.refresh()) {
        return this.request(method, path, body, { ...options, idempotencyKey: key, _refreshed: true });
      }
    }

    if (raw && res.ok) return res;         // e.g. downloading a file as a Blob

    // 204 No Content has no body
    const data = res.status === 204 ? null : await res.json().catch(() => null);

    if (!res.ok) {
      const err = data?.error || {};
      if (res.status === 401 && redirectOn401 && this.user() && !path.startsWith('/api/auth/login')) {
        this.clearUser();
        const next = encodeURIComponent(location.pathname + location.search);
        location.href = `/login.html?expired=1&next=${next}`;
      }
      throw new ApiError(res.status, err.code || 'http_' + res.status, err.message || `Request failed (HTTP ${res.status}).`, err.fields || {});
    }
    return data;
  },

  /** Swap the refresh cookie for a new access cookie. Several callers share one request. */
  _refreshing: null,
  refresh() {
    if (!this._refreshing) {
      this._refreshing = fetch(this.base + '/api/auth/refresh', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(async (res) => {
          if (!res.ok) return false;
          const data = await res.json().catch(() => null);
          if (data?.user) this.setUser(data.user);
          return true;
        })
        .catch(() => false)
        .finally(() => { setTimeout(() => { this._refreshing = null; }, 0); });
    }
    return this._refreshing;
  },

  /** Ends the session on the server (revokes it, clears the cookies) and forgets the user. */
  async signOut() {
    try { await fetch(this.base + '/api/auth/logout', { method: 'POST', credentials: 'same-origin' }); } catch { /* offline: still sign out locally */ }
    this.clearUser();
  },

  // ---- Shortcuts for each HTTP method ----
  get(path)                 { return this.request('GET', path); },
  post(path, body, opts)    { return this.request('POST', path, body ?? {}, opts); },
  put(path, body, opts)     { return this.request('PUT', path, body ?? {}, opts); },
  patch(path, body, opts)   { return this.request('PATCH', path, body ?? {}, opts); },
  del(path)                 { return this.request('DELETE', path); },

  /** Upload a file with multipart/form-data. extra = other form fields. */
  upload(path, file, extra = {}) {
    const form = new FormData();
    form.append('file', file);
    for (const [k, v] of Object.entries(extra)) form.append(k, v);
    return this.request('POST', path, undefined, { form });
  },

  /** Download something that is not JSON (e.g. the PDF for staff), returned as a Blob. */
  async blob(path) {
    const res = await this.request('GET', path, undefined, { raw: true });
    return res.blob();
  },
};

// Older versions kept the token itself in localStorage. Remove it if it is still there.
localStorage.removeItem('uniprint.token');

window.API = API;
window.ApiError = ApiError;
