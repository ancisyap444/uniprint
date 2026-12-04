/* =====================================================================
   api.js — the ONE place where the frontend talks to the UniPrint REST API.

   Every page calls the backend through this helper, e.g.
       const data = await API.get('/api/stations');
       const res  = await API.post('/api/jobs', { file_id: 4, station_id: 1, payment_method: 'cash' });

   What it does for every request:
     1. builds the full URL (API.base + path)
     2. sends JSON:            header  Content-Type: application/json   + JSON.stringify(body)
     3. sends the login token: header  Authorization: Bearer <token>    (if the user is signed in)
     4. reads the JSON reply
     5. if the status is not 2xx, throws an ApiError with the server's message, code and field errors
     6. if the server says 401 (token missing/expired), signs the user out and sends them to the login page
   ===================================================================== */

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
  // If the API lived on another domain you would put it here, e.g. "https://uniprint.dcism.org".
  base: '',

  TOKEN_KEY: 'uniprint.token',
  USER_KEY: 'uniprint.user',

  // ---- Session (the JWT is kept in localStorage so it survives page reloads) ----
  token() { return localStorage.getItem(this.TOKEN_KEY); },
  user() {
    try { return JSON.parse(localStorage.getItem(this.USER_KEY) || 'null'); } catch { return null; }
  },
  setSession(token, user) {
    localStorage.setItem(this.TOKEN_KEY, token);
    localStorage.setItem(this.USER_KEY, JSON.stringify(user));
  },
  clearSession() {
    localStorage.removeItem(this.TOKEN_KEY);
    localStorage.removeItem(this.USER_KEY);
  },

  // ---- The core request function ----
  async request(method, path, body = undefined, { form = null, raw = false, redirectOn401 = true } = {}) {
    const headers = { Accept: 'application/json' };
    const token = this.token();
    if (token) headers.Authorization = `Bearer ${token}`;

    let payload;
    if (form) {
      payload = form;                      // FormData (file upload): the browser sets the multipart header itself
    } else if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      payload = JSON.stringify(body);
    }

    let res;
    try {
      res = await fetch(this.base + path, { method, headers, body: payload });
    } catch (networkError) {
      throw new ApiError(0, 'network_error', 'Cannot reach the UniPrint server. Check your connection and that the server is running.');
    }

    if (raw && res.ok) return res;         // e.g. downloading a file as a Blob

    // 204 No Content has no body
    const data = res.status === 204 ? null : await res.json().catch(() => null);

    if (!res.ok) {
      const err = data?.error || {};
      if (res.status === 401 && redirectOn401 && token) {
        this.clearSession();
        const next = encodeURIComponent(location.pathname + location.search);
        location.href = `/login.html?expired=1&next=${next}`;
      }
      throw new ApiError(res.status, err.code || 'http_' + res.status, err.message || `Request failed (HTTP ${res.status}).`, err.fields || {});
    }
    return data;
  },

  // ---- Shortcuts for each HTTP method ----
  get(path)          { return this.request('GET', path); },
  post(path, body)   { return this.request('POST', path, body ?? {}); },
  put(path, body)    { return this.request('PUT', path, body ?? {}); },
  patch(path, body)  { return this.request('PATCH', path, body ?? {}); },
  del(path)          { return this.request('DELETE', path); },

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

window.API = API;
window.ApiError = ApiError;
