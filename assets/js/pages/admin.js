/* Admin console (sections switched by the #hash).
   API: /api/admin/analytics, inventory, sales, pricing, customers, tickets, stations, logs, audit,
        POST /api/admin/emails/{id}/retry */
(function () {
  UI.requireAuth(['admin']);
  UI.mountShell('dashboard');
  Charts.initTooltip();

  const view = document.getElementById('view');
  const SERIES = { bw: 'var(--series-1)', auto: 'var(--series-2)', color: 'var(--series-3)' };
  let stopPoll = null;

  const sections = { dashboard, inventory, sales, pricing, customers, feedback, stations, logs, audit };

  async function route() {
    const name = (location.hash || '#dashboard').slice(1);
    const fn = sections[name] || dashboard;
    document.querySelectorAll('.side-nav a').forEach((a) => a.toggleAttribute('aria-current', a.getAttribute('href') === '#' + name));
    document.querySelectorAll('.side-nav a[aria-current]').forEach((a) => a.setAttribute('aria-current', 'page'));
    if (stopPoll) { stopPoll(); stopPoll = null; }
    view.innerHTML = '<div class="skeleton" style="height:300px"></div>';
    try {
      await fn();
    } catch (err) {
      view.innerHTML = `<div class="empty"><h3>Could not load this section</h3><p>${UI.esc(err.message)}</p></div>`;
    }
    refreshTicketCount();
  }
  window.addEventListener('hashchange', route);

  async function refreshTicketCount() {
    try {
      const { tickets } = await API.get('/api/admin/tickets?status=open');
      document.getElementById('openTickets').textContent = tickets.length || '';
    } catch { /* ignore */ }
  }

  const head = (title, sub, extra = '') => `<div class="page-head"><div><h1 class="display">${title}</h1>${sub ? `<p class="muted">${sub}</p>` : ''}</div>${extra}</div>`;

  // ================================================================ Dashboard
  async function dashboard() {
    const d = await API.get('/api/admin/analytics?days=14');
    const k = d.kpis;
    const now = new Date();
    const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`; // local date, not UTC
    const dayLabel = (s) => new Date(s + 'T00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' });

    const revenue = Charts.columns(d.revenue_by_day.map((r) => ({
      label: dayLabel(r.date).replace(/^\w+ /, ''),
      value: Math.max(0, r.revenue),
      highlight: r.date === today,
      tip: `<b>${UI.esc(dayLabel(r.date))}</b>${UI.esc(UI.peso(r.revenue))} from ${r.jobs} ${r.jobs === 1 ? 'job' : 'jobs'}`,
    })), (v) => '₱' + Math.round(v));

    const modeTotals = { bw: 0, auto: 0, color: 0 };
    d.color_modes.forEach((m) => { modeTotals[m.mode] = m.jobs; });
    const modes = Charts.stacked([
      { label: 'Black & white', value: modeTotals.bw, color: SERIES.bw },
      { label: 'ColorSense', value: modeTotals.auto, color: SERIES.auto },
      { label: 'All color', value: modeTotals.color, color: SERIES.color },
    ], 'jobs');

    const stationsBars = Charts.hbars(d.stations.map((s) => ({ label: s.name, value: s.revenue, display: `${UI.peso(s.revenue)}, ${s.jobs} jobs` })));
    const deptBars = Charts.hbars(d.departments.map((x) => ({ label: x.department, value: x.jobs, display: `${x.jobs} jobs` })));

    view.innerHTML = `
      ${head('Dashboard', 'Last 14 days across all stations. Updates every 30 seconds.')}
      <section class="kpis eight" aria-label="Key figures">
        <div class="kpi"><b>${UI.peso(k.revenue_today)}</b><span>Revenue today</span></div>
        <div class="kpi"><b>${UI.peso(k.revenue_7d)}</b><span>Revenue, last 7 days</span></div>
        <div class="kpi"><b>${k.jobs_today}</b><span>Jobs submitted today</span></div>
        <div class="kpi"><b>${k.in_queue}</b><span>In queue or printing</span></div>
        <div class="kpi"><b>${k.awaiting_pickup}</b><span>Waiting for pickup</span></div>
        <div class="kpi"><b>${k.avg_turnaround_min ?? '—'}${k.avg_turnaround_min != null ? '<span class="small"> min</span>' : ''}</b><span>Average queue-to-ready time</span></div>
        <div class="kpi"><b>${UI.int(k.sheets_saved)}</b><span>Sheets saved by duplex</span></div>
        <div class="kpi"><b>${k.avg_rating ?? '—'}</b><span>Average rating (out of 5)</span></div>
      </section>

      <div class="dash">
        <section class="sheet flat chart-card span-2">
          <h3>Revenue per day</h3>
          <p class="sub">Net of refunds, from the sales ledger. Today is highlighted.</p>
          ${revenue}
          ${Charts.table(['Date', 'Revenue', 'Paid jobs'], d.revenue_by_day.map((r) => [r.date, UI.peso(r.revenue), r.jobs]))}
        </section>
        <section class="sheet flat chart-card">
          <h3>Busiest hours</h3>
          <p class="sub">Jobs submitted in the last 4 weeks, by weekday and hour.</p>
          ${Charts.heatmap(d.peak_hours)}
        </section>
        <section class="sheet flat chart-card">
          <h3>How students choose color</h3>
          <p class="sub">Share of jobs by color mode.</p>
          ${modes}
          <p class="small muted" style="margin-top:1rem">ColorSense jobs are charged color only on the pages that have color.</p>
          ${Charts.table(['Mode', 'Jobs', 'Pages'], d.color_modes.map((m) => [UI.modeLabel(m.mode), m.jobs, m.sides]))}
        </section>
        <section class="sheet flat chart-card">
          <h3>Revenue by station</h3>
          <p class="sub">Paid jobs, last 14 days.</p>
          ${stationsBars}
        </section>
        <section class="sheet flat chart-card">
          <h3>Top departments</h3>
          <p class="sub">By number of jobs.</p>
          ${deptBars || '<p class="muted small">No data yet.</p>'}
        </section>
        <section class="sheet flat chart-card span-2">
          <div class="spread"><h3>Low stock</h3><a class="small" href="#inventory">Open inventory</a></div>
          ${d.low_stock.length ? `<div class="table-wrap"><table class="table"><thead><tr><th>Item</th><th>Station</th><th class="right">Left</th><th class="right">Reorder at</th></tr></thead><tbody>
            ${d.low_stock.map((i) => `<tr><td><b>${UI.esc(i.name)}</b></td><td>${UI.esc(i.station_name)}</td><td class="right num" style="color:var(--danger);font-weight:600">${UI.int(i.quantity)} ${UI.esc(i.unit)}</td><td class="right num">${UI.int(i.reorder_level)}</td></tr>`).join('')}
          </tbody></table></div>` : '<p class="muted small" style="margin:.5rem 0 0">Every station has enough paper and toner.</p>'}
        </section>
      </div>`;
    if (!stopPoll) stopPoll = UI.poll(() => { if (location.hash === '' || location.hash === '#dashboard') dashboard(); }, 30000);
  }

  // ================================================================ ERP: inventory
  async function inventory() {
    const { items, recent_movements: moves } = await API.get('/api/admin/inventory');
    const byStation = {};
    items.forEach((i) => { (byStation[i.station_name] ||= []).push(i); });
    view.innerHTML = `
      ${head('Inventory', 'Paper and toner at each station. Printing a job deducts what it uses automatically.')}
      ${Object.entries(byStation).map(([station, list]) => `
        <section class="sheet flat" style="margin-bottom:1.25rem">
          <h3>${UI.esc(station)}</h3>
          <div class="table-wrap"><table class="table">
            <thead><tr><th>Item</th><th>Stock</th><th class="right">On hand</th><th class="right">Reorder at</th><th>Restock</th></tr></thead>
            <tbody>${list.map((i) => {
              const pct = Math.min(100, Math.round((i.quantity / Math.max(1, i.reorder_level * 4)) * 100));
              return `<tr>
                <td><b>${UI.esc(i.name)}</b><br><span class="xsmall muted">${UI.esc(i.sku)}</span></td>
                <td style="min-width:120px"><div class="meter ${i.low ? 'low' : ''}"><i style="width:${pct}%"></i></div>${i.low ? '<span class="xsmall" style="color:var(--danger);font-weight:600">Reorder now</span>' : ''}</td>
                <td class="right num">${UI.int(i.quantity)} ${UI.esc(i.unit)}${i.kind === 'paper' ? `<br><span class="xsmall muted">${(i.quantity / 500).toFixed(1)} reams</span>` : ''}</td>
                <td class="right"><input class="input num" style="width:90px;min-height:34px;text-align:right" type="number" min="0" value="${i.reorder_level}" data-reorder="${i.id}" aria-label="Reorder level for ${UI.esc(i.name)}"></td>
                <td><form class="inline-form" data-restock="${i.id}"><input class="input" type="number" name="quantity" placeholder="${i.kind === 'paper' ? '500' : '5000'}" aria-label="Quantity to add"><button class="btn btn-sm">Add</button></form></td>
              </tr>`;
            }).join('')}</tbody>
          </table></div>
        </section>`).join('')}
      <section class="sheet flat">
        <h3>Recent stock movements</h3>
        <div class="table-wrap"><table class="table"><thead><tr><th>When</th><th>Item</th><th>Station</th><th>Reason</th><th class="right">Change</th></tr></thead><tbody>
          ${moves.map((m) => `<tr><td class="xsmall">${UI.date(m.created_at)}</td><td>${UI.esc(m.item_name)}</td><td>${UI.esc(m.station_name)}</td>
            <td>${UI.esc(m.reason === 'job' ? `Printed ${m.job_ref || ''}` : m.note || m.reason)}</td>
            <td class="right num" style="color:${m.change_qty < 0 ? 'var(--toner)' : 'var(--ok)'};font-weight:600">${m.change_qty > 0 ? '+' : ''}${UI.int(m.change_qty)}</td></tr>`).join('')}
        </tbody></table></div>
      </section>`;

    view.querySelectorAll('[data-restock]').forEach((f) => f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const qty = Number(f.quantity.value);
      if (!qty) { UI.toast('Enter how many to add (use a negative number to correct a count).', 'error'); return; }
      await UI.busy(f.querySelector('button'), async () => {
        try {
          const { item } = await API.post(`/api/admin/inventory/${f.dataset.restock}/restock`, { quantity: qty, note: 'Restocked from admin' }, { idempotent: true });
          UI.toast(`${item.name}: now ${UI.int(item.quantity)} ${item.unit}.`, 'ok');
          inventory();
        } catch (err) { UI.showError(err); }
      });
    }));
    view.querySelectorAll('[data-reorder]').forEach((inp) => inp.addEventListener('change', async () => {
      try {
        await API.patch(`/api/admin/inventory/${inp.dataset.reorder}`, { reorder_level: Number(inp.value) });
        UI.toast('Reorder level saved.', 'ok');
      } catch (err) { UI.showError(err); }
    }));
  }

  // ================================================================ ERP: sales ledger
  async function sales(from, to) {
    const qs = from ? `?from=${from}&to=${to}` : '';
    const d = await API.get('/api/admin/sales' + qs);
    view.innerHTML = `
      ${head('Sales ledger', 'Every payment and refund, written when money changes hands.')}
      <form class="toolbar" id="range">
        <div class="field"><label for="from">From</label><input class="input" type="date" id="from" name="from" value="${d.from}"></div>
        <div class="field"><label for="to">To</label><input class="input" type="date" id="to" name="to" value="${d.to}"></div>
        <button class="btn">Show</button>
        <button class="btn btn-ghost" type="button" id="csv">Download CSV</button>
      </form>
      <section class="kpis" style="margin-bottom:1.25rem">
        <div class="kpi"><b>${UI.peso(d.summary.net)}</b><span>Net revenue</span></div>
        <div class="kpi"><b>${UI.peso(d.summary.gross)}</b><span>Gross sales</span></div>
        <div class="kpi"><b>${UI.peso(Math.abs(d.summary.refunds))}</b><span>Refunded</span></div>
        <div class="kpi"><b>${UI.peso(d.summary.cash)}</b><span>Cash at pickup</span></div>
        <div class="kpi"><b>${UI.peso(d.summary.gcash)}</b><span>GCash</span></div>
      </section>
      <section class="sheet flat"><div class="table-wrap"><table class="table">
        <thead><tr><th>When</th><th>Job</th><th>Student</th><th>Station</th><th>Method</th><th>Type</th><th class="right">Amount</th></tr></thead>
        <tbody>${d.entries.map((e) => `<tr><td class="xsmall">${UI.date(e.created_at)}</td><td><b>${UI.esc(e.ref)}</b></td><td>${UI.esc(e.customer)}</td><td>${UI.esc(e.station_name)}</td>
          <td>${e.method === 'cash' ? 'Cash' : 'GCash'}</td><td>${e.entry_type === 'refund' ? '<span class="tag">Refund</span>' : 'Sale'}</td>
          <td class="right num" style="${e.amount < 0 ? 'color:var(--danger)' : ''}">${UI.peso(e.amount)}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">No entries in this range.</td></tr>'}</tbody>
      </table></div></section>`;
    document.getElementById('range').addEventListener('submit', (e) => { e.preventDefault(); sales(e.target.from.value, e.target.to.value).catch((err) => UI.showError(err)); });
    document.getElementById('csv').addEventListener('click', () => {
      const rows = [['date', 'job', 'student', 'station', 'method', 'type', 'amount'], ...d.entries.map((e) => [e.created_at, e.ref, e.customer, e.station_name, e.method, e.entry_type, e.amount])];
      const csv = rows.map((r) => r.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(',')).join('\n');
      const a = document.createElement('a');
      a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
      a.download = `uniprint-sales-${d.from}-to-${d.to}.csv`;
      a.click();
    });
  }

  // ================================================================ Pricing
  async function pricing() {
    const { rates, fees } = await API.get('/api/pricing');
    const sizes = ['A4', 'Letter', 'Legal'];
    view.innerHTML = `
      ${head('Pricing', 'Changes apply to new quotes and jobs right away. Existing jobs keep the price they were created with.')}
      <form class="sheet flat" id="priceForm" novalidate style="max-width:640px">
        <h3>Price per printed side</h3>
        <div class="price-grid" style="margin:1rem 0 1.5rem">
          <span></span><b class="small">Black &amp; white</b><b class="small">Color</b>
          ${sizes.map((s) => `<b>${s}</b>
            <div class="field" style="margin:0"><input class="input num" name="rates.${s}.bw" type="number" step="0.25" min="0" value="${rates[s]?.bw ?? ''}" aria-label="${s} black and white"></div>
            <div class="field" style="margin:0"><input class="input num" name="rates.${s}.color" type="number" step="0.25" min="0" value="${rates[s]?.color ?? ''}" aria-label="${s} color"></div>`).join('')}
        </div>
        <h3>Extras</h3>
        <div class="price-grid" style="margin-top:1rem">
          <span>Staple, per copy</span><div class="field" style="margin:0"><input class="input num" name="fees.staple" type="number" step="0.5" min="0" value="${fees.staple}"></div><span></span>
          <span>Spiral binding, per copy</span><div class="field" style="margin:0"><input class="input num" name="fees.spiral" type="number" step="0.5" min="0" value="${fees.spiral}"></div><span></span>
          <span>Rush fee, per job</span><div class="field" style="margin:0"><input class="input num" name="fees.rush" type="number" step="0.5" min="0" value="${fees.rush}"></div><span></span>
          <span>Bulk discount from (sides)</span><div class="field" style="margin:0"><input class="input num" name="fees.bulk_min_sides" type="number" step="1" min="0" value="${fees.bulk_min_sides}"></div><span></span>
          <span>Bulk discount (%)</span><div class="field" style="margin:0"><input class="input num" name="fees.bulk_discount_pct" type="number" step="1" min="0" max="90" value="${fees.bulk_discount_pct}"></div><span></span>
        </div>
        <div class="form-error" role="alert" hidden style="margin-top:1rem"></div>
        <button class="btn" style="margin-top:1.5rem" id="priceSave">Save prices</button>
      </form>`;
    const form = document.getElementById('priceForm');
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      UI.clearErrors(form);
      const body = { rates: {}, fees: {} };
      form.querySelectorAll('input[name]').forEach((i) => {
        const [group, a, b] = i.name.split('.');
        if (group === 'rates') (body.rates[a] ||= {})[b] = Number(i.value);
        else body.fees[a] = Number(i.value);
      });
      await UI.busy(document.getElementById('priceSave'), async () => {
        try { await API.put('/api/admin/pricing', body); UI.toast('Prices saved.', 'ok'); } catch (err) { UI.showError(err, form); }
      });
    });
  }

  // ================================================================ CRM: customers
  async function customers(search = '') {
    const { customers: list } = await API.get('/api/admin/customers' + (search ? '?search=' + encodeURIComponent(search) : ''));
    view.innerHTML = `
      ${head('Customers', 'Every student account, with what they printed and spent.')}
      <form class="toolbar" id="searchForm"><div class="field" style="flex:1;max-width:360px"><label for="q">Search</label><input class="input" id="q" name="q" value="${UI.esc(search)}" placeholder="Name, email or student number"></div><button class="btn">Search</button></form>
      <section class="sheet flat"><div class="table-wrap"><table class="table">
        <thead><tr><th>Student</th><th>Department</th><th class="right">Jobs</th><th class="right">Spent</th><th class="right">Last job</th></tr></thead>
        <tbody>${list.map((c) => `<tr class="clickable" tabindex="0" data-id="${c.id}"><td><b>${UI.esc(c.name)}</b><br><span class="xsmall muted">${UI.esc(c.email)}${c.student_no ? ', ' + UI.esc(c.student_no) : ''}</span></td>
          <td>${UI.esc(c.department || '')}</td><td class="right num">${c.jobs}</td><td class="right num">${UI.peso(c.total_spent)}</td><td class="right xsmall">${c.last_job_at ? UI.date(c.last_job_at) : '—'}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">No students match that search.</td></tr>'}</tbody>
      </table></div></section>`;
    document.getElementById('searchForm').addEventListener('submit', (e) => { e.preventDefault(); customers(e.target.q.value.trim()); });
    view.querySelectorAll('tr[data-id]').forEach((tr) => {
      const open = () => showCustomer(tr.dataset.id);
      tr.addEventListener('click', open);
      tr.addEventListener('keydown', (e) => { if (e.key === 'Enter') open(); });
    });
  }

  async function showCustomer(id) {
    const d = await API.get('/api/admin/customers/' + id);
    const c = d.customer;
    document.getElementById('customerBody').innerHTML = `
      <h2>${UI.esc(c.name)}</h2>
      <p class="muted small">${UI.esc(c.email)}${c.student_no ? ', ' + UI.esc(c.student_no) : ''}${c.department ? ', ' + UI.esc(c.department) : ''}. Customer since ${UI.date(c.created_at)}.</p>
      <section class="kpis" style="margin:1rem 0">
        <div class="kpi"><b>${d.totals.jobs}</b><span>Jobs</span></div>
        <div class="kpi"><b>${UI.peso(d.totals.spent)}</b><span>Spent</span></div>
        <div class="kpi"><b>${UI.int(d.totals.pages)}</b><span>Pages</span></div>
      </section>
      <h3 style="margin-bottom:.75rem">Timeline</h3>
      <ol class="timeline">${d.timeline.slice(0, 25).map((t) => `<li data-s="${t.type === 'feedback' ? 'ready' : 'queued'}"><b>${t.type === 'feedback' ? 'Feedback: ' : ''}${UI.esc(t.title)}</b><span class="small muted"> ${UI.esc(t.detail)}</span><time>${UI.date(t.at)}</time></li>`).join('') || '<li>No activity yet.</li>'}</ol>`;
    document.getElementById('customerDialog').showModal();
  }
  document.getElementById('customerClose').addEventListener('click', () => document.getElementById('customerDialog').close());

  // ================================================================ CRM: feedback tickets
  async function feedback(status = '') {
    const { tickets } = await API.get('/api/admin/tickets' + (status ? '?status=' + status : ''));
    view.innerHTML = `
      ${head('Feedback', 'Replies are shown in the student\'s app and sent to their email.', `
        <div class="seg" role="radiogroup" aria-label="Filter">${[['', 'All'], ['open', 'Open'], ['replied', 'Replied'], ['closed', 'Closed']].map(([v, l]) => `<label><input type="radio" name="tstatus" value="${v}" ${v === status ? 'checked' : ''}><span>${l}</span></label>`).join('')}</div>`)}
      <section class="sheet flat">${tickets.map((t) => `
        <article class="ticket-card">
          <div class="spread"><div><b>${UI.esc(t.subject)}</b> ${t.rating ? `<span class="small" style="color:var(--magenta-ink)" aria-label="${t.rating} out of 5">${'★'.repeat(t.rating)}</span>` : ''}<br>
            <span class="xsmall muted">${UI.esc(t.customer_name)}, ${UI.esc(t.customer_email)}${t.job_ref ? ', job ' + UI.esc(t.job_ref) : ''}, ${UI.date(t.created_at)}</span></div>${UI.chip(t.status)}</div>
          <p style="margin:.6rem 0">${UI.esc(t.message)}</p>
          ${t.admin_reply ? `<div class="reply" style="padding:.7rem .9rem;background:var(--cyan-wash);border-radius:var(--r-ctl);font-size:var(--fs-sm)"><b>Your reply</b><br>${UI.esc(t.admin_reply)}</div>` : ''}
          ${t.status !== 'closed' ? `<form class="reply-form" data-id="${t.id}" style="margin-top:.75rem" novalidate>
            <div class="field" style="margin-bottom:.5rem"><label class="sr-only" for="r${t.id}">Reply</label><textarea class="textarea" id="r${t.id}" name="reply" style="min-height:70px" placeholder="Write a reply to ${UI.esc(t.customer_name)}"></textarea></div>
            <div class="row"><button class="btn btn-sm" data-status="replied">Send reply</button><button class="btn btn-ghost btn-sm" data-status="closed">Send and close</button></div>
          </form>` : ''}
        </article>`).join('') || '<p class="muted">No feedback here.</p>'}</section>`;
    view.querySelectorAll('input[name="tstatus"]').forEach((r) => r.addEventListener('change', () => feedback(r.value)));
    view.querySelectorAll('.reply-form').forEach((f) => f.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = e.submitter;
      UI.clearErrors(f);
      await UI.busy(btn, async () => {
        try {
          await API.post(`/api/admin/tickets/${f.dataset.id}/reply`, { reply: f.reply.value.trim(), status: btn.dataset.status });
          UI.toast('Reply sent to the student.', 'ok');
          feedback(status);
          refreshTicketCount();
        } catch (err) { UI.showError(err, f); }
      });
    }));
  }

  // ================================================================ Stations
  async function stations() {
    const { stations: list, staff } = await API.get('/api/admin/stations');
    view.innerHTML = `
      ${head('Stations', 'Status changes show up for students immediately.')}
      <section class="sheet flat"><div class="table-wrap"><table class="table">
        <thead><tr><th>Station</th><th>Status</th><th>Color</th><th class="right">Pages/min</th><th class="right">Queue</th><th>Staff</th><th></th></tr></thead>
        <tbody>${list.map((s) => `<tr>
          <td><b>${UI.esc(s.name)}</b><br><span class="xsmall muted">${UI.esc(s.location)}, ${UI.esc(s.hours)}</span></td>
          <td><select class="select" style="min-height:34px;width:auto" data-station="${s.id}" data-field="status" aria-label="Status of ${UI.esc(s.name)}">
            ${['open', 'out_of_paper', 'maintenance', 'closed'].map((v) => `<option value="${v}" ${v === s.status ? 'selected' : ''}>${UI.STATUS_LABELS[v]}</option>`).join('')}</select></td>
          <td>${s.color_capable ? 'Color and B&amp;W' : 'B&amp;W only'}</td>
          <td class="right"><input class="input num" style="width:80px;min-height:34px;text-align:right" type="number" min="1" max="200" value="${s.pages_per_minute}" data-station="${s.id}" data-field="pages_per_minute" aria-label="Pages per minute"></td>
          <td class="right num">${s.jobs_in_queue}, ${s.wait_minutes} min</td>
          <td class="small">${staff.filter((u) => u.station_id === s.id).map((u) => UI.esc(u.name)).join(', ') || '—'}</td>
          <td><a class="btn btn-ghost btn-sm" href="/staff/?station_id=${s.id}">Queue board</a></td>
        </tr>`).join('')}</tbody>
      </table></div></section>`;
    view.querySelectorAll('[data-station]').forEach((el) => el.addEventListener('change', async () => {
      const value = el.dataset.field === 'pages_per_minute' ? Number(el.value) : el.value;
      try {
        await API.patch(`/api/admin/stations/${el.dataset.station}`, { [el.dataset.field]: value });
        UI.toast('Station updated.', 'ok');
      } catch (err) { UI.showError(err); stations(); }
    }));
  }

  // ================================================================ API activity
  async function logs() {
    const d = await API.get('/api/admin/logs');
    const codeClass = (c) => (c < 300 ? 'code-ok' : c < 500 ? 'code-warn' : 'code-err');
    const q = d.email_queue;
    const qStatus = (m) => ({
      pending: `<span class="code-warn">Waiting</span><br><span class="xsmall muted">${m.attempts ? `try ${m.attempts + 1} of ${m.max_attempts} at ${UI.time(m.next_attempt_at)}` : 'about to send'}</span>`,
      sending: '<span class="muted">Sending…</span>',
      sent: '<span class="code-ok">Sent</span>',
      skipped: '<span class="muted">Skipped</span>',
      failed: `<span class="code-err">Failed</span><br><span class="xsmall muted">after ${m.attempts} ${m.attempts === 1 ? 'try' : 'tries'}</span>`,
    }[m.status] || m.status);
    view.innerHTML = `
      ${head('API activity', 'The latest requests to the UniPrint REST API, the email outbox, and every send attempt through Brevo. Refreshes every 5 seconds.')}
      <div class="dash">
        <section class="sheet flat span-2">
          <div class="spread"><h3>Email outbox</h3>
            <span class="row small">${['pending', 'sent', 'failed', 'skipped'].map((k) => `<span class="tag">${k} ${q.stats[k]}</span>`).join('')}</span></div>
          <p class="small muted" style="margin:.25rem 0 .75rem">Emails are saved in the same database transaction as the change that caused them, then sent by a worker. Temporary failures are retried after 1, 5, 25 and 125 minutes.</p>
          <div class="table-wrap"><table class="table"><thead><tr><th>Queued</th><th>To</th><th>Subject</th><th>Status</th><th></th></tr></thead><tbody>
            ${q.items.map((m) => `<tr><td class="xsmall">${UI.date(m.created_at)}</td><td>${UI.esc(m.to_email)}</td><td>${UI.esc(m.subject)}${m.last_error ? `<br><span class="xsmall muted">${UI.esc(m.last_error)}</span>` : ''}</td>
              <td>${qStatus(m)}</td><td class="right">${['failed', 'pending'].includes(m.status) ? `<button class="btn btn-ghost btn-sm" data-retry="${m.id}">Retry now</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">The outbox is empty.</td></tr>'}
          </tbody></table></div>
        </section>
        <section class="sheet flat span-2">
          <h3>Requests</h3>
          <div class="table-wrap"><table class="table"><thead><tr><th>Time</th><th>Request</th><th>Status</th><th class="right">User</th><th class="right">Duration</th></tr></thead><tbody>
            ${d.requests.map((r) => `<tr><td class="xsmall">${UI.time(r.created_at)}</td><td><span class="method ${r.method}">${r.method}</span> ${UI.esc(r.path)}</td>
              <td class="${codeClass(r.status_code)}">${r.status_code}</td><td class="right xsmall">${r.user_id ? '#' + r.user_id : 'guest'}</td><td class="right num xsmall">${r.duration_ms} ms</td></tr>`).join('')}
          </tbody></table></div>
        </section>
        <section class="sheet flat span-2">
          <h3>Emails (Brevo)</h3>
          <div class="table-wrap"><table class="table"><thead><tr><th>Time</th><th>To</th><th>Subject</th><th>Result</th></tr></thead><tbody>
            ${d.emails.map((m) => `<tr><td class="xsmall">${UI.date(m.created_at)}</td><td>${UI.esc(m.to_email)}</td><td>${UI.esc(m.subject)}</td>
              <td>${m.status === 'sent' ? '<span class="code-ok">Sent</span>' : m.status === 'failed' ? `<span class="code-err">Failed</span><br><span class="xsmall muted">${UI.esc(m.error || '')}</span>` : `<span class="muted">Skipped</span><br><span class="xsmall muted">${UI.esc(m.error || '')}</span>`}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No emails yet.</td></tr>'}
          </tbody></table></div>
        </section>
      </div>`;
    view.querySelectorAll('[data-retry]').forEach((b) => b.addEventListener('click', () => UI.busy(b, async () => {
      try {
        const { email } = await API.post(`/api/admin/emails/${b.dataset.retry}/retry`, {}, { idempotent: true });
        UI.toast(email.status === 'sent' ? 'Email sent.' : email.status === 'skipped' ? 'Skipped: Brevo is not configured.' : `Still failing: ${email.last_error || 'unknown error'}`, email.status === 'sent' ? 'ok' : 'error');
        logs();
      } catch (err) { UI.showError(err); }
    })));
    if (!stopPoll) stopPoll = UI.poll(() => { if (location.hash === '#logs') logs(); }, 5000);
  }

  // ================================================================ Audit trail
  /** { rates: { A4: { bw: 2 } } } -> { 'rates.A4.bw': 2 } so before/after can be compared line by line. */
  function flatten(obj, prefix = '', out = {}) {
    for (const [k, v] of Object.entries(obj || {})) {
      const key = prefix ? `${prefix}.${k}` : k;
      if (v && typeof v === 'object') flatten(v, key, out); else out[key] = v;
    }
    return out;
  }
  function diffHtml(before, after) {
    const b = flatten(before);
    const a = flatten(after);
    const keys = [...new Set([...Object.keys(b), ...Object.keys(a)])].filter((k) => String(b[k] ?? '') !== String(a[k] ?? ''));
    if (!keys.length) return '';
    return `<dl class="diff">${keys.slice(0, 8).map((k) => `<dt>${UI.esc(k)}</dt><dd>${k in b ? `<del>${UI.esc(b[k])}</del> → ` : ''}<ins>${UI.esc(a[k] ?? '—')}</ins></dd>`).join('')}</dl>`;
  }

  async function audit(filters = {}) {
    const qs = new URLSearchParams(Object.entries(filters).filter(([, v]) => v)).toString();
    const d = await API.get('/api/admin/audit' + (qs ? '?' + qs : ''));
    const c = d.chain;
    view.innerHTML = `
      ${head('Audit trail', 'Who changed what: prices, stock, stations, job status, refunds and staff sign-ins. Entries cannot be edited or deleted.')}
      <div class="chain ${c.ok ? 'ok' : 'bad'}" role="status">
        <b>${c.ok ? '✓ Chain verified' : '✗ Tampering detected'}</b>
        <span class="small">${c.ok
          ? `All ${UI.int(c.checked)} entries re-hashed: nothing was edited or deleted.`
          : `${c.broken_at ? `At entry #${c.broken_at}: ` : ''}${UI.esc(c.reason)}`}</span>
      </div>
      <form class="audit-filters" id="auditFilters">
        <select class="select" name="action" aria-label="Action">
          <option value="">All actions</option>
          ${d.actions.map((a) => `<option value="${UI.esc(a)}" ${a === filters.action ? 'selected' : ''}>${UI.esc(a)}</option>`).join('')}
        </select>
        <input class="input" name="q" placeholder="Search, e.g. UP-7F3K or A4" value="${UI.esc(filters.q || '')}" aria-label="Search">
        <button class="btn btn-ghost btn-sm">Filter</button>
      </form>
      <section class="sheet flat"><div class="table-wrap"><table class="table">
        <thead><tr><th>Time</th><th>Who</th><th>Action</th><th>What happened</th><th class="right">Hash</th></tr></thead>
        <tbody>${d.entries.map((e) => `<tr>
          <td class="xsmall">${UI.date(e.created_at)}</td>
          <td>${UI.esc(e.actor_name || (e.actor_role === 'system' ? 'System' : '—'))}<br><span class="actor-role">${UI.esc(e.actor_role)}</span></td>
          <td><span class="tag">${UI.esc(e.action)}</span></td>
          <td class="small">${UI.esc(e.summary)}${diffHtml(e.before, e.after)}</td>
          <td class="right"><span class="hash" title="${UI.esc(e.hash)}">${UI.esc(e.hash.slice(0, 10))}…</span></td>
        </tr>`).join('') || '<tr><td colspan="5" class="muted">Nothing recorded yet.</td></tr>'}</tbody>
      </table></div></section>`;
    document.getElementById('auditFilters').addEventListener('submit', (e) => {
      e.preventDefault();
      audit(Object.fromEntries(new FormData(e.currentTarget)));
    });
  }

  route();
})();
