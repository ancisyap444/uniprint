/* =====================================================================
   Job tracker — live status of one print job.
   API calls:
     GET  /api/jobs/{ref}                 every 5 s while the job is active (polling)
     GET  /api/jobs/{ref}/qr              pickup QR code (made by the goQR.me API, cached)
     POST /api/jobs/{ref}/cancel          cancel before printing starts
     POST /api/jobs/{ref}/checkout        restart a GCash payment
     POST /api/jobs/{ref}/verify-payment  after returning from PayMongo
     POST /api/jobs/{ref}/reprint         print again
   ===================================================================== */
(async function () {
  UI.requireAuth(['student']);
  UI.mountShell('jobs');

  const params = UI.params();
  const ref = params.get('ref');
  const main = document.getElementById('main');
  if (!ref) { location.href = '/app/jobs.html'; return; }

  let job = null;
  let lastStatus = null;
  let qrLoaded = false;
  const ACTIVE = ['pending_payment', 'queued', 'printing', 'ready'];

  // Steps of the paper path: cyan, magenta, yellow, key
  const STEPS = [
    { key: 'queued', ink: 'c', label: 'In queue', at: 'queued_at', icon: UI.ICONS.queue },
    { key: 'printing', ink: 'm', label: 'Printing', at: 'printing_at', icon: UI.ICONS.print },
    { key: 'ready', ink: 'y', label: 'Ready', at: 'ready_at', icon: UI.ICONS.check },
    { key: 'claimed', ink: 'k', label: 'Picked up', at: 'claimed_at', icon: UI.ICONS.hand },
  ];

  async function load() {
    try {
      ({ job } = await API.get(`/api/jobs/${encodeURIComponent(ref)}`));
    } catch (err) {
      main.innerHTML = `<div class="empty"><h3>${err.status === 404 ? 'Job not found' : 'Could not load this job'}</h3><p>${UI.esc(err.message)}</p><a class="btn" href="/app/jobs.html">See my jobs</a></div>`;
      return;
    }
    if (lastStatus && lastStatus !== job.status) {
      UI.toast(`${job.ref} is now: ${job.status_label}`, 'ok');
    }
    lastStatus = job.status;
    render();
  }

  function heroFor(j) {
    const q = j.queue || {};
    const station = UI.esc(j.station.name);
    switch (j.status) {
      case 'pending_payment':
        return { title: 'Waiting for your payment', body: `Pay with GCash to send this job to ${station}. Unpaid jobs are cancelled after 30 minutes.` };
      case 'queued':
        return { title: q.position === 1 ? "You're next in line" : `You're #${q.position} in line`, body: `At ${station}. ${q.jobs_ahead ? `${q.jobs_ahead} ${q.jobs_ahead === 1 ? 'job' : 'jobs'} ahead of yours.` : 'Nothing ahead of yours.'}`, stats: true };
      case 'printing':
        return { title: 'Printing now', body: `Your pages are coming out at ${station}.`, stats: true };
      case 'ready':
        return { title: 'Ready for pickup', body: `Go to ${station}, ${UI.esc(j.station.location)}. Show the QR code or tell the staff your PIN.` };
      case 'claimed':
        return { title: 'Picked up', body: `Collected ${UI.date(j.timestamps.claimed_at)}. ${j.file.deleted ? 'Your file has been deleted for privacy.' : 'Your file will be deleted within 24 hours for privacy.'}` };
      case 'cancelled':
        return { title: 'Cancelled', body: UI.esc(j.cancel_reason || 'This job was cancelled.') + (j.payment.status === 'refunded' ? ` ${UI.peso(j.amount)} was refunded to your GCash.` : j.payment.status === 'refund_due' ? ` A refund of ${UI.peso(j.amount)} is due; the station will return it.` : '') };
      case 'unclaimed':
        return { title: 'Not picked up', body: `This job waited 3 days at ${station}. Visit the counter if you still need it.` };
      default:
        return { title: j.status_label, body: '' };
    }
  }

  function render() {
    const j = job;
    const hero = heroFor(j);
    const idx = { pending_payment: -1, queued: 0, printing: 1, ready: 2, claimed: 3 }[j.status];
    const off = ['cancelled', 'unclaimed'].includes(j.status);
    const fillPct = idx > 0 ? (idx / 3) * 75 : 0;

    const path = `
      <div class="paperpath" aria-label="Progress">
        <div class="fill" style="width:${fillPct}%"></div>
        ${STEPS.map((s, i) => {
          const cls = off ? '' : i < idx ? 'is-done' : i === idx ? 'is-now' : '';
          const when = j.timestamps[s.at];
          return `<div class="pp-step ${cls}" data-ink="${s.ink}" ${i === idx ? 'aria-current="step"' : ''}>
            <span class="dot">${i < idx || (i === idx && s.key === 'claimed') ? UI.ICONS.check : s.icon}</span>
            <b>${s.label}</b><small>${when ? UI.time(when) : ''}</small></div>`;
        }).join('')}
      </div>`;

    const q = j.queue || {};
    const stats = hero.stats && q.position ? `
      <div class="bigstat">
        <div><b>${q.eta_minutes}<span class="small"> min</span></b><span>until ready, about</span></div>
        <div><b>${j.total_sides}</b><span>${j.total_sides === 1 ? 'page' : 'pages'} to print</span></div>
      </div>` : '';

    const payBox = j.status === 'pending_payment' ? `
      <div class="row" style="margin-top:1.25rem">
        <button class="btn btn-ink btn-lg" id="payBtn">Pay ${UI.peso(j.amount)} with GCash</button>
        <button class="btn btn-ghost btn-lg" id="cancelBtn">Cancel job</button>
      </div>` : '';

    const pass = ['ready', 'unclaimed'].includes(j.status) ? `
      <section class="pass" aria-label="Pickup pass">
        <div class="qr" id="qrBox"><span class="muted small">Loading QR…</span></div>
        <div>
          <p class="small" style="margin:0 0 .25rem">Pickup PIN</p>
          <div class="pin">${UI.esc(j.pickup_pin || '----')}</div>
          <p style="margin:1rem 0 0">${j.payment.status === 'paid' ? '<b>Paid.</b> Just show this pass.' : `<b>Bring ${UI.peso(j.amount)} in cash.</b> You pay when you collect.`}</p>
          <p class="small" style="margin:.25rem 0 0">Job ${UI.esc(j.ref)} at ${UI.esc(j.station.name)}</p>
        </div>
      </section>` : '';

    const lines = (j.price_breakdown || []).map((l) => `<div class="line"><span>${UI.esc(l.label)}</span><span class="${l.amount < 0 ? 'neg' : ''}">${l.amount < 0 ? '−' : ''}${UI.peso(Math.abs(l.amount))}</span></div>`).join('');
    const payLabel = j.payment.method === 'cash' ? 'Cash at pickup' : 'GCash';
    const payState = { unpaid: 'Not paid yet', paid: 'Paid', refunded: 'Refunded', refund_due: 'Refund due' }[j.payment.status];

    const timeline = (j.timeline || []).slice().reverse().map((e) => `
      <li data-s="${UI.esc(e.status)}"><b>${UI.esc(UI.STATUS_LABELS[e.status] || (e.status === 'submitted' ? 'Submitted' : e.status === 'payment_failed' ? 'Payment declined' : e.status))}</b>
      ${e.note ? `<span class="small muted"> ${UI.esc(e.note)}</span>` : ''}<time>${UI.date(e.created_at)}</time></li>`).join('');

    main.innerHTML = `
      <div class="spread" style="margin-bottom:1rem">
        <a href="/app/jobs.html" class="small">My jobs</a>
        <span class="row">${UI.chip(j.status, j.status_label)}<span class="tag num">${UI.esc(j.ref)}</span></span>
      </div>
      <section class="sheet" style="margin-bottom:1.5rem">
        <div class="status-hero">
          <div>
            <h1 class="display">${hero.title}</h1>
            <p class="lead" style="max-width:52ch;margin-top:.6rem">${hero.body}</p>
            ${payBox}
          </div>
          ${stats}
        </div>
        ${j.status !== 'pending_payment' ? path : ''}
      </section>
      ${pass}
      <div class="grid-2" style="margin-top:1.5rem">
        <section class="sheet">
          <h2>${UI.esc(j.title)}</h2>
          <dl class="kv" style="margin-top:1rem">
            <dt>File</dt><dd>${UI.esc(j.file.name)}${j.file.deleted ? ' (deleted)' : ''}</dd>
            <dt>Pages</dt><dd>${j.options.page_range ? UI.esc(j.options.page_range) : 'All'} (${j.pages_selected})</dd>
            <dt>Color</dt><dd>${UI.modeLabel(j.options.color_mode)}${j.color_pages && j.options.color_mode === 'auto' ? `, ${j.color_pages} color` : ''}</dd>
            <dt>Paper</dt><dd>${UI.esc(j.options.paper_size)}, ${j.options.duplex ? 'both sides' : 'one side'}</dd>
            <dt>Copies</dt><dd>${j.options.copies}</dd>
            <dt>Binding</dt><dd>${j.options.binding === 'none' ? 'None' : UI.esc(j.options.binding)}</dd>
            ${j.options.rush ? '<dt>Rush</dt><dd>Yes</dd>' : ''}
            ${j.notes ? `<dt>Note</dt><dd>${UI.esc(j.notes)}</dd>` : ''}
            <dt>Submitted</dt><dd>${UI.date(j.timestamps.created_at)}</dd>
          </dl>
          <hr class="divider">
          <h3 style="margin-bottom:.75rem">History</h3>
          <ol class="timeline">${timeline}</ol>
        </section>
        <aside class="stack">
          <div>
            <div class="receipt">
              ${lines}
              <div class="total"><span>Total</span><b>${UI.peso(j.amount)}</b></div>
              <div class="spread small" style="margin-top:.6rem"><span class="muted">${payLabel}</span><span>${payState}</span></div>
            </div>
          </div>
          <div class="row" style="margin-top:1.5rem">
            ${j.status === 'queued' ? '<button class="btn btn-ghost" id="cancelBtn2">Cancel job</button>' : ''}
            ${!ACTIVE.includes(j.status) && !j.file.deleted ? '<button class="btn" id="reprintBtn">Print again</button>' : ''}
            ${['claimed', 'unclaimed', 'cancelled'].includes(j.status) ? `<a class="btn btn-ghost" href="/app/profile.html?feedback=${encodeURIComponent(j.ref)}#feedback">Rate this job</a>` : ''}
          </div>
        </aside>
      </div>`;

    bindActions();
    if (pass && !qrLoaded) loadQr();
  }

  async function loadQr() {
    qrLoaded = true;
    try {
      const { qr } = await API.get(`/api/jobs/${encodeURIComponent(ref)}/qr`);
      const box = document.getElementById('qrBox');
      if (box) box.innerHTML = `<img src="${qr}" alt="Pickup QR code for ${UI.esc(ref)}">`;
      window.__qr = qr;
    } catch (err) {
      const box = document.getElementById('qrBox');
      if (box) box.innerHTML = `<span class="small" style="text-align:center">${UI.esc(err.message)}</span>`;
    }
  }

  function bindActions() {
    // Keep the QR image after re-render
    if (window.__qr && document.getElementById('qrBox')) document.getElementById('qrBox').innerHTML = `<img src="${window.__qr}" alt="Pickup QR code for ${UI.esc(ref)}">`;

    document.getElementById('payBtn')?.addEventListener('click', (e) => UI.busy(e.currentTarget, async () => {
      try {
        const { next } = await API.post(`/api/jobs/${ref}/checkout`);
        location.href = next.checkout_url;
      } catch (err) { UI.showError(err); }
    }));

    const dlg = document.getElementById('cancelDialog');
    ['cancelBtn', 'cancelBtn2'].forEach((id) => document.getElementById(id)?.addEventListener('click', () => {
      document.getElementById('cancelText').textContent = job.payment.status === 'paid'
        ? `The station won't print it, and your ${UI.peso(job.amount)} GCash payment will be refunded.`
        : "The station won't print it. This can't be undone.";
      dlg.showModal();
    }));

    document.getElementById('reprintBtn')?.addEventListener('click', (e) => UI.busy(e.currentTarget, async () => {
      try {
        const { job: fresh, next } = await API.post(`/api/jobs/${ref}/reprint`, {});
        location.href = next?.checkout_url || `/app/job.html?ref=${fresh.ref}&new=1`;
      } catch (err) { UI.showError(err); }
    }));
  }

  document.getElementById('keepBtn').addEventListener('click', () => document.getElementById('cancelDialog').close());
  document.getElementById('confirmCancel').addEventListener('click', (e) => UI.busy(e.currentTarget, async () => {
    try {
      await API.post(`/api/jobs/${ref}/cancel`);
      document.getElementById('cancelDialog').close();
      UI.toast('Job cancelled.', 'ok');
      load();
    } catch (err) {
      document.getElementById('cancelDialog').close();
      UI.showError(err);
    }
  }));

  // Returning from PayMongo: ask our API to confirm the payment with PayMongo
  if (params.get('paid')) {
    for (let attempt = 0; attempt < 5; attempt++) {
      try {
        const res = await API.post(`/api/jobs/${ref}/verify-payment`);
        if (res.paid) { UI.toast('Payment received. Your job is in the queue.', 'ok'); break; }
      } catch { /* keep trying */ }
      await new Promise((r) => setTimeout(r, 1500));
    }
    history.replaceState(null, '', `/app/job.html?ref=${ref}`);
  }
  if (params.get('cancelled')) UI.toast('Payment was not completed. You can try again.', 'error');

  await load();
  if (params.get('new') && job) {
    UI.toast(job.status === 'queued' ? `Sent to ${job.station.name}.` : 'Job created.', 'ok');
    history.replaceState(null, '', `/app/job.html?ref=${ref}`);
  }
  UI.poll(() => { if (job && ACTIVE.includes(job.status)) load(); }, 5000);
  document.addEventListener('uniprint:notification', load);
})();
