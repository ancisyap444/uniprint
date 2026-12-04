/* Landing page: live station queues (GET /api/stations) and campus eco stats (GET /api/stats/eco). */
(async function () {
  const user = API.user();
  if (user && API.token()) {
    // Already signed in: point the header buttons at the right place
    const home = UI.homeFor(user.role);
    document.getElementById('signInLink').textContent = 'Open UniPrint';
    document.getElementById('signInLink').href = home;
    document.getElementById('startLink').hidden = true;
  }

  async function loadStations() {
    const board = document.getElementById('stationBoard');
    try {
      const { stations } = await API.get('/api/stations');
      board.innerHTML = stations.map((s) => `
        <article class="station-card">
          <div class="spread"><h3>${UI.esc(s.name)}</h3>${UI.chip(s.status)}</div>
          <p class="muted small" style="margin:0">${UI.esc(s.location)}<br>Open ${UI.esc(s.hours)}, ${s.color_capable ? 'color and B&amp;W' : 'B&amp;W only'}</p>
          ${s.accepting_jobs
            ? `<div class="wait"><b>${s.wait_minutes}</b><span class="muted">min wait, ${s.jobs_in_queue} ${s.jobs_in_queue === 1 ? 'job' : 'jobs'} in line</span></div>`
            : `<p class="small" style="margin:0">${UI.esc(s.status_note || 'Not taking new jobs right now.')}</p>`}
        </article>`).join('');
      document.getElementById('stationsUpdated').textContent = 'Updated ' + new Date().toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' });
    } catch (err) {
      board.innerHTML = `<div class="empty"><h3>Station status is unavailable</h3><p>${UI.esc(err.message)}</p></div>`;
    }
  }

  async function loadEco() {
    try {
      const eco = await API.get('/api/stats/eco');
      if (!eco.sheets_saved_by_duplex) return;
      document.getElementById('eco').hidden = false;
      document.getElementById('ecoSheets').textContent = UI.int(eco.sheets_saved_by_duplex);
      document.getElementById('ecoStats').innerHTML = `
        <dt>Jobs printed</dt><dd class="num">${UI.int(eco.jobs_printed)}</dd>
        <dt>Pages printed</dt><dd class="num">${UI.int(eco.pages_printed)}</dd>
        <dt>Sheets used</dt><dd class="num">${UI.int(eco.sheets_used)}</dd>
        <dt>Trees' worth of paper saved</dt><dd class="num">${eco.trees_saved}</dd>`;
    } catch { /* optional section */ }
  }

  loadStations();
  loadEco();
  UI.poll(loadStations, 20000);
})();
