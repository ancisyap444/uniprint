/* =====================================================================
   Tiny chart helpers in plain HTML (no chart library to download).
   Every mark carries data-tip text; one shared tooltip follows the pointer.
   Each chart also ships a data table inside <details> for screen readers.
   ===================================================================== */
const Charts = {
  initTooltip() {
    const tip = document.getElementById('tip');
    if (!tip || tip.dataset.ready) return;
    tip.dataset.ready = '1';
    const show = (e) => {
      const el = e.target.closest('[data-tip]');
      if (!el) { tip.hidden = true; return; }
      tip.innerHTML = el.dataset.tip;
      tip.hidden = false;
      const x = Math.min(window.innerWidth - tip.offsetWidth - 8, e.clientX + 14);
      const y = Math.max(8, e.clientY - tip.offsetHeight - 12);
      tip.style.left = x + 'px';
      tip.style.top = y + 'px';
    };
    document.addEventListener('pointermove', show);
    document.addEventListener('pointerleave', () => { tip.hidden = true; });
    document.addEventListener('focusin', (e) => {
      const el = e.target.closest('[data-tip]');
      if (!el) { tip.hidden = true; return; }
      const r = el.getBoundingClientRect();
      show({ target: el, clientX: r.left + r.width / 2, clientY: r.top });
    });
  },

  niceMax(v) {
    if (v <= 0) return 1;
    const p = Math.pow(10, Math.floor(Math.log10(v)));
    for (const m of [1, 2, 2.5, 5, 10]) if (v <= m * p) return m * p;
    return 10 * p;
  },

  /** Vertical columns. items: [{ label, value, tip, highlight }] */
  columns(items, format = (v) => v) {
    const max = this.niceMax(Math.max(...items.map((i) => i.value), 0));
    const grid = [0.5, 1].map((f) => `<div class="gridline" style="bottom:${f * 100}%"><span>${format(max * f)}</span></div>`).join('');
    const cols = items.map((i) => `
      <div class="hit" tabindex="0" data-tip="${i.tip}">
        <div class="bar ${i.highlight ? 'today' : ''}" style="height:${(i.value / max) * 100}%"></div>
      </div>`).join('');
    const every = items.length > 10 ? 2 : 1;
    const labels = items.map((i, idx) => `<span>${idx % every === 0 || idx === items.length - 1 ? UI.esc(i.label) : ''}</span>`).join('');
    return `<div class="cols">${grid}${cols}</div><div class="col-labels" aria-hidden="true">${labels}</div>`;
  },

  /** Horizontal bars. items: [{ label, value, display }] */
  hbars(items) {
    const max = Math.max(...items.map((i) => i.value), 1);
    return `<div class="hbars">${items.map((i) => `
      <div class="hbar" data-tip="<b>${UI.esc(i.label)}</b>${UI.esc(i.display)}" tabindex="0">
        <span>${UI.esc(i.label)}</span>
        <span class="track"><span class="fill" style="display:block;width:${(i.value / max) * 100}%"></span></span>
        <span class="val">${UI.esc(i.display)}</span>
      </div>`).join('')}</div>`;
  },

  /** Part-to-whole bar with legend + direct labels. parts: [{ label, value, color }] */
  stacked(parts, unit) {
    const total = parts.reduce((s, p) => s + p.value, 0) || 1;
    const bar = parts.filter((p) => p.value > 0).map((p) => `<i style="flex:${p.value};background:${p.color}" data-tip="<b>${UI.esc(p.label)}</b>${UI.int(p.value)} ${unit} (${Math.round((p.value / total) * 100)}%)"></i>`).join('');
    const legend = parts.map((p) => `<span><i style="background:${p.color}"></i>${UI.esc(p.label)} <b class="num">${Math.round((p.value / total) * 100)}%</b></span>`).join('');
    return `<div class="stack-bar" role="img" aria-label="${parts.map((p) => `${p.label} ${Math.round((p.value / total) * 100)} percent`).join(', ')}">${bar}</div><div class="legend">${legend}</div>`;
  },

  /** Day-of-week × hour heatmap (sequential single hue). cells: [{dow 1-7, hour, jobs}] */
  heatmap(cells, hours = [7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19]) {
    const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const map = {};
    let max = 1;
    for (const c of cells) { map[`${c.dow}-${c.hour}`] = c.jobs; max = Math.max(max, c.jobs); }
    let html = '<span></span>' + hours.map((h) => `<span class="cl">${h % 12 || 12}${h < 12 ? 'a' : 'p'}</span>`).join('');
    for (const dow of [2, 3, 4, 5, 6, 7, 1]) {
      html += `<span class="rl">${days[dow - 1]}</span>`;
      for (const h of hours) {
        const v = map[`${dow}-${h}`] || 0;
        const a = v ? 0.12 + 0.88 * (v / max) : 0;
        html += `<span class="cell" tabindex="-1" style="${v ? `background:rgba(var(--seq),${a.toFixed(2)})` : ''}" data-tip="<b>${days[dow - 1]} ${h % 12 || 12}:00 ${h < 12 ? 'AM' : 'PM'}</b>${v} ${v === 1 ? 'job' : 'jobs'}"></span>`;
      }
    }
    return `<div class="heat">${html}</div><div class="heat-legend"><span>Fewer</span><span class="ramp"></span><span>More jobs</span></div>`;
  },

  table(headers, rows) {
    return `<details class="data"><summary>Show as table</summary><div class="table-wrap"><table class="table"><thead><tr>${headers.map((h) => `<th>${UI.esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr>${r.map((c) => `<td>${UI.esc(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div></details>`;
  },
};
window.Charts = Charts;
