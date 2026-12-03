// Staff "New / Edit application" window: mirrors the public apply form.
//   - CV drop zone with the same checks as the careers page (PDF or Word, size limit)
//   - when editing: shows the CV already on file and lets staff replace it
//   - older records that only have one free-text name are split into last / first / middle initial for editing
// crud.js fills the plain fields first; this file runs after it and adjusts what is specific to this form.
(() => {
  const modal = document.getElementById('appModal');
  if (!modal) return;
  const form = modal.querySelector('form');
  const cv = document.getElementById('app-cv');
  if (!cv) return;

  const drop = modal.querySelector('.file-drop');
  const text = drop.querySelector('strong');
  const hint = drop.querySelector('small');
  const icon = drop.querySelector('i');
  const err = modal.querySelector('.file-error');
  const current = document.getElementById('appCvCurrent');
  const reqMark = modal.querySelector('.js-cv-req');
  const optMark = modal.querySelector('.js-cv-opt');

  const maxMb = +cv.dataset.max;
  const max = maxMb * 1048576;
  const okName = n => /\.(pdf|docx?)$/i.test(n);
  const size = n => n >= 104858 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';

  let idle = ['Choose a file', 'PDF or Word, up to ' + maxMb + ' MB'];

  const refresh = () => {
    let f = cv.files[0];
    err.hidden = true;
    if (f && (!okName(f.name) || f.size > max)) {
      err.textContent = !okName(f.name)
        ? 'Please choose a PDF or Word file (.pdf, .doc or .docx).'
        : 'That file is too big. Please choose one under ' + maxMb + ' MB.';
      err.hidden = false;
      cv.value = '';
      f = null;
    }
    drop.classList.toggle('has-file', !!f);
    icon.className = f ? 'bi bi-check-circle-fill' : 'bi bi-cloud-arrow-up';
    text.textContent = f ? f.name : idle[0];
    hint.textContent = f ? size(f.size) + ' · select to change it' : idle[1];
  };

  cv.addEventListener('change', refresh);
  form.addEventListener('reset', () => setTimeout(refresh));
  ['dragenter', 'dragover'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('drag'); }));
  ['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('drag'); }));
  drop.addEventListener('drop', e => {
    if (e.dataTransfer.files.length) { cv.files = e.dataTransfer.files; refresh(); }
  });

  // "Juan D. Cruz" -> first "Juan", M.I. "D", last "Cruz". Used only for records saved before the name was split in three.
  const splitName = full => {
    const parts = String(full || '').trim().split(/\s+/).filter(Boolean);
    if (parts.length <= 1) return { first: parts[0] || '', mi: '', last: '' };
    const last = parts[parts.length - 1];
    let rest = parts.slice(0, -1);
    let mi = '';
    if (rest.length >= 2 && /^\p{L}\.?$/u.test(rest[rest.length - 1])) mi = rest.pop().replace('.', '').toUpperCase();
    return { first: rest.join(' '), mi, last };
  };

  // Interview details appear only while the status is "Scheduled for Interview".
  const ivBox = document.getElementById('interviewBox');
  const noteBox = document.getElementById('statusNoteBox');
  const statusSel = form.elements.status;
  const ivAt = form.elements.interview_at;
  const ivMode = form.elements.interview_mode;
  const ivWhere = form.elements.interview_where;
  const whereLabel = document.getElementById('app-whereLabel');
  const WHERE = { in_person: ['Location', 'HR office, ground floor'], phone: ['Phone number to call', '09171234567'], video: ['Meeting link', 'https://meet.google.com/abc-defg-hij'] };
  // Calendar picker (flatpickr). The real field keeps the "2026-12-02T14:30" format the server expects;
  // the person sees a friendly "December 2, 2026 at 2:30 PM" box that opens a calendar with a time selector.
  const FMT = 'Y-m-d\TH:i';
  const fp = (ivAt && window.flatpickr) ? window.flatpickr(ivAt, {
    enableTime: true,
    dateFormat: FMT,
    altInput: true,
    altFormat: 'F j, Y \a\t h:i K',
    altInputClass: 'form-control',
    minuteIncrement: 5,
    time_24hr: false,
    disableMobile: true,   // use this calendar on phones too, not the browser's own picker
    static: true,          // keep the calendar inside the modal so it stays clickable
    allowInput: false
  }) : null;
  // If the calendar library could not load (offline, blocked CDN), fall back to the browser's own date-time picker.
  if (!fp && ivAt) { ivAt.type = 'datetime-local'; ivAt.removeAttribute('placeholder'); }
  if (fp) { fp.altInput.id = 'app-interview_at_view'; fp.altInput.placeholder = 'Pick a date and time'; fp.altInput.setAttribute('aria-label', 'Interview date and time'); }
  const syncInterview = () => {
    const on = statusSel && statusSel.value === 'Scheduled for Interview';
    if (ivBox) ivBox.classList.toggle('d-none', !on);
    if (ivAt) ivAt.required = on;
    if (fp) fp.altInput.required = on;   // flatpickr copies "required" only once, so keep the visible box in step
    if (ivMode && ivWhere && whereLabel) {
      const w = WHERE[ivMode.value] || WHERE.in_person;
      whereLabel.textContent = w[0];
      ivWhere.placeholder = w[1];
      if (window.roomSync) window.roomSync(ivWhere);   // in person: room dropdown (scripts/app.js)
    }
  };
  if (statusSel) statusSel.addEventListener('change', syncInterview);
  if (ivMode) ivMode.addEventListener('change', syncInterview);
  form.addEventListener('reset', () => setTimeout(() => { if (fp) fp.clear(); syncInterview(); }));

  modal.addEventListener('show.bs.modal', ev => {
    const raw = ev.relatedTarget && ev.relatedTarget.dataset.json;
    const d = raw ? JSON.parse(raw) : null;
    const set = (name, v) => { if (form.elements[name]) form.elements[name].value = v || ''; };

    if (d) {
      if (d.last_name || d.first_name) {
        set('last_name', d.last_name); set('first_name', d.first_name); set('middle_initial', d.middle_initial);
      } else {
        const n = splitName(d.applicant_name);
        set('last_name', n.last); set('first_name', n.first); set('middle_initial', n.mi);
      }
      set('phone', String(d.phone || '').replace(/\D/g, '').slice(0, 15));   // the form only accepts digits
    }

    // CV: a new application follows the site setting; an existing one keeps its file unless a new one is chosen.
    const onFile = !!(d && d.cv_file);
    const mustHave = !d && cv.dataset.required === '1';
    cv.required = mustHave;
    if (reqMark) reqMark.hidden = !mustHave;
    if (optMark) optMark.hidden = mustHave;
    if (current) {
      current.classList.toggle('d-none', !onFile);
      const nm = current.querySelector('.js-cv-current-name');
      if (nm) nm.textContent = (d && d.cv_name) || 'resume';
    }
    idle = onFile
      ? ['Replace the CV or resume', 'PDF or Word, up to ' + maxMb + ' MB · leave empty to keep the current file']
      : ['Choose a file', 'PDF or Word, up to ' + maxMb + ' MB'];
    refresh();

    // Show the saved interview time (or an empty calendar) and don't block a time that was already saved in the past.
    if (fp) {
      const saved = d && d.interview_at ? String(d.interview_at).replace(' ', 'T').slice(0, 16) : '';
      fp.set('minDate', saved && saved < new Date().toISOString().slice(0, 10) ? saved : 'today');
      if (saved) fp.setDate(saved, false); else fp.clear();
    }

    // Status pipeline: when editing, only the statuses this application may move to next can be chosen
    // (STATUS_FLOW in services/tracking.php; the server checks the same rule). A new application may start anywhere.
    if (statusSel) {
      let flow = {};
      try { flow = JSON.parse(statusSel.dataset.flow || '{}'); } catch (e) { flow = {}; }
      const from = d && d.status;
      const next = from && flow[from] ? [from, ...flow[from]] : null;
      [...statusSel.options].forEach(o => {
        const off = !!next && !next.includes(o.value);
        o.disabled = off;
        o.hidden = off;   // hide as well, so the list only shows real choices
      });
      if (from) statusSel.value = from;
      const help = document.getElementById('app-statusFlowHelp');
      if (help) help.classList.toggle('d-none', !next);
    }

    // Status note only makes sense when changing an existing application; interview fields follow the status.
    if (noteBox) noteBox.classList.toggle('d-none', !d);
    syncInterview();
  });
})();
