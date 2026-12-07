/* ui.js: shared helpers (top bar, sign-in guard, notifications, toasts, form errors). */

const ICONS = {
  print: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/></svg>',
  home: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg>',
  jobs: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/></svg>',
  user: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>',
  bell: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10.3 21a2 2 0 0 0 3.4 0"/></svg>',
  out: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>',
  check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5L20 7"/></svg>',
  queue: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h10"/></svg>',
  hand: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12V8a2 2 0 0 0-4 0M16 8V5a2 2 0 0 0-4 0v3M12 8V4a2 2 0 0 0-4 0v9l-2-2a2 2 0 0 0-3 3l5 5h8a4 4 0 0 0 4-4v-3a2 2 0 0 0-4 0"/></svg>',
  scan: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2M7 12h10"/></svg>',
};

const UI = {
  ICONS,

  STATUS_LABELS: {
    pending_payment: 'Awaiting payment',
    queued: 'In queue',
    printing: 'Printing',
    ready: 'Ready for pickup',
    claimed: 'Claimed',
    cancelled: 'Cancelled',
    unclaimed: 'Unclaimed',
    open: 'Open',
    closed: 'Closed',
    out_of_paper: 'Out of paper',
    maintenance: 'Maintenance',
    replied: 'Replied',
  },

  // ---------- formatting ----------
  esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  },
  peso(n) {
    return '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  },
  int(n) { return Number(n || 0).toLocaleString('en-PH'); },
  date(dt) {
    if (!dt) return '';
    const d = new Date(String(dt).replace(' ', 'T'));
    return d.toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  },
  time(dt) {
    if (!dt) return '';
    const d = new Date(String(dt).replace(' ', 'T'));
    return d.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
  },
  ago(dt) {
    if (!dt) return '';
    const s = Math.round((Date.now() - new Date(String(dt).replace(' ', 'T')).getTime()) / 1000);
    if (s < 45) return 'just now';
    if (s < 3600) return Math.round(s / 60) + ' min ago';
    if (s < 86400) return Math.round(s / 3600) + ' h ago';
    return UI.date(dt);
  },
  chip(status, label) {
    return `<span class="chip chip-${UI.esc(status)}">${UI.esc(label || UI.STATUS_LABELS[status] || status)}</span>`;
  },
  modeLabel(mode) {
    return { bw: 'Black & white', color: 'Full color', auto: 'ColorSense' }[mode] || mode;
  },
  params() { return new URLSearchParams(location.search); },

  // ---------- auth guard ----------
  homeFor(role) {
    return { student: '/app/', staff: '/staff/', admin: '/admin/' }[role] || '/';
  },
  /** Call at the top of a protected page. Redirects to login (or the right home) if needed. */
  requireAuth(roles) {
    // The real check happens on the server (httpOnly cookie); this only avoids drawing a page for nobody.
    const user = API.user();
    if (!user) {
      location.href = '/login.html?next=' + encodeURIComponent(location.pathname + location.search);
      throw new Error('redirecting');
    }
    if (roles && !roles.includes(user.role)) {
      location.href = UI.homeFor(user.role);
      throw new Error('redirecting');
    }
    return user;
  },
  async signOut() {
    await API.signOut();
    location.href = '/login.html';
  },

  // ---------- page shell ----------
  /** Renders the top bar; active = the current nav item. */
  mountShell(active) {
    const user = API.user();
    const navByRole = {
      student: [['home', 'Home', '/app/', ICONS.home], ['print', 'Print', '/app/print.html', ICONS.print], ['jobs', 'My jobs', '/app/jobs.html', ICONS.jobs], ['profile', 'Profile', '/app/profile.html', ICONS.user]],
      staff: [['queue', 'Queue board', '/staff/', ICONS.queue]],
      admin: [['dashboard', 'Admin', '/admin/', ICONS.home], ['queue', 'Queue board', '/staff/', ICONS.queue]],
    };
    const items = navByRole[user?.role] || [];
    const nav = items.map(([key, label, href]) => `<a href="${href}" ${key === active ? 'aria-current="page"' : ''}>${label}</a>`).join('');
    const subtitle = user?.role === 'staff' ? (user.station_name || 'Staff') : user?.role === 'admin' ? 'Administrator' : (user?.student_no || 'Student');

    const header = document.createElement('header');
    header.className = 'topbar';
    header.innerHTML = `
      <div class="wrap">
        <a class="brand" href="${UI.homeFor(user?.role)}"><span class="inkmark" aria-hidden="true"><i></i><i></i><i></i><i></i></span>UniPrint</a>
        <nav class="nav" aria-label="Main">${nav}</nav>
        <div class="topbar-right">
          <span class="live-pill" id="livePill" hidden title="Updates arrive instantly (Server-Sent Events)"><i></i>Live</span>
          <div class="who"><b>${UI.esc(user?.name || '')}</b>${UI.esc(subtitle)}</div>
          <button class="icon-btn" id="bellBtn" aria-label="Notifications" aria-expanded="false">${ICONS.bell}<span class="badge-dot" id="bellCount" hidden>0</span></button>
          <button class="icon-btn" id="signOutBtn" aria-label="Sign out" title="Sign out">${ICONS.out}</button>
        </div>
      </div>
      <div class="notif-panel" id="notifPanel" hidden></div>`;
    document.body.prepend(header);
    header.querySelector('#signOutBtn').addEventListener('click', UI.signOut);

    if (user?.role === 'student') {
      const tabs = document.createElement('nav');
      tabs.className = 'tabbar';
      tabs.setAttribute('aria-label', 'Main');
      tabs.innerHTML = items.map(([key, label, href, icon]) => `<a href="${href}" ${key === active ? 'aria-current="page"' : ''}>${icon}<span>${label}</span></a>`).join('');
      document.body.append(tabs);
    }
    UI.bell.init();
  },

  // ---------- live updates (one Server-Sent Events connection per page) ----------
  /* UI.live.subscribe('job:UP-7F3K2Q', (data, type) => ...) returns an unsubscribe function.
     All subscriptions share one EventSource to /api/stream. The server pushes an event the moment
     something changes; pages keep a slow poll as a safety net in case the stream is unavailable. */
  live: {
    subs: new Map(),          // channel -> Set of callbacks
    es: null,
    lastId: 0,
    failures: 0,
    timer: null,
    TYPES: ['job.updated', 'queue.updated', 'station.updated', 'notification'],

    subscribe(channel, fn) {
      if (!this.subs.has(channel)) this.subs.set(channel, new Set());
      this.subs.get(channel).add(fn);
      this.reconnectSoon();
      return () => {
        this.subs.get(channel)?.delete(fn);
        if (!this.subs.get(channel)?.size) this.subs.delete(channel);
        this.reconnectSoon();
      };
    },
    reconnectSoon(delay = 0) {
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.connect(), delay);
    },
    connect() {
      this.es?.close();
      this.es = null;
      const channels = [...this.subs.keys()];
      if (!channels.length || !window.EventSource) { this.show(false); return; }
      const url = `/api/stream?channels=${encodeURIComponent(channels.join(','))}${this.lastId ? '&last_event_id=' + this.lastId : ''}`;
      const es = new EventSource(url);
      this.es = es;
      const track = (e) => { if (e.lastEventId) this.lastId = Number(e.lastEventId); };
      es.addEventListener('hello', (e) => { track(e); this.failures = 0; this.show(true); });
      this.TYPES.forEach((type) => es.addEventListener(type, (e) => {
        track(e);
        let data = {};
        try { data = JSON.parse(e.data); } catch { /* ignore */ }
        this.subs.get(data.channel)?.forEach((fn) => fn(data, type));
      }));
      es.onerror = () => {
        // CONNECTING = normal: the server ended this round and the browser reconnects by itself.
        if (es.readyState !== EventSource.CLOSED) return;
        // CLOSED = the server refused (usually the 15-minute access token expired). Refresh and retry.
        this.show(false);
        this.failures++;
        if (this.failures > 4) return;   // give up; the pages' fallback polling keeps working
        API.refresh().finally(() => this.reconnectSoon(1500 * this.failures));
      };
    },
    show(on) {
      const pill = document.getElementById('livePill');
      if (pill) pill.hidden = !on;
    },
  },

  // ---------- notifications bell (live; a slow poll is the fallback) ----------
  bell: {
    lastSeenId: Number(sessionStorage.getItem('uniprint.lastNotif') || 0),
    open: false,
    init() {
      const btn = document.getElementById('bellBtn');
      const panel = document.getElementById('notifPanel');
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        this.open = !this.open;
        panel.hidden = !this.open;
        btn.setAttribute('aria-expanded', String(this.open));
        if (this.open) this.refresh();
      });
      document.addEventListener('click', (e) => {
        if (this.open && !panel.contains(e.target)) { this.open = false; panel.hidden = true; btn.setAttribute('aria-expanded', 'false'); }
      });
      this.refresh();
      const me = API.user();
      if (me?.id) UI.live.subscribe(`user:${me.id}`, () => this.refresh());
      UI.poll(() => this.refresh(), 60000);
    },
    async refresh() {
      let data;
      try { data = await API.get('/api/notifications?limit=12'); } catch { return; }
      const count = document.getElementById('bellCount');
      count.hidden = data.unread_count === 0;
      count.textContent = data.unread_count > 9 ? '9+' : data.unread_count;

      // Pop a browser notification for anything new since the last check
      const newest = data.items[0]?.id || 0;
      if (this.lastSeenId && newest > this.lastSeenId) {
        data.items.filter((n) => n.id > this.lastSeenId && !n.read).reverse().forEach((n) => {
          UI.toast(n.title);
          if ('Notification' in window && Notification.permission === 'granted') {
            const pop = new Notification(n.title, { body: n.body, icon: '/assets/img/icon.svg' });
            pop.onclick = () => { window.focus(); if (n.link) location.href = n.link; };
          }
          document.dispatchEvent(new CustomEvent('uniprint:notification', { detail: n }));
        });
      }
      this.lastSeenId = Math.max(this.lastSeenId, newest);
      sessionStorage.setItem('uniprint.lastNotif', String(this.lastSeenId));

      const panel = document.getElementById('notifPanel');
      const canAsk = 'Notification' in window && Notification.permission === 'default';
      panel.innerHTML = `
        <header><b>Notifications</b>
          <span class="row">${canAsk ? '<button class="btn btn-ghost btn-sm" id="notifAllow">Turn on pop-ups</button>' : ''}
          ${data.unread_count ? '<button class="btn btn-ghost btn-sm" id="notifReadAll">Mark all read</button>' : ''}</span>
        </header>
        ${data.items.length ? data.items.map((n) => `
          <a class="notif-item ${n.read ? '' : 'unread'}" href="${UI.esc(n.link || '#')}" data-id="${n.id}">
            <b>${UI.esc(n.title)}</b><span class="muted">${UI.esc(n.body)}</span><br><time>${UI.ago(n.created_at)}</time>
          </a>`).join('') : '<p class="muted small" style="padding:1rem">Updates about your print jobs will show up here.</p>'}`;
      panel.querySelector('#notifReadAll')?.addEventListener('click', async () => { await API.post('/api/notifications/read-all'); this.refresh(); });
      panel.querySelector('#notifAllow')?.addEventListener('click', async () => { await Notification.requestPermission(); this.refresh(); });
      panel.querySelectorAll('.notif-item').forEach((a) => a.addEventListener('click', () => {
        API.patch(`/api/notifications/${a.dataset.id}/read`).catch(() => {});
      }));
    },
  },

  // ---------- polling that pauses when the tab is hidden ----------
  poll(fn, ms) {
    let timer = setInterval(() => { if (!document.hidden) fn(); }, ms);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) fn(); });
    return () => clearInterval(timer);
  },

  // ---------- toasts ----------
  toast(message, type = 'info') {
    let box = document.querySelector('.toasts');
    if (!box) {
      box = document.createElement('div');
      box.className = 'toasts';
      box.setAttribute('role', 'status');
      box.setAttribute('aria-live', 'polite');
      document.body.append(box);
    }
    const t = document.createElement('div');
    t.className = `toast ${type}`;
    t.textContent = message;
    box.append(t);
    setTimeout(() => t.remove(), type === 'error' ? 6000 : 4000);
  },

  /** Show an API error: field messages under inputs, the rest in a toast or banner. */
  showError(err, form = null) {
    UI.clearErrors(form);
    if (form && err.fields && Object.keys(err.fields).length) {
      let shown = 0;
      for (const [name, msg] of Object.entries(err.fields)) {
        const input = form.querySelector(`[name="${name}"]`);
        const field = input?.closest('.field');
        if (field) {
          field.classList.add('has-error');
          const p = document.createElement('p');
          p.className = 'field-error';
          p.textContent = msg;
          field.append(p);
          shown++;
        }
      }
      if (shown) { form.querySelector('.has-error .input, .has-error .select, .has-error .textarea')?.focus(); return; }
    }
    const banner = form?.querySelector('.form-error');
    if (banner) { banner.textContent = err.message; banner.hidden = false; return; }
    UI.toast(err.message || 'Something went wrong.', 'error');
  },
  clearErrors(form) {
    if (!form) return;
    form.querySelectorAll('.has-error').forEach((f) => f.classList.remove('has-error'));
    form.querySelectorAll('.field-error').forEach((p) => p.remove());
    const banner = form.querySelector('.form-error');
    if (banner) banner.hidden = true;
  },

  /** Disable a button with a spinner while an async action runs. */
  async busy(button, fn) {
    if (!button) return fn();
    button.disabled = true;
    button.classList.add('is-loading');
    try { return await fn(); } finally { button.disabled = false; button.classList.remove('is-loading'); }
  },

  formData(form) {
    return Object.fromEntries(new FormData(form).entries());
  },

  _config: null,
  async config() {
    if (!this._config) this._config = await API.get('/api/config');
    return this._config;
  },
};

window.UI = UI;
