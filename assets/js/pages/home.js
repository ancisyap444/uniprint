/* Student home: GET /api/jobs?scope=active, GET /api/stations, GET /api/me/stats */
(async function () {
  const user = UI.requireAuth(['student']);
  UI.mountShell('home');

  const hour = new Date().getHours();
  const greet = hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';
  document.getElementById('hello').textContent = `${greet}, ${user.name.split(' ')[0]}`;

  /** One row in a job list. Shared with the "My jobs" page. */
  window.jobRow = function (j) {
    const q = j.queue || {};
    const detail = j.status === 'queued' && q.position ? `#${q.position} in line, about ${q.eta_minutes} min`
      : j.status === 'ready' ? `Waiting for you at ${j.station.name}`
      : j.status === 'pending_payment' ? 'Waiting for GCash payment'
      : `${j.station.name}, ${UI.date(j.timestamps.created_at)}`;
    return `
      <a class="jobrow" href="/app/job.html?ref=${encodeURIComponent(j.ref)}" data-s="${j.status}">
        <span class="bar" aria-hidden="true"></span>
        <span class="t"><b>${UI.esc(j.title)}</b><span>${UI.esc(j.ref)}, ${j.pages_selected} ${j.pages_selected === 1 ? 'page' : 'pages'}. ${UI.esc(detail)}</span></span>
        <span class="r">${UI.chip(j.status, j.status_label)}<span class="small num">${UI.peso(j.amount)}</span></span>
      </a>`;
  };

  async function loadActive() {
    const box = document.getElementById('active');
    try {
      const { jobs } = await API.get('/api/jobs?scope=active');
      document.getElementById('helloSub').textContent = jobs.length === 0
        ? 'Nothing printing right now.'
        : jobs.some((j) => j.status === 'ready')
          ? 'You have a print waiting for pickup.'
          : `You have ${jobs.length} ${jobs.length === 1 ? 'job' : 'jobs'} in progress.`;
      box.innerHTML = jobs.length ? jobs.map(window.jobRow).join('') : `
        <div class="empty">
          <h3>No jobs in progress</h3>
          <p>Upload a PDF or photo and we'll show you the price before you send it.</p>
          <a class="btn" href="/app/print.html">Start a print job</a>
        </div>`;
    } catch (err) {
      box.innerHTML = `<p class="form-error">${UI.esc(err.message)}</p>`;
    }
  }

  async function loadStations() {
    try {
      const { stations } = await API.get('/api/stations');
      document.getElementById('stations').innerHTML = stations.map((s) => `
        <div class="mini-station">
          <div><b>${UI.esc(s.name)}</b><br><span class="xsmall muted">${s.accepting_jobs ? `${s.jobs_in_queue} in line` : UI.esc(s.status_note || UI.STATUS_LABELS[s.status])}</span></div>
          <div class="right">${s.accepting_jobs ? `<b class="num">${s.wait_minutes}</b><span class="xsmall muted"> min</span>` : UI.chip(s.status)}</div>
        </div>`).join('');
    } catch { /* non-critical */ }
  }

  async function loadEco() {
    try {
      const { stats } = await API.get('/api/me/stats');
      if (!stats.jobs) return;
      document.getElementById('ecoCard').hidden = false;
      document.getElementById('badge').textContent = `${stats.badge.icon} ${stats.badge.name}`;
      document.getElementById('eco').innerHTML = `
        <dt>Sheets saved by duplex</dt><dd class="num">${UI.int(stats.sheets_saved)}</dd>
        <dt>Pages printed</dt><dd class="num">${UI.int(stats.pages_printed)}</dd>
        <dt>Jobs</dt><dd class="num">${UI.int(stats.jobs)}</dd>
        <dt>Spent</dt><dd class="num">${UI.peso(stats.total_spent)}</dd>`;
    } catch { /* optional */ }
  }

  loadActive();
  loadStations();
  loadEco();
  UI.poll(() => { loadActive(); loadStations(); }, 10000);
})();
