/* Staff queue board.
   API: GET /api/staff/queue (on every live event, plus a 30 s safety poll), PATCH /api/staff/jobs/{ref}/status,
        GET /api/stream?channels=station:{id} (Server-Sent Events),
        GET /api/staff/jobs/{ref}/file, POST /api/staff/scan | claim, PATCH /api/staff/station */
(async function () {
  const user = UI.requireAuth(['staff', 'admin']);
  UI.mountShell('queue');
  const $ = (id) => document.getElementById(id);
  const isAdmin = user.role === 'admin';
  let stationId = Number(UI.params().get('station_id')) || null;
  let data = null;

  // Admins can switch between stations
  if (isAdmin) {
    const { stations } = await API.get('/api/stations');
    stationId = stationId || stations[0]?.id;
    const pick = $('stationPick');
    pick.hidden = false;
    pick.innerHTML = stations.map((s) => `<option value="${s.id}" ${s.id === stationId ? 'selected' : ''}>${UI.esc(s.name)}</option>`).join('');
    pick.addEventListener('change', () => { stationId = Number(pick.value); history.replaceState(null, '', `?station_id=${stationId}`); load(); });
  }
  const q = (path) => (isAdmin ? `${path}${path.includes('?') ? '&' : '?'}station_id=${stationId}` : path);

  async function load() {
    try {
      data = await API.get(q('/api/staff/queue'));
      render();
    } catch (err) {
      $('board').innerHTML = `<div class="empty" style="grid-column:1/-1"><h3>Could not load the queue</h3><p>${UI.esc(err.message)}</p></div>`;
    }
  }

  function specs(j) {
    const t = [];
    t.push(`${j.total_sides} ${j.total_sides === 1 ? 'side' : 'sides'}`);
    t.push(j.options.paper_size);
    if (j.options.color_mode === 'color') t.push('All color');
    else if (j.color_pages > 0) t.push(`${j.color_pages} color`);
    else t.push('B&W');
    if (j.options.copies > 1) t.push(`${j.options.copies} copies`);
    if (j.options.duplex) t.push('Both sides');
    if (j.options.binding !== 'none') t.push(j.options.binding === 'spiral' ? 'Spiral' : 'Staple');
    return t.map((x) => `<span class="tag">${UI.esc(x)}</span>`).join('');
  }

  function card(j, col) {
    const pay = j.payment.status === 'paid' ? 'Paid by GCash' : `Collect ${UI.peso(j.amount)} cash`;
    const acts = {
      queued: `<button class="btn btn-ghost btn-sm" data-file="${j.ref}">Open file</button><button class="btn btn-sm" data-act="printing" data-ref="${j.ref}" style="background:var(--magenta);border-color:var(--magenta)">Start printing</button>`,
      printing: `<button class="btn btn-ghost btn-sm" data-file="${j.ref}">Open file</button><button class="btn btn-sm" data-act="ready" data-ref="${j.ref}">Mark ready</button>`,
      ready: `<button class="btn btn-sm" data-pickup="${j.ref}" style="background:var(--yellow);color:var(--toner);border-color:var(--yellow)">Hand over</button>`,
    }[col];
    return `
      <article class="jcard ${j.options.rush ? 'rush' : ''}">
        <div class="top">
          <div><b>${UI.esc(j.ref)}</b>${j.options.rush ? ' <span class="chip chip-printing">Rush</span>' : ''}<br>
            <span class="small">${UI.esc(j.customer.name)}${j.customer.student_no ? ', ' + UI.esc(j.customer.student_no) : ''}</span></div>
          ${col === 'queued' && j.queue_position ? `<span class="pos" title="Position in line">#${j.queue_position}</span>` : `<span class="xsmall muted">${UI.time(j.timestamps[col === 'ready' ? 'ready_at' : 'printing_at'])}</span>`}
        </div>
        <span class="small muted" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${UI.esc(j.title)} (pages ${UI.esc(j.options.page_range || 'all')})</span>
        <div class="specs">${specs(j)}</div>
        ${j.notes ? `<span class="small">Note: ${UI.esc(j.notes)}</span>` : ''}
        <div class="spread small"><span>${pay}</span><button class="btn btn-danger btn-sm" data-cancel="${j.ref}">Cancel</button></div>
        <div class="acts">${acts}</div>
      </article>`;
  }

  function render() {
    const s = data.station;
    $('stationName').textContent = s.name;
    $('stationChip').innerHTML = `${UI.chip(s.status)} <span class="small muted">${UI.esc(s.location)}</span>`;
    if (document.activeElement !== $('stationStatus')) $('stationStatus').value = s.status;
    $('today').innerHTML = `
      <div><b>${data.today.jobs}</b><span>paid jobs today</span></div>
      <div><b>${UI.peso(data.today.revenue)}</b><span>collected today</span></div>
      <div><b>${UI.int(data.today.sides)}</b><span>pages printed</span></div>`;

    for (const col of ['queued', 'printing', 'ready']) {
      const jobs = data.columns[col];
      $(`c-${col}`).textContent = jobs.length;
      $(col).innerHTML = jobs.length ? jobs.map((j) => card(j, col)).join('')
        : `<p class="small muted" style="padding:.5rem .25rem">${{ queued: 'No jobs waiting.', printing: 'Nothing on the printer.', ready: 'Nothing waiting for pickup.' }[col]}</p>`;
    }
    const pend = data.columns.pending_payment;
    $('pending').innerHTML = pend.length ? `<div class="waiting-pay">${pend.length} ${pend.length === 1 ? 'job is' : 'jobs are'} waiting for GCash payment: ${pend.map((j) => UI.esc(j.ref)).join(', ')}</div>` : '';

    $('done').innerHTML = data.columns.done.length ? data.columns.done.map((j) => `
      <tr><td><b>${UI.esc(j.ref)}</b><br><span class="xsmall muted">${UI.esc(j.title)}</span></td><td>${UI.esc(j.customer.name)}</td>
      <td>${UI.chip(j.status, j.status_label)}</td><td class="right num">${UI.peso(j.amount)}</td>
      <td class="right xsmall muted">${UI.time(j.timestamps.claimed_at || j.timestamps.cancelled_at || j.timestamps.ready_at)}</td></tr>`).join('')
      : '<tr><td colspan="5" class="muted small">Handed-over and cancelled jobs show up here.</td></tr>';

    $('inventory').innerHTML = data.inventory.map((i) => {
      const pct = Math.min(100, Math.round((i.quantity / Math.max(1, i.reorder_level * 4)) * 100));
      const low = i.quantity <= i.reorder_level;
      const amount = i.kind === 'paper' ? `${UI.int(i.quantity)} sheets (${(i.quantity / 500).toFixed(1)} reams)` : `${UI.int(i.quantity)} pages left`;
      return `<div><div class="spread small"><b>${UI.esc(i.name)}</b><span class="${low ? '' : 'muted'}" style="${low ? 'color:var(--danger);font-weight:600' : ''}">${low ? 'Low: ' : ''}${amount}</span></div>
        <div class="meter ${low ? 'low' : ''}" style="margin-top:.35rem"><i style="width:${pct}%"></i></div></div>`;
    }).join('') || '<p class="muted small">No supplies are tracked for this station.</p>';
  }

  // ------------------------------------------------------------ board actions
  $('board').addEventListener('click', async (e) => {
    const btn = e.target.closest('button');
    if (!btn) return;
    if (btn.dataset.act) {
      await UI.busy(btn, async () => {
        try {
          await API.patch(`/api/staff/jobs/${btn.dataset.ref}/status`, { status: btn.dataset.act });
          UI.toast(btn.dataset.act === 'printing' ? `${btn.dataset.ref} is printing. Supplies updated.` : `${btn.dataset.ref} is ready. The student has been notified.`, 'ok');
          load();
        } catch (err) { UI.showError(err); }
      });
    } else if (btn.dataset.file) {
      openFile(btn.dataset.file, btn);
    } else if (btn.dataset.cancel) {
      $('cancelRef').textContent = btn.dataset.cancel;
      $('cancelForm').dataset.ref = btn.dataset.cancel;
      $('cancelForm').reset();
      UI.clearErrors($('cancelForm'));
      $('cancelDialog').showModal();
    } else if (btn.dataset.pickup) {
      openPickup('pin', btn.dataset.pickup);
    }
  });

  async function openFile(ref, btn) {
    const win = window.open('', '_blank');   // open now so pop-up blockers allow it
    await UI.busy(btn, async () => {
      try {
        const blob = await API.blob(`/api/staff/jobs/${ref}/file`);
        const url = URL.createObjectURL(blob);
        if (win) win.location = url; else location.href = url;
      } catch (err) {
        win?.close();
        UI.showError(err);
      }
    });
  }

  $('cancelKeep').addEventListener('click', () => $('cancelDialog').close());
  $('cancelForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const form = e.currentTarget;
    UI.clearErrors(form);
    await UI.busy($('cancelGo'), async () => {
      try {
        await API.patch(`/api/staff/jobs/${form.dataset.ref}/status`, { status: 'cancelled', reason: form.reason.value.trim() });
        $('cancelDialog').close();
        UI.toast(`${form.dataset.ref} cancelled. The student has been told why.`, 'ok');
        load();
      } catch (err) { UI.showError(err, form); }
    });
  });

  $('stationStatus').addEventListener('change', async (e) => {
    try {
      const body = { status: e.target.value };
      if (isAdmin) body.station_id = stationId;
      await API.patch(q('/api/staff/station'), body);
      UI.toast(e.target.value === 'open' ? 'Station is taking jobs again.' : 'Students now see this station as not taking jobs.', 'ok');
      load();
    } catch (err) { UI.showError(err); }
  });

  // ------------------------------------------------------------ pickup: QR scan or PIN
  let scanner = null;
  let scanBusy = false;

  async function openPickup(mode, ref = '') {
    $('pickupResult').hidden = true;
    $('pickupDialog').showModal();
    if (mode === 'scan') {
      $('pickupTitle').textContent = 'Scan pickup QR';
      $('scanArea').hidden = false;
      $('pinForm').hidden = true;
      startScanner();
    } else {
      $('pickupTitle').textContent = 'Hand over a job';
      $('scanArea').hidden = true;
      $('pinForm').hidden = false;
      $('pinForm').reset();
      UI.clearErrors($('pinForm'));
      $('pinRef').value = ref;
      (ref ? $('pinCode') : $('pinRef')).focus();
    }
  }

  async function startScanner() {
    if (!window.Html5Qrcode) { showScanError('The scanner library did not load. Use the PIN instead.'); return; }
    try {
      scanner = new Html5Qrcode('reader');
      await scanner.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 220, height: 220 } }, async (text) => {
        if (scanBusy) return;
        scanBusy = true;
        await lookup({ code: text });
        scanBusy = false;
      });
    } catch (err) {
      showScanError('The camera could not start (' + (err?.message || err) + '). Allow camera access, or use the PIN.');
    }
  }
  function showScanError(msg) {
    $('reader').innerHTML = `<p class="small" style="color:#fff;padding:1rem">${UI.esc(msg)}</p>`;
  }
  async function stopScanner() {
    if (scanner) {
      try { await scanner.stop(); scanner.clear(); } catch { /* already stopped */ }
      scanner = null;
    }
  }

  async function lookup(proof) {
    try {
      const { job } = await API.post('/api/staff/scan', proof);
      await stopScanner();
      $('scanArea').hidden = true;
      $('pinForm').hidden = true;
      const box = $('pickupResult');
      box.hidden = false;
      box.innerHTML = `
        <div class="spread" style="margin-bottom:.75rem"><div><b>${UI.esc(job.ref)}</b><br><span class="small">${UI.esc(job.customer.name)}</span></div>${UI.chip(job.status, job.status_label)}</div>
        <p class="small muted">${UI.esc(job.title)}, ${job.total_sides} sides, ${job.total_sheets} sheets</p>
        ${job.can_claim
          ? (job.amount_to_collect > 0 ? `<div class="collect"><span class="small">Collect in cash</span><b>${UI.peso(job.amount_to_collect)}</b></div>` : '<div class="collect" style="background:var(--ok-wash)"><b style="font-size:var(--fs-xl)">Already paid</b></div>')
          : `<p class="form-error">This job is "${UI.esc(job.status_label)}", so it can't be handed over yet.</p>`}
        <div class="row" style="justify-content:flex-end;margin-top:1rem">
          <button class="btn btn-ghost" id="pickupBack">Back</button>
          ${job.can_claim ? `<button class="btn" id="claimBtn">${job.amount_to_collect > 0 ? 'Cash received, hand over' : 'Hand over'}</button>` : ''}
        </div>`;
      $('pickupBack').addEventListener('click', () => { $('pickupDialog').close(); });
      $('claimBtn')?.addEventListener('click', (e) => UI.busy(e.currentTarget, async () => {
        try {
          await API.post('/api/staff/claim', proof, { idempotent: true });
          $('pickupDialog').close();
          UI.toast(`${job.ref} handed over${job.amount_to_collect > 0 ? ' and marked paid' : ''}.`, 'ok');
          load();
        } catch (err) { UI.showError(err); }
      }));
    } catch (err) {
      if (proof.code) UI.toast(err.fields?.code || err.message, 'error');
      else UI.showError(err, $('pinForm'));
    }
  }

  $('pinForm').addEventListener('submit', (e) => {
    e.preventDefault();
    UI.clearErrors($('pinForm'));
    UI.busy($('pinLookup'), () => lookup({ ref: $('pinRef').value.trim().toUpperCase(), pin: $('pinCode').value.trim() }));
  });
  $('scanBtn').addEventListener('click', () => openPickup('scan'));
  $('pinBtn').addEventListener('click', () => openPickup('pin'));
  $('closePickup').addEventListener('click', () => $('pickupDialog').close());
  $('pickupDialog').addEventListener('close', stopScanner);

  // Live: new jobs, payments and cancellations appear the moment they happen.
  let unsubscribe = null;
  let reloadTimer = null;
  const reloadSoon = () => { clearTimeout(reloadTimer); reloadTimer = setTimeout(load, 150); };   // a burst of events = one reload
  function watchStation() {
    unsubscribe?.();
    const id = isAdmin ? stationId : user.station_id;
    if (id) unsubscribe = UI.live.subscribe(`station:${id}`, reloadSoon);
  }
  if (isAdmin) $('stationPick').addEventListener('change', watchStation);
  watchStation();
  load();
  UI.poll(load, 30000);
})();
