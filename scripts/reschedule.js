// "Reschedule interview" window (components/reschedule-modal.php).
// Opened by any button with data-reschedule (Calendar pop-up, applicant details pop-up). If that button sits in
// another pop-up, that one closes first so two windows never stack. Saving reloads the page to show the new time.
(() => {
  const modalEl = document.getElementById('rescheduleModal');
  if (!modalEl) return;
  const form = document.getElementById('rescheduleForm');
  const msg = form.querySelector('.form-msg');
  const at = document.getElementById('rs-at');
  const mode = document.getElementById('rs-mode');
  const whereLabel = document.getElementById('rsWhereLabel');
  const where = document.getElementById('rs-where');
  const WHERE = { in_person: ['Location', 'HR office, ground floor'], phone: ['Phone number to call', '09171234567'], video: ['Meeting link', 'https://meet.google.com/abc-defg-hij'] };

  // ---- Calendar picker (flatpickr, the same one the Edit window uses). Loaded on first use, because the
  // Calendar page does not load it. If it cannot load, the browser's own date-and-time field is used instead.
  const FP = 'https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/';
  let fp = null, fpLoading = null;
  const loadPicker = () => {
    if (window.flatpickr) return Promise.resolve();
    if (!fpLoading) fpLoading = new Promise((resolve, reject) => {
      if (!document.querySelector('link[href*="flatpickr"]')) {
        const css = document.createElement('link'); css.rel = 'stylesheet'; css.href = FP + 'flatpickr.min.css'; document.head.appendChild(css);
      }
      const js = document.createElement('script'); js.src = FP + 'flatpickr.min.js'; js.onload = resolve; js.onerror = reject; document.head.appendChild(js);
    });
    return fpLoading;
  };
  const makePicker = () => {
    if (fp || !window.flatpickr) return;
    at.type = 'text';
    fp = window.flatpickr(at, {
      inline: true,                 // the calendar is always open in the window
      enableTime: true,
      dateFormat: 'Y-m-d\\TH:i',      // what the server expects, e.g. 2026-12-18T13:00
      altInput: true,               // what people see under the calendar, e.g. "Friday, 18 December 2026 at 1:00 PM"
      altFormat: 'l, j F Y \\a\\t h:i K',
      altInputClass: 'form-control rs-chosen',
      minuteIncrement: 5,
      time_24hr: false,
      minDate: 'today',
      defaultHour: 9,
      disableMobile: true
    });
    fp.altInput.readOnly = true;
    fp.altInput.tabIndex = -1;
    fp.altInput.placeholder = 'Choose a day, then a time';
    fp.altInput.setAttribute('aria-label', 'Chosen date and time');
  };

  const pad = n => String(n).padStart(2, '0');
  const nowLocal = () => { const d = new Date(); d.setMinutes(d.getMinutes() - (d.getMinutes() % 5)); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()); };
  const syncWhere = () => { const w = WHERE[mode.value] || WHERE.in_person; whereLabel.textContent = w[0]; where.placeholder = w[1]; if (window.roomSync) window.roomSync(where); };
  mode.addEventListener('change', syncWhere);

  const fill = d => {
    form.reset();
    msg.className = 'alert alert-danger form-msg d-none mb-0';
    form.elements.application_id.value = d.app;
    document.getElementById('rsWho').textContent = d.name + (d.role ? ', ' + d.role : '');
    document.getElementById('rsCurrent').textContent = (d.when
      ? 'Currently ' + d.when + (d.who_name ? ' with ' + d.who_name : '') + '.'
      : 'No date has been set yet.') + (d.note ? ' ' + d.note : '');
    const future = d.at && d.at >= nowLocal() ? d.at : '';
    if (fp) { if (future) fp.setDate(future, false); else fp.clear(); fp.jumpToDate(future || new Date()); }
    else { at.min = nowLocal(); at.value = future; }
    form.elements.interview_duration.value = String(d.duration || 30);
    mode.value = d.mode || 'in_person';
    where.value = d.where || '';
    form.elements.interviewer_id.value = d.who_id ? String(d.who_id) : '';
    syncWhere();
  };

  const openWith = d => {
    loadPicker().then(makePicker, () => {}).finally(() => { fill(d); bootstrap.Modal.getOrCreateInstance(modalEl).show(); });
  };
  // Also used by the calendar after an interview is dragged to a new day or time (scripts/calendar.js).
  window.openReschedule = openWith;

  document.addEventListener('click', ev => {
    const btn = ev.target.closest('[data-reschedule]');
    if (!btn) return;
    let d;
    try { d = JSON.parse(btn.dataset.reschedule); } catch (e) { return; }
    const show = () => openWith(d);
    const parent = btn.closest('.modal.show');
    if (parent && parent !== modalEl) {
      parent.addEventListener('hidden.bs.modal', show, { once: true });
      bootstrap.Modal.getInstance(parent).hide();
    } else show();
  });
  modalEl.addEventListener('shown.bs.modal', () => {
    const day = modalEl.querySelector('.flatpickr-day.selected, .flatpickr-day.today, .flatpickr-day:not(.flatpickr-disabled)');
    (fp ? day : at)?.focus();
  });

  form.addEventListener('submit', async ev => {
    ev.preventDefault();
    if (!at.value) { msg.textContent = 'Choose the new day on the calendar, then the time.'; msg.classList.remove('d-none'); return; }
    const btn = form.querySelector('[type=submit]');
    const label = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Saving…';
    msg.classList.add('d-none');
    try {
      const res = await fetch(form.dataset.api, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
      const data = await res.json();
      if (data.ok) { location.reload(); return; }
      msg.textContent = data.message || 'Could not save the new time.';
      msg.classList.remove('d-none');
    } catch (e) {
      msg.textContent = 'Could not reach the server. Check your connection and try again.';
      msg.classList.remove('d-none');
    }
    btn.disabled = false;
    btn.innerHTML = label;
  });
})();
