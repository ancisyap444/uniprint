/* New print job page.
   API: GET /api/config, GET /api/stations, POST /api/files (upload),
        POST /api/quotes (live price), POST /api/jobs (submit) */
(async function () {
  UI.requireAuth(['student']);
  UI.mountShell('print');

  const $ = (id) => document.getElementById(id);
  const form = $('jobForm');
  const state = {
    file: null,
    fileId: null,
    pageCount: 0,
    detected: new Set(),   // ColorSense result
    excluded: new Set(),   // pages the student tapped off
    analyzing: false,
    quote: null,
    stations: [],
    reco: null,            // smart station picker result for the current options
    userPicked: false,     // the student chose a station by hand: stop auto-switching
    submitKey: null,       // Idempotency-Key for "Send to printer" (kept across network retries)
    cfg: { max_upload_mb: 25, min_online_amount: 20 },
  };

  try { state.cfg = await UI.config(); } catch { /* keep defaults */ }
  $('maxMb').textContent = state.cfg.max_upload_mb;

  // ------------------------------------------------------------ stations
  async function loadStations() {
    try {
      const { stations } = await API.get('/api/stations');
      state.stations = stations;
      renderStations();
    } catch (err) {
      $('stations').innerHTML = `<p class="form-error">${UI.esc(err.message)}</p>`;
    }
  }

  function renderStations() {
    const mode = form.color_mode.value;
    const current = form.querySelector('input[name="station_id"]:checked')?.value;
    const reco = state.reco ? Object.fromEntries(state.reco.stations.map((r) => [r.id, r])) : {};
    const usable = state.stations.filter((s) => s.accepting_jobs && (mode === 'bw' || s.color_capable) && (reco[s.id]?.eligible ?? true));

    // Keep the student's own choice while it still works; otherwise take the smart pick.
    let pick = current;
    const currentOk = usable.some((s) => String(s.id) === current);
    if (!currentOk || (!state.userPicked && state.reco?.recommended_id)) {
      pick = state.reco?.recommended_id && usable.some((s) => s.id === state.reco.recommended_id)
        ? state.reco.recommended_id
        : usable.slice().sort((a, b) => a.wait_minutes - b.wait_minutes)[0]?.id;
    }

    $('stations').innerHTML = state.stations.map((s) => {
      const r = reco[s.id];
      const colorBlocked = mode !== 'bw' && !s.color_capable;
      const disabled = !s.accepting_jobs || colorBlocked || (r && !r.eligible);
      const why = !s.accepting_jobs ? (UI.STATUS_LABELS[s.status] + (s.status_note ? ': ' + s.status_note : ''))
        : colorBlocked ? 'Black & white only'
        : r && !r.eligible ? r.blockers.join(', ')
        : r ? [...r.reasons, ...r.notes].join(' · ') || s.location
        : s.location;
      const bars = Math.min(5, s.jobs_in_queue);
      const badges = r ? r.badges.filter((b) => b === 'recommended' || (b === 'fastest' && !r.badges.includes('recommended'))) : [];
      const minutes = r ? r.ready_in_minutes : s.wait_minutes;
      return `
        <label class="station-opt ${disabled ? 'is-closed' : ''} ${badges.includes('recommended') ? 'is-best' : ''}">
          <input type="radio" name="station_id" value="${s.id}" ${String(s.id) === String(pick) ? 'checked' : ''} ${disabled ? 'disabled' : ''}>
          <span class="radio" aria-hidden="true"></span>
          <span><b>${UI.esc(s.name)}</b>${badges.map((b) => ` <span class="pick-badge ${b}">${b === 'recommended' ? 'Best pick' : 'Fastest'}</span>`).join('')}<br><span class="xsmall muted">${UI.esc(why)}</span>
            <span class="load ${s.jobs_in_queue >= 4 ? 'busy' : ''}" aria-hidden="true">${[1, 2, 3, 4, 5].map((i) => `<i class="${i <= bars ? 'on' : ''}"></i>`).join('')}</span></span>
          <span class="wait">${disabled ? '' : r
            ? (minutes >= 90   // a long wait (e.g. the station is closed) reads better as a clock time
              ? `<b>${UI.esc(r.ready_by)}</b><span class="xsmall muted">ready at</span>`
              : `<b>${minutes}<span class="xsmall"> min</span></b><span class="xsmall muted">ready ~${UI.esc(r.ready_by)}</span>`)
            : `<b>${minutes}<span class="xsmall"> min</span></b><span class="xsmall muted">${s.jobs_in_queue} in line</span>`}</span>
        </label>`;
    }).join('');
  }

  // A tap on a station means "I want this one": stop moving the selection for them.
  $('stations').addEventListener('change', (e) => { if (e.target.name === 'station_id') state.userPicked = true; });

  // ------------------------------------------------------------ smart station picker
  // POST /api/stations/recommend: when would THIS job be ready at each station, and which can print it?
  let recoSeq = 0;
  async function fetchReco() {
    if (!state.pageCount) return;
    const seq = ++recoSeq;
    try {
      const reco = await API.post('/api/stations/recommend', optionsBody());
      if (seq !== recoSeq) return;
      state.reco = reco;
      renderStations();
    } catch { /* keep the plain list */ }
  }

  // ------------------------------------------------------------ file handling
  const dz = $('dropzone');
  ['dragenter', 'dragover'].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); dz.classList.add('is-over'); }));
  ['dragleave', 'drop'].forEach((ev) => dz.addEventListener(ev, (e) => { e.preventDefault(); dz.classList.remove('is-over'); }));
  dz.addEventListener('drop', (e) => { if (e.dataTransfer.files[0]) handleFile(e.dataTransfer.files[0]); });
  $('fileInput').addEventListener('change', (e) => { if (e.target.files[0]) handleFile(e.target.files[0]); });
  $('changeFile').addEventListener('click', () => { $('fileInput').value = ''; $('fileInput').click(); });
  $('sampleBtn').addEventListener('click', async (e) => {
    e.preventDefault();
    const blob = await (await fetch('/assets/samples/sample-report.pdf')).blob();
    handleFile(new File([blob], 'sample-report.pdf', { type: 'application/pdf' }));
  });

  async function handleFile(file) {
    const okTypes = ['application/pdf', 'image/jpeg', 'image/png'];
    if (!okTypes.includes(file.type)) {
      UI.toast('Only PDF, JPG and PNG files can be printed. Export Word or PowerPoint files to PDF first.', 'error');
      return;
    }
    if (file.size > state.cfg.max_upload_mb * 1024 * 1024) {
      UI.toast(`That file is larger than ${state.cfg.max_upload_mb} MB.`, 'error');
      return;
    }
    Object.assign(state, { file, fileId: null, pageCount: 0, detected: new Set(), excluded: new Set(), quote: null });
    $('pageRange').value = '';
    dz.hidden = true;
    $('docArea').hidden = false;
    $('fileName').textContent = file.name;
    $('fileExt').textContent = file.type === 'application/pdf' ? 'PDF' : file.type === 'image/png' ? 'PNG' : 'JPG';
    $('fileMeta').textContent = (file.size / 1024 / 1024).toFixed(2) + ' MB, reading pages…';
    if (!$('title').value || $('title').dataset.auto === '1') {
      $('title').value = file.name.replace(/\.[^.]+$/, '');
      $('title').dataset.auto = '1';
    }
    $('thumbs').innerHTML = '';
    updateSubmit();

    // 1) open the file in the browser to count pages and draw thumbnails
    let doc = null;
    try {
      if (file.type === 'application/pdf') {
        doc = await ColorSense.openPdf(file);
        state.pageCount = doc.pageCount;
      } else {
        state.pageCount = 1;
      }
    } catch (err) {
      UI.toast('This file could not be opened: ' + err.message, 'error');
      resetFile();
      return;
    }
    $('fileMeta').textContent = `${(file.size / 1024 / 1024).toFixed(2)} MB, ${state.pageCount} ${state.pageCount === 1 ? 'page' : 'pages'}`;
    buildThumbs();
    requestQuote();

    // 2) upload to the API at the same time
    upload(file);

    // 3) ColorSense: render each page and check it for color
    analyze(doc, file);
  }

  async function upload(file) {
    const bar = $('uploadProgress').firstElementChild;
    $('uploadProgress').hidden = false;
    bar.style.width = '35%';
    const slow = setTimeout(() => { bar.style.width = '80%'; }, 600);
    try {
      const { file: saved } = await API.upload('/api/files', file, { client_page_count: state.pageCount });
      if (state.file !== file) return;   // user switched files meanwhile
      state.fileId = saved.id;
      if (saved.page_count !== state.pageCount) {
        state.pageCount = saved.page_count;   // the server's count wins
        buildThumbs();
      }
      bar.style.width = '100%';
      setTimeout(() => { $('uploadProgress').hidden = true; }, 400);
      $('fileMeta').textContent += ', uploaded';
      requestQuote();
    } catch (err) {
      UI.toast(err.fields?.file || err.message, 'error');
      resetFile();
    } finally {
      clearTimeout(slow);
      updateSubmit();
    }
  }

  function resetFile() {
    Object.assign(state, { file: null, fileId: null, pageCount: 0 });
    dz.hidden = false;
    $('docArea').hidden = true;
    $('receipt').innerHTML = '<p class="muted small" style="margin:0">Upload a file to see the price.</p>';
    updateSubmit();
  }

  function buildThumbs() {
    const box = $('thumbs');
    box.innerHTML = '';
    for (let p = 1; p <= state.pageCount; p++) {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'thumb';
      b.dataset.page = p;
      b.setAttribute('aria-pressed', 'true');
      b.setAttribute('aria-label', `Page ${p}`);
      b.innerHTML = `<span class="pg"><span class="scanning"></span></span><span class="pn">${p}</span>`;
      b.addEventListener('click', () => togglePage(p));
      box.append(b);
    }
    syncThumbs();
  }

  async function analyze(doc, file) {
    state.analyzing = true;
    $('colorsense').hidden = false;
    $('csTitle').textContent = 'Checking pages for color';
    $('csBody').textContent = '';
    const limit = Math.min(state.pageCount, 300);   // very long files: check the first 300 pages
    for (let p = 1; p <= limit; p++) {
      if (state.file !== file) return;
      let canvas;
      try {
        canvas = doc ? await doc.renderPage(p) : await ColorSense.renderImage(file);
      } catch {
        continue;
      }
      const isColor = ColorSense.isColorCanvas(canvas);
      if (isColor) state.detected.add(p);
      const thumb = $('thumbs').querySelector(`[data-page="${p}"]`);
      if (thumb) {
        const pg = thumb.querySelector('.pg');
        pg.innerHTML = '';
        pg.append(canvas);
        if (isColor) {
          thumb.classList.add('is-color');
          pg.insertAdjacentHTML('beforeend', '<span class="ink" title="Color page"></span>');
          thumb.setAttribute('aria-label', `Page ${p}, color`);
        }
      }
      $('csBody').textContent = ` ${p} of ${limit} checked`;
      if (p % 5 === 0) requestQuote();
    }
    state.analyzing = false;
    const n = state.detected.size;
    $('csTitle').textContent = n === 0
      ? 'No color found. Every page can print in black & white.'
      : `ColorSense found ${n} color ${n === 1 ? 'page' : 'pages'}: ${compress([...state.detected])}`;
    $('csBody').textContent = n === 0 ? '' : ' Only these are charged at the color rate.';
    if (n === 0 && form.color_mode.value === 'auto') {
      form.querySelector('input[name="color_mode"][value="bw"]').checked = true;
      onModeChange();
    }
    requestQuote();
  }

  // ------------------------------------------------------------ page selection
  function togglePage(p) {
    if (state.excluded.has(p)) state.excluded.delete(p);
    else if (state.excluded.size < state.pageCount - 1) state.excluded.add(p);
    $('pageRange').value = rangeText();
    syncThumbs();
    requestQuote();
  }

  function syncThumbs() {
    $('thumbs').querySelectorAll('.thumb').forEach((t) => {
      const off = state.excluded.has(Number(t.dataset.page));
      t.classList.toggle('is-off', off);
      t.setAttribute('aria-pressed', String(!off));
    });
  }

  function selectedPages() {
    const all = [];
    for (let p = 1; p <= state.pageCount; p++) if (!state.excluded.has(p)) all.push(p);
    return all;
  }

  function rangeText() {
    return state.excluded.size === 0 ? '' : compress(selectedPages());
  }

  /** [1,2,3,5,8,9] -> "1-3, 5, 8-9" */
  function compress(pages) {
    const sorted = [...pages].sort((a, b) => a - b);
    const out = [];
    for (let i = 0; i < sorted.length; i++) {
      let j = i;
      while (j + 1 < sorted.length && sorted[j + 1] === sorted[j] + 1) j++;
      out.push(i === j ? `${sorted[i]}` : `${sorted[i]}-${sorted[j]}`);
      i = j;
    }
    return out.join(', ');
  }

  $('pageRange').addEventListener('change', () => {
    // Typed range -> mark excluded pages on the thumbnails (the server validates it too)
    const text = $('pageRange').value.trim();
    const keep = new Set();
    let valid = true;
    if (text) {
      for (const part of text.split(',')) {
        const m = part.trim().match(/^(\d+)\s*(?:-\s*(\d+))?$/);
        if (!m) { valid = false; break; }
        const a = Number(m[1]); const b = Number(m[2] || m[1]);
        for (let p = a; p <= b; p++) keep.add(p);
      }
    }
    if (valid) {
      state.excluded = new Set();
      if (text) for (let p = 1; p <= state.pageCount; p++) if (!keep.has(p)) state.excluded.add(p);
      syncThumbs();
    }
    requestQuote();
  });

  // ------------------------------------------------------------ options
  form.querySelectorAll('.stepper button').forEach((b) => b.addEventListener('click', () => {
    form.copies.value = Math.min(50, Math.max(1, Number(form.copies.value || 1) + Number(b.dataset.step)));
    requestQuote();
  }));
  form.addEventListener('input', (e) => {
    if (e.target.name === 'title') $('title').dataset.auto = '0';
    if (['copies', 'duplex', 'rush', 'paper_size', 'binding', 'color_mode'].includes(e.target.name)) requestQuote();
    if (e.target.name === 'color_mode') onModeChange();
    if (e.target.name === 'payment_method') updateSubmit();
  });

  function onModeChange() {
    const hints = {
      auto: 'Color pages at the color rate, the rest in black & white.',
      bw: 'Every page prints in black & white.',
      color: 'Every page prints in full color.',
    };
    $('modeHint').textContent = hints[form.color_mode.value];
    renderStations();
  }

  // ------------------------------------------------------------ live quote
  let quoteTimer = null;
  let quoteSeq = 0;
  function requestQuote() {
    clearTimeout(quoteTimer);
    quoteTimer = setTimeout(fetchQuote, 220);
  }

  /** The print options, as /api/quotes and /api/stations/recommend expect them. */
  function optionsBody() {
    return {
      page_count: state.pageCount,
      page_range: $('pageRange').value.trim(),
      detected_color_pages: [...state.detected],
      copies: Number(form.copies.value || 1),
      paper_size: form.paper_size.value,
      color_mode: form.color_mode.value,
      duplex: form.duplex.checked,
      binding: form.binding.value,
      rush: form.rush.checked,
    };
  }

  async function fetchQuote() {
    if (!state.pageCount) return;
    const seq = ++quoteSeq;
    const field = $('pageRange').closest('.field');
    try {
      const { quote } = await API.post('/api/quotes', optionsBody());
      if (seq !== quoteSeq) return;
      field.classList.remove('has-error');
      field.querySelector('.field-error')?.remove();
      state.quote = quote;
      renderReceipt(quote);
      fetchReco();
    } catch (err) {
      if (seq !== quoteSeq) return;
      if (err.fields?.page_range) {
        field.classList.add('has-error');
        field.querySelector('.field-error')?.remove();
        field.insertAdjacentHTML('beforeend', `<p class="field-error">${UI.esc(err.fields.page_range)}</p>`);
      }
      state.quote = null;
      $('receipt').innerHTML = `<p class="small" style="margin:0;color:var(--danger)">${UI.esc(err.fields?.page_range || err.message)}</p>`;
    }
    updateSubmit();
  }

  function renderReceipt(q) {
    const lines = q.lines.map((l) => `<div class="line"><span>${UI.esc(l.label)}</span><span class="${l.amount < 0 ? 'neg' : ''}">${l.amount < 0 ? '−' : ''}${UI.peso(Math.abs(l.amount))}</span></div>`).join('');
    const extras = [];
    if (q.colorsense_savings > 0) extras.push(`ColorSense saves you ${UI.peso(q.colorsense_savings)} compared with all-color printing.`);
    if (q.sheets_saved > 0) extras.push(`Printing on both sides saves ${q.sheets_saved} ${q.sheets_saved === 1 ? 'sheet' : 'sheets'}.`);
    $('receipt').innerHTML = `
      <div class="spread small muted" style="margin-bottom:.4rem"><span>${q.pages_selected} ${q.pages_selected === 1 ? 'page' : 'pages'}, ${q.total_sheets} ${q.total_sheets === 1 ? 'sheet' : 'sheets'}</span><span>${state.analyzing ? 'Still checking colors' : ''}</span></div>
      ${lines}
      <div class="total"><span>Total</span><b>${UI.peso(q.amount)}</b></div>
      ${extras.length ? `<p class="xsmall" style="margin:.75rem 0 0;color:var(--ok)">${extras.join(' ')}</p>` : ''}`;
  }

  function updateSubmit() {
    const gcashTooLow = state.quote && state.quote.amount < state.cfg.min_online_amount;
    $('gcashOpt').disabled = !!gcashTooLow;
    $('gcashHint').textContent = gcashTooLow ? `For orders of ${UI.peso(state.cfg.min_online_amount)} or more` : 'Pay now online';
    if (gcashTooLow && form.payment_method.value === 'gcash') form.querySelector('input[name="payment_method"][value="cash"]').checked = true;
    $('submitBtn').disabled = !(state.fileId && state.quote);
    $('submitBtn').textContent = !state.file ? 'Send to printer'
      : !state.fileId ? 'Uploading…'
      : form.payment_method.value === 'gcash' ? `Pay ${state.quote ? UI.peso(state.quote.amount) : ''} with GCash`
      : `Send to printer${state.quote ? ' — ' + UI.peso(state.quote.amount) : ''}`;
  }

  // ------------------------------------------------------------ submit
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    UI.clearErrors(form);
    const stationId = form.querySelector('input[name="station_id"]:checked')?.value;
    if (!stationId) { UI.toast('Choose a station to pick up from.', 'error'); return; }

    const body = {
      file_id: state.fileId,
      station_id: Number(stationId),
      title: $('title').value.trim(),
      page_range: $('pageRange').value.trim(),
      detected_color_pages: [...state.detected],
      copies: Number(form.copies.value || 1),
      paper_size: form.paper_size.value,
      color_mode: form.color_mode.value,
      duplex: form.duplex.checked,
      binding: form.binding.value,
      rush: form.rush.checked,
      payment_method: form.payment_method.value,
      notes: form.notes.value.trim(),
    };
    // Same key for every retry of THIS submission: if the network drops after the server
    // created the job, the retry gets that job back instead of creating a second one.
    state.submitKey = state.submitKey || API.newKey();
    await UI.busy($('submitBtn'), async () => {
      try {
        const { job, next } = await API.post('/api/jobs', body, { idempotencyKey: state.submitKey });
        if (next?.checkout_url) {
          location.href = next.checkout_url;          // GCash: go pay
        } else if (next?.error) {
          UI.toast(next.error, 'error');
          location.href = `/app/job.html?ref=${job.ref}`;
        } else {
          location.href = `/app/job.html?ref=${job.ref}&new=1`;
        }
      } catch (err) {
        if (err.status !== 0) state.submitKey = null; // the server answered: a changed form gets a new key
        UI.showError(err, form);
        if (err.status === 409) loadStations();     // a station may have closed meanwhile
      }
    });
  });

  // Fill in the fee hints from the pricing endpoint
  API.get('/api/pricing').then(({ fees }) => {
    $('rushHint').textContent = `Moves your job to the front of the line (+${UI.peso(fees.rush)})`;
  }).catch(() => {});

  loadStations();
  UI.poll(() => { loadStations(); fetchReco(); }, 30000);
})();
