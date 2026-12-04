// Interview calendar: the interviewer filter reloads, "Show cancelled" shows or hides at once, and selecting an interview opens its details pop-up.
// "Add to my calendar" saves a standard .ics file that Outlook, Google Calendar and phones can open.
(() => {
  const filters = document.querySelector('.cal-filters');
  const page = document.getElementById('calPage');
  const toggle = document.getElementById('calCancelled');
  // The interviewer filter loads that person's interviews from the server.
  if (filters) filters.addEventListener('change', ev => { if (ev.target !== toggle) filters.submit(); });
  // "Show cancelled" only shows or hides interviews already on the page: instant, no reload, no flicker.
  if (toggle && page) toggle.addEventListener('change', () => {
    const on = toggle.checked;
    page.classList.toggle('hide-cancelled', !on);
    const count = document.getElementById('calCount');
    if (count) {
      const n = Number(on ? count.dataset.all : count.dataset.active);
      count.querySelector('.js-n').textContent = n + (n === 1 ? ' interview' : ' interviews');
      const hint = count.querySelector('.js-hint'); if (hint) hint.hidden = n === 0;
      document.querySelectorAll('.js-empty').forEach(el => { el.hidden = n > 0; });
    }
    // Keep the choice in the address and in the month links, so it stays when moving between months.
    const fix = href => { const u = new URL(href, location.href); if (on) u.searchParams.set('cancelled', '1'); else u.searchParams.delete('cancelled'); return u.pathname + u.search; };
    history.replaceState(null, '', fix(location.href));
    document.querySelectorAll('.cal-nav a[href]').forEach(a => { a.href = fix(a.href); });
  });

  const modalEl = document.getElementById('calModal');
  if (!modalEl) return;
  const $ = id => document.getElementById(id);
  const STATUS = {
    scheduled: ['Scheduled', 'calendar-event'],
    completed: ['Completed', 'check-circle'],
    cancelled: ['Cancelled', 'x-circle'],
    no_show: ['Did not attend', 'person-x']
  };
  const WHERE = { 'In person': 'Location', 'Phone call': 'Phone number', 'Video call': 'Meeting link' };
  let current = null;

  const setText = (id, text) => { $(id).textContent = text || 'Not set'; $(id).classList.toggle('cal-m-empty', !text); };

  const open = ev => {
    current = ev;
    $('calTitle').textContent = ev.name;
    $('calRole').textContent = ev.role || '';
    const [label, icon] = STATUS[ev.status] || ['', 'calendar-event'];
    const st = $('calStatus');
    st.className = 'cal-m-status s-' + ev.status;
    st.replaceChildren();
    const i = document.createElement('i'); i.className = 'bi bi-' + icon; i.setAttribute('aria-hidden', 'true');
    st.append(i, document.createTextNode(' ' + label));
    setText('calWhen', ev.when);
    setText('calTime', ev.time + ' (' + ev.minutes + ' minutes)');
    setText('calMode', ev.mode);
    $('calWhereLabel').textContent = WHERE[ev.mode] || 'Location';
    const where = $('calWhere');
    where.replaceChildren();
    if (/^https?:\/\//i.test(ev.where)) {
      const a = document.createElement('a'); a.href = ev.where; a.target = '_blank'; a.rel = 'noopener'; a.textContent = ev.where;
      where.append(a); where.classList.remove('cal-m-empty');
    } else setText('calWhere', ev.where);
    setText('calWho2', ev.who);
    const contact = $('calContact');
    contact.replaceChildren();
    [['mailto:', ev.email], ['tel:', ev.phone]].forEach(([scheme, v]) => {
      if (!v) return;
      const a = document.createElement('a'); a.href = scheme + v.replace(scheme === 'tel:' ? /[^\d+]/g : /^$/, ''); a.textContent = v;
      if (contact.childNodes.length) contact.append(document.createElement('br'));
      contact.append(a);
    });
    if (!contact.childNodes.length) setText('calContact', '');
    else contact.classList.remove('cal-m-empty');
    $('calOpen').href = ev.url;
    $('calIcs').hidden = ev.status === 'cancelled';
    // Only a scheduled interview can be moved; the Reschedule window reads these values (scripts/reschedule.js).
    const rs = $('calResched');
    rs.hidden = ev.status !== 'scheduled';
    $('calCancel').hidden = ev.status !== 'scheduled';
    rs.dataset.reschedule = JSON.stringify({ app: ev.app, name: ev.name, role: ev.role, at: ev.at, duration: ev.minutes, mode: ev.mode_key, where: ev.where, who_id: ev.who_id, who_name: ev.who, when: ev.when_short });
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  };

  document.addEventListener('click', e => {
    if (e.target.closest('[data-reschedule]')) return;   // handled by scripts/reschedule.js
    const b = e.target.closest('[data-ev]');
    if (!b) return;
    try { open(JSON.parse(b.dataset.ev)); } catch (err) { console.error('Could not read this interview', err); }
  });

  // ---- Cancel interview ----
  const cancelEl = $('calCancelModal');
  if (cancelEl) {
    const form = $('calCancelForm'), go = $('calCancelGo'), msg = form.querySelector('.form-msg'), goLabel = go.innerHTML;
    $('calCancel').addEventListener('click', () => {
      if (!current) return;
      $('calCancelText').textContent = 'The interview with ' + current.name + ' on ' + current.when + ', ' + current.time + ' will be called off.';
      form.reset(); msg.classList.add('d-none');
      bootstrap.Modal.getOrCreateInstance(modalEl).hide();   // one window at a time
      modalEl.addEventListener('hidden.bs.modal', () => bootstrap.Modal.getOrCreateInstance(cancelEl).show(), { once: true });
    });
    cancelEl.addEventListener('shown.bs.modal', () => $('calCancelReason').focus());
    form.addEventListener('submit', async e => {
      e.preventDefault();
      if (!current) return;
      go.disabled = true;
      go.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Cancelling…';
      msg.classList.add('d-none');
      try {
        const body = new URLSearchParams({ csrf: cancelEl.dataset.csrf, action: 'cancel', application_id: current.app, reason: $('calCancelReason').value.trim() });
        const res = await fetch(cancelEl.dataset.api, { method: 'POST', body, credentials: 'same-origin' });
        if (res.status === 401) { location.href = (document.body.dataset.base || '') + '/auth/login.php'; return; }
        const data = await res.json().catch(() => ({ ok: false, message: 'The server had a problem (error ' + res.status + '). Please try again.' }));
        if (data.ok) { location.reload(); return; }   // the message shows after the reload
        msg.textContent = data.message || 'Could not cancel the interview. Please try again.';
      } catch (err) {
        msg.textContent = 'Could not reach the server. Check your connection and try again.';
      }
      msg.classList.remove('d-none');
      go.disabled = false; go.innerHTML = goLabel;
    });
  }

  // .ics: local times are written as "floating" times, so the interview shows at the same clock time it was booked for.
  const icsDate = s => s.replace(/[-:]/g, '').slice(0, 15);
  const esc = s => String(s || '').replace(/\\/g, '\\\\').replace(/;/g, '\\;').replace(/,/g, '\\,').replace(/\r?\n/g, '\\n');
  $('calIcs').addEventListener('click', () => {
    if (!current) return;
    const ev = current;
    const now = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
    const lines = [
      'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//La Rose Noire//Applications//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
      'BEGIN:VEVENT',
      'UID:interview-' + ev.id + '@larosenoire-applications',
      'DTSTAMP:' + now,
      'DTSTART:' + icsDate(ev.start),
      'DTEND:' + icsDate(ev.end),
      'SUMMARY:' + esc('Interview: ' + ev.name + (ev.role ? ' (' + ev.role + ')' : '')),
      'LOCATION:' + esc(ev.where || ev.mode),
      'DESCRIPTION:' + esc([ev.mode, ev.who ? 'Interviewer: ' + ev.who : '', ev.email ? 'Applicant email: ' + ev.email : '', ev.phone ? 'Applicant phone: ' + ev.phone : '', 'Application: ' + location.origin + ev.url].filter(Boolean).join('\n')),
      'END:VEVENT', 'END:VCALENDAR'
    ];
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([lines.join('\r\n') + '\r\n'], { type: 'text/calendar' }));
    a.download = 'interview-' + ev.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') + '.ics';
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  });
})();

// ---------- Week view: a line at the current time ----------
(() => {
  const col = document.querySelector('.wk-col.today');
  const grid = document.querySelector('.cal-week');
  if (!col || !grid) return;
  const line = document.createElement('div'); line.className = 'wk-now'; line.setAttribute('aria-hidden', 'true');
  col.append(line);
  const place = () => {
    const h0 = Number(getComputedStyle(grid).getPropertyValue('--h0')) || 8;
    const hours = Number(getComputedStyle(grid).getPropertyValue('--hours')) || 10;
    const now = new Date(), mins = now.getHours() * 60 + now.getMinutes() - h0 * 60;
    line.hidden = mins < 0 || mins > hours * 60;
    line.style.top = (mins / 60 * (col.clientHeight / hours)) + 'px';
  };
  place(); setInterval(place, 60000);
})();

// ---------- Drag an interview to reschedule it ----------
// Month: drop on another day (same time). Week: drop on a day at a time (snaps to 15 minutes).
// Nothing is saved here: the Reschedule window opens with the new time filled in, to check and save.
(() => {
  const page = document.getElementById('calPage');
  if (!page || !window.matchMedia('(hover: hover)').matches) return;
  const pad = n => String(n).padStart(2, '0');
  const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const DAY = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const label = at => { const d = new Date(at), h = d.getHours(); return DAY[d.getDay()] + ', ' + d.getDate() + ' ' + MON[d.getMonth()] + ' ' + d.getFullYear() + ', ' + ((h % 12) || 12) + ':' + pad(d.getMinutes()) + ' ' + (h < 12 ? 'AM' : 'PM'); };
  const timeOnly = mins => { const h = Math.floor(mins / 60), m = mins % 60; return ((h % 12) || 12) + ':' + pad(m) + ' ' + (h < 12 || h === 24 ? 'AM' : 'PM'); };
  const nowLocal = () => { const d = new Date(); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()); };
  const grid = document.querySelector('.cal-week');
  let drag = null, ghost = null, last = null;

  const clear = () => {
    document.querySelectorAll('.drop-ok, .drop-no').forEach(el => el.classList.remove('drop-ok', 'drop-no'));
    if (ghost) { ghost.remove(); ghost = null; }
  };
  // Where a drop at this point would put the interview, or null.
  const target = e => {
    const cell = e.target.closest('.cal-day[data-date], .wk-col[data-date]');
    if (!cell || !drag) return null;
    let mins = Number(drag.at.slice(11, 13)) * 60 + Number(drag.at.slice(14, 16));
    if (cell.classList.contains('wk-col')) {
      const h0 = Number(getComputedStyle(grid).getPropertyValue('--h0')) || 8;
      const hours = Number(getComputedStyle(grid).getPropertyValue('--hours')) || 10;
      const y = e.clientY - cell.getBoundingClientRect().top;
      mins = h0 * 60 + Math.round(y / (cell.clientHeight / hours) * 60 / 15) * 15;
      mins = Math.max(0, Math.min(24 * 60 - 15, mins));
    }
    const at = cell.dataset.date + 'T' + pad(Math.floor(mins / 60)) + ':' + pad(mins % 60);
    return { cell, at, mins, ok: at > nowLocal() };
  };

  page.addEventListener('dragstart', e => {
    const b = e.target.closest('.cal-ev[draggable="true"]');
    if (!b) return;
    try { drag = JSON.parse(b.dataset.ev); } catch (err) { drag = null; return; }
    b.classList.add('dragging');
    page.classList.add('cal-dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', drag.name);
  });
  page.addEventListener('dragend', e => {
    e.target.closest('.cal-ev')?.classList.remove('dragging');
    page.classList.remove('cal-dragging');
    clear(); drag = null; last = null;
  });
  page.addEventListener('dragover', e => {
    const t = target(e);
    if (!t) return;
    if (t.ok) { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; }
    if (last !== t.cell) { clear(); last = t.cell; }
    t.cell.classList.add(t.ok ? 'drop-ok' : 'drop-no');
    if (t.cell.classList.contains('wk-col')) {
      if (!ghost) { ghost = document.createElement('div'); ghost.className = 'wk-ghost'; ghost.setAttribute('aria-hidden', 'true'); t.cell.append(ghost); }
      const h0 = Number(getComputedStyle(grid).getPropertyValue('--h0')) || 8, hours = Number(getComputedStyle(grid).getPropertyValue('--hours')) || 10, px = t.cell.clientHeight / hours;
      ghost.style.top = ((t.mins - h0 * 60) / 60 * px) + 'px';
      ghost.style.height = Math.max(24, (drag.minutes || 30) / 60 * px - 3) + 'px';
      ghost.textContent = t.ok ? timeOnly(t.mins) : 'In the past';
    }
  });
  page.addEventListener('drop', e => {
    const t = target(e);
    if (!t || !t.ok) return;
    e.preventDefault();
    const ev = drag;
    clear();
    if (t.at === ev.at) return;   // dropped where it already was
    if (!window.openReschedule) return;
    window.openReschedule({
      app: ev.app, name: ev.name, role: ev.role, at: t.at, duration: ev.minutes, mode: ev.mode_key, where: ev.where,
      who_id: ev.who_id, who_name: ev.who, when: ev.when_short,
      note: 'New time from dragging: ' + label(t.at) + '. Check it, add a reason if you like, then save.'
    });
  });
})();
