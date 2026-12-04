// Applications page: click an applicant (the name, or anywhere on the row) to see every detail in a popup.
// The data comes from the row itself, so nothing is fetched. Edit and CV preview reuse the existing windows.
(() => {
  const modal = document.getElementById('detailModal');
  if (!modal) return;
  const $ = id => document.getElementById(id);
  const STATUS = { Pending: ['secondary', 'hourglass-split'], Reviewed: ['info', 'clipboard-check'], Shortlisted: ['primary', 'star'], 'Scheduled for Interview': ['warning', 'calendar-event'], Interviewed: ['primary', 'chat-dots'], Accepted: ['success', 'check-circle'], Rejected: ['danger', 'x-circle'], Withdrawn: ['secondary', 'box-arrow-left'] };
  const STEPS = ['Pending', 'Reviewed', 'Scheduled for Interview', 'Interviewed'];   // the last step is the decision: Shortlisted, Accepted or Rejected
  const slug = v => String(v || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  let row = null;
  let afterClose = null;   // what to open once this window has finished closing (Edit or CV preview)

  const parse = v => new Date(String(v).replace(' ', 'T'));
  // Same date style as the rest of the system: "4 Dec 2026, 9:55 AM" (with weekday: "Sun, 6 Dec 2026, 12:00 PM").
  const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const DAY = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const fmt = (d, opt = {}) => {
    const h = d.getHours(), m = String(d.getMinutes()).padStart(2, '0');
    const date = d.getDate() + ' ' + MON[d.getMonth()] + ' ' + d.getFullYear();
    return (opt.weekday ? DAY[d.getDay()] + ', ' : '') + date + (opt.time === false ? '' : ', ' + ((h % 12) || 12) + ':' + m + ' ' + (h < 12 ? 'AM' : 'PM'));
  };
  const when = v => {
    if (!v) return '';
    const d = parse(v);
    return isNaN(d) ? String(v) : fmt(d);
  };
  const ago = v => {
    const d = parse(v);
    if (!v || isNaN(d)) return '';
    const m = Math.floor((Date.now() - d) / 60000);
    if (m < 0) return '';
    if (m < 1) return 'just now';
    if (m < 60) return m + ' min ago';
    const h = Math.floor(m / 60);
    if (h < 24) return h + (h === 1 ? ' hour ago' : ' hours ago');
    const days = Math.floor(h / 24);
    if (days < 30) return days + (days === 1 ? ' day ago' : ' days ago');
    const mo = Math.floor(days / 30);
    return mo < 12 ? mo + (mo === 1 ? ' month ago' : ' months ago') : Math.floor(days / 365) + ' yr ago';
  };
  const inTime = v => {   // "in 3 days" for the future, "2 hours ago" for the past
    const d = parse(v);
    if (!v || isNaN(d)) return '';
    const m = Math.round((d - Date.now()) / 60000);
    if (m <= 0) return ago(v);
    if (m < 60) return 'in ' + m + ' min';
    const h = Math.round(m / 60);
    if (h < 24) return 'in ' + h + (h === 1 ? ' hour' : ' hours');
    const days = Math.round(h / 24);
    return 'in ' + days + (days === 1 ? ' day' : ' days');
  };
  const MODES = { in_person: ['In person', 'Location'], phone: ['Phone call', 'Phone number'], video: ['Video call', 'Meeting link'] };
  const notesApi = modal.dataset.notesApi, docsApi = modal.dataset.docsApi, csrfToken = modal.dataset.csrf;
  let reloadOnClose = false;   // set when a new CV was uploaded, so the list's CV button shows the new file
  let loadToken = 0;
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };
  const icon = name => el('i', 'bi bi-' + name);
  const badge = (cls, ic, text) => {
    const b = el('span', 'badge text-bg-' + cls);
    b.append(icon(ic + ' me-1'), document.createTextNode(text));
    return b;
  };
  const link = (href, text) => { const x = el('a', '', text); x.href = href; return x; };

  // Small "copy" button shown beside the email and phone number.
  // ---- Secret key (Admin only: the attribute is only on the page for that role, and the server checks again) ----
  const secretApi = modal.dataset.secretApi || '';
  const secretBox = a => {
    const box = el('div', 'sk-box');
    const btn = el('button', 'btn btn-sm btn-outline-secondary');
    btn.type = 'button';
    btn.innerHTML = '<i class="bi bi-key" aria-hidden="true"></i> Show key';
    const out = el('div', 'sk-out'); out.setAttribute('aria-live', 'polite');
    const call = async action => {
      btn.disabled = true;
      try {
        const res = await fetch(secretApi, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ csrf: csrfToken, action, id: a.id }) });
        const d = await res.json().catch(() => ({ ok: false, message: 'The server had a problem (error ' + res.status + ').' }));
        out.replaceChildren();
        if (!d.ok) { out.append(el('span', 'text-danger small', d.message || 'Could not get the key.')); btn.disabled = false; return; }
        if (!d.stored) {
          out.append(el('span', 'small text-body-secondary d-block', d.message));
          const reset = el('button', 'btn btn-sm btn-outline-danger mt-2'); reset.type = 'button';
          reset.innerHTML = '<i class="bi bi-arrow-repeat" aria-hidden="true"></i> Issue a new key';
          reset.addEventListener('click', () => askInline(reset, 'Issue a new secret key for ' + (a.applicant_name || 'this applicant') + '? Any old key stops working, so give the new key to the applicant yourself.', 'Issue new key', () => call('reset')));
          out.append(reset); btn.hidden = true; return;
        }
        const code = el('code', 'sk-key', d.key);
        out.append(code, copyBtn(d.key, 'secret key'));
        out.append(el('span', 'small text-body-secondary d-block', (d.reset ? 'New key issued. ' : '') + (d.valid ? 'Lets the applicant change details until ' : 'Change window ended ') + d.expires + '. It always works for checking progress.'));
        btn.hidden = true;
      } catch (e) { out.replaceChildren(el('span', 'text-danger small', 'Could not reach the server.')); btn.disabled = false; }
    };
    btn.addEventListener('click', () => call('view'));
    box.append(btn, out);
    return box;
  };

  // A small "Are you sure?" row inside the panel (instead of the browser's own pop-up box).
  // Focus starts on the safe choice; Escape or "Keep" closes it.
  const askInline = (after, text, yesLabel, onYes, back = after) => {
    after.parentElement.querySelectorAll(':scope > .dp-ask').forEach(x => x.remove());
    const row = el('div', 'dp-ask');
    row.setAttribute('role', 'group'); row.setAttribute('aria-label', text);
    const msg = el('span', 'dp-ask-text', text);
    const yes = el('button', 'btn btn-sm btn-danger'); yes.type = 'button'; yes.textContent = yesLabel;
    const no = el('button', 'btn btn-sm btn-outline-secondary'); no.type = 'button'; no.textContent = 'Keep';
    const close = () => { row.remove(); back.focus(); };
    no.addEventListener('click', close);
    row.addEventListener('keydown', e => { if (e.key === 'Escape') { e.stopPropagation(); close(); } });
    yes.addEventListener('click', () => { row.remove(); onYes(); });
    row.append(msg, yes, no);
    after.insertAdjacentElement('afterend', row);
    no.focus();
  };
  const say = (text, type) => { if (window.appToast) appToast(text, type); };

  const copyBtn = (value, what) => {
    const b = el('button', 'dp-copy');
    b.type = 'button';
    b.title = 'Copy ' + what;
    b.setAttribute('aria-label', 'Copy ' + what);
    b.append(icon('clipboard'));
    b.addEventListener('click', async () => {
      if (!(await window.copyText(value, b))) { window.copyFailed(what); return; }
      b.replaceChildren(icon('check2'));
      b.classList.add('done');
      setTimeout(() => { b.replaceChildren(icon('clipboard')); b.classList.remove('done'); }, 1500);
    });
    return b;
  };

  // A titled card holding label / value rows.
  const card = (title, ic, rows, cls) => {
    const sec = el('section', 'dp-card' + (cls ? ' ' + cls : ''));
    const h = el('h3', 'dp-card-title');
    h.append(icon(ic), document.createTextNode(title));
    const dl = el('dl', 'dp-dl');
    rows.filter(Boolean).forEach(([label, content, extra]) => {
      const wrap = el('div', 'dp-row');
      const dt = el('dt', '', label);
      const dd = el('dd');
      if (content instanceof Node) dd.append(content);
      else if (content) dd.textContent = content;
      else dd.append(el('span', 'detail-empty', 'Not provided'));
      if (extra) dd.append(extra);
      wrap.append(dt, dd);
      dl.append(wrap);
    });
    sec.append(h, dl);
    return sec;
  };

  // Progress through the hiring steps.
  const steps = status => {
    const ol = $('dSteps');
    ol.replaceChildren();
    const decided = ['Shortlisted', 'Accepted', 'Rejected', 'Withdrawn'].includes(status);
    const last = STEPS.length;
    const at = decided ? last : Math.max(0, STEPS.indexOf(status));
    [...STEPS, decided ? status : 'Decision'].forEach((label, i) => {
      const li = el('li', 'dp-step' + (i < at ? ' done' : i === at ? ' now' : '') + (i === last && decided ? ' ' + slug(status) : ''));
      li.append(el('span', 'dp-dot', i < at || (i === last && decided) ? '' : String(i + 1)), el('span', 'dp-step-label', label));
      if (i < at || (i === last && decided)) li.firstChild.append(icon(i === last && status === 'Rejected' ? 'x-lg' : i === last && status === 'Withdrawn' ? 'box-arrow-left' : i === last && status === 'Shortlisted' ? 'star-fill' : 'check-lg'));
      if (i === at) li.setAttribute('aria-current', 'step');
      ol.append(li);
    });
  };

  const statusBadge = st => { const [c, i] = STATUS[st] || ['secondary', 'circle']; return badge(c, i, st); };

  const renderHistory = (box, list) => {
    box.replaceChildren();
    if (!list.length) { box.append(el('div', 'detail-empty', 'No status changes recorded yet.')); return; }
    const ol = el('ol', 'dp-timeline');
    list.forEach(h => {
      const li = el('li', 'dp-tl-item');
      const top = el('div', 'dp-tl-top');
      if (h.from_status) top.append(statusBadge(h.from_status), icon('arrow-right dp-arrow'));
      top.append(statusBadge(h.to_status));
      const meta = el('div', 'dp-tl-meta', (h.changed_by_name || 'System') + ' · ' + when(h.changed_at) + (ago(h.changed_at) ? ' (' + ago(h.changed_at) + ')' : ''));
      li.append(top, meta);
      if (h.note) li.append(el('div', 'dp-tl-note', h.note));
      ol.append(li);
    });
    box.append(ol);
  };

  const renderThread = (box, state, a) => {
    box.replaceChildren();
    if (!state.ready) { box.append(el('div', 'detail-empty', 'Staff notes are not set up yet. Run connection/features_update.sql once to turn them on.')); return; }
    const form = el('div', 'dp-note-form');
    const ta = el('textarea', 'form-control');
    ta.rows = 2; ta.maxLength = 2000; ta.placeholder = 'Add a private note for the team…'; ta.setAttribute('aria-label', 'New staff note');
    const bar = el('div', 'dp-note-bar');
    const msg = el('span', 'dp-note-msg');
    const add = el('button', 'btn btn-sm btn-primary');
    add.type = 'button';
    add.append(icon('plus-lg me-1'), document.createTextNode('Add note'));
    add.addEventListener('click', async () => {
      const body = ta.value.trim();
      if (!body) { msg.textContent = 'Write a note first.'; return; }
      add.disabled = true; msg.textContent = '';
      try {
        const fd = new FormData();
        fd.append('csrf', csrfToken); fd.append('action', 'add'); fd.append('id', a.id); fd.append('body', body);
        const res = await fetch(notesApi, { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (!data.ok) { msg.textContent = data.message || 'Could not save the note.'; return; }
        state.notes.unshift(data.note);
        renderThread(box, state, a);
      } catch (e) { msg.textContent = 'Could not reach the server. Try again.'; }
      finally { add.disabled = false; }
    });
    bar.append(msg, add);
    form.append(ta, bar);
    box.append(form);

    if (!state.notes.length) { box.append(el('div', 'detail-empty', 'No notes yet.')); return; }
    const list = el('ul', 'dp-notes-list');
    state.notes.forEach(n => {
      const li = el('li', 'dp-note');
      const head = el('div', 'dp-note-head');
      head.append(el('strong', '', n.author_name), el('span', '', when(n.created_at) + (ago(n.created_at) ? ' · ' + ago(n.created_at) : '')));
      if (+n.author_id === state.me || state.canDeleteAny) {
        const del = el('button', 'dp-note-del');
        del.type = 'button'; del.title = 'Delete this note'; del.setAttribute('aria-label', 'Delete this note');
        del.append(icon('trash3'));
        del.addEventListener('click', () => askInline(head, 'Delete this note? It moves to the Archive.', 'Delete note', async () => {
          const fd = new FormData();
          fd.append('csrf', csrfToken); fd.append('action', 'delete'); fd.append('note_id', n.id);
          try {
            const res = await fetch(notesApi, { method: 'POST', body: fd, credentials: 'same-origin' });
            const data = await res.json();
            if (!data.ok) { say(data.message || 'Could not delete the note.', 'danger'); return; }
            state.notes = state.notes.filter(x => x.id !== n.id);
            renderThread(box, state, a);
            say('Note deleted.', 'success');
          } catch (e) { say('Could not reach the server. Check your connection and try again.', 'danger'); }
        }, del));
        head.append(del);
      }
      li.append(head, el('div', 'dp-note-body', n.body));
      list.append(li);
    });
    box.append(list);
  };

  // ---- Documents: every file of the application (CV versions, cover letter, certificates, IDs, other) ----
  const fileSize = n => n == null ? '' : n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
  const extIcon = ext => ext === 'pdf' ? ['pdf', 'file-earmark-pdf'] : ['doc', 'docx'].includes(ext) ? ['doc', 'file-earmark-word'] : ['jpg', 'jpeg', 'png'].includes(ext) ? ['img', 'file-earmark-image'] : ['none', 'file-earmark'];
  const cvModalEl = document.getElementById('cvModal');

  const previewDoc = (d, a) => {
    if (!cvModalEl) { window.location.href = d.download_url; return; }
    // The CV preview window reads these data-* values from the button that opened it.
    const trigger = document.createElement('button');
    Object.assign(trigger.dataset, { view: d.view_url, download: d.download_url, name: a.applicant_name || 'Applicant', file: d.name, ext: d.ext, eyebrow: d.kind_label + ' preview' });
    afterClose = () => bootstrap.Modal.getOrCreateInstance(cvModalEl).show(trigger);
    bootstrap.Modal.getInstance(modal).hide();
  };

  const renderDocs = (box, data, a) => {
    box.replaceChildren();
    if (!data.ready) { box.append(el('div', 'detail-empty', 'Documents are not set up yet. Run connection/documents_update.sql once to turn them on.')); return; }

    // List
    if (!data.documents.length) box.append(el('div', 'detail-empty', 'No documents yet.'));
    else {
      const ul = el('ul', 'dp-docs');
      data.documents.forEach(d => {
        const li = el('li', 'dp-doc' + (d.current ? '' : ' old'));
        const [cls, ic] = d.locked ? ['none', 'lock'] : extIcon(d.ext);
        const ico = el('span', 'dp-cv-ico ' + cls);
        ico.append(icon(ic));
        const meta = el('div', 'dp-cv-meta');
        const top = el('strong', 'text-truncate', d.name);
        const tags = el('div', 'dp-doc-tags');
        tags.append(badge('light', d.icon, d.kind_label));
        if (d.kind === 'cv') tags.append(d.current ? badge('success', 'check-circle', 'Current') : badge('secondary', 'clock-history', 'Older version'));
        const by = d.by === 'applicant' ? 'Uploaded by the applicant' : 'Uploaded by staff';
        meta.append(top, tags, el('small', '', [by, when(d.uploaded_at), fileSize(d.size), d.ext ? d.ext.toUpperCase() : ''].filter(Boolean).join(' · ')));
        li.append(ico, meta);
        if (d.locked) {
          li.append(el('small', 'dp-doc-locked', data.id_note || 'You cannot open this document.'));
        } else {
          const btns = el('div', 'dp-cv-btns');
          const view = el('button', 'btn btn-sm btn-outline-secondary');
          view.type = 'button';
          view.setAttribute('aria-label', 'Preview ' + d.name);
          view.append(icon('eye me-1'), document.createTextNode('Preview'));
          view.addEventListener('click', () => previewDoc(d, a));
          const dl = el('a', 'btn btn-sm btn-outline-secondary');
          dl.href = d.download_url;
          dl.setAttribute('aria-label', 'Download ' + d.name);
          dl.append(icon('download me-1'), document.createTextNode('Download'));
          btns.append(view, dl);
          li.append(btns);
        }
        ul.append(li);
      });
      box.append(ul);
    }

    // Upload form
    if (!data.kinds.length) return;
    const form = el('div', 'dp-doc-form');
    const kindSel = el('select', 'form-select form-select-sm');
    kindSel.setAttribute('aria-label', 'Kind of document');
    data.kinds.forEach(k => { const o = new Option(k.label, k.value); o.dataset.accept = k.accept; kindSel.add(o); });
    kindSel.value = data.kinds.some(k => k.value === 'certificate') ? 'certificate' : data.kinds[0].value;
    const file = el('input', 'form-control form-control-sm');
    file.type = 'file';
    file.setAttribute('aria-label', 'File to upload');
    const syncAccept = () => { file.accept = kindSel.selectedOptions[0].dataset.accept; };
    kindSel.addEventListener('change', syncAccept);
    syncAccept();
    const up = el('button', 'btn btn-sm btn-primary');
    up.type = 'button';
    up.append(icon('upload me-1'), document.createTextNode('Upload'));
    const msg = el('span', 'dp-note-msg');
    msg.setAttribute('role', 'status');
    const hint = el('div', 'form-text', 'PDF or Word for CVs and cover letters; certificates, IDs and other files may also be JPG or PNG. Up to ' + data.max_mb + ' MB. Uploading a CV makes it the current CV.');
    up.addEventListener('click', async () => {
      const f = file.files[0];
      if (!f) { msg.textContent = 'Choose a file first.'; return; }
      if (f.size > data.max_mb * 1048576) { msg.textContent = 'That file is too big. Please choose one under ' + data.max_mb + ' MB.'; return; }
      up.disabled = true; msg.textContent = '';
      try {
        const fd = new FormData();
        fd.append('csrf', csrfToken); fd.append('action', 'upload'); fd.append('id', a.id); fd.append('kind', kindSel.value); fd.append('file', f);
        const res = await fetch(docsApi, { method: 'POST', body: fd, credentials: 'same-origin' });
        const out = await res.json();
        if (!out.ok) { msg.textContent = out.message || 'Could not upload the file.'; return; }
        if (out.cv_changed) reloadOnClose = true;
        renderDocs(box, out, a);
        const done = box.querySelector('.dp-doc-form .dp-note-msg');
        if (done) { done.classList.add('ok'); done.textContent = out.message; }
      } catch (e) { msg.textContent = 'Could not reach the server. Try again.'; }
      finally { up.disabled = false; }
    });
    const row1 = el('div', 'dp-doc-form-row');
    row1.append(kindSel, file, up);
    form.append(row1, hint, msg);
    box.append(form);
  };

  const loadDocs = async (a, box, stillCurrent) => {
    if (!docsApi) return;
    try {
      const res = await fetch(docsApi + '?id=' + encodeURIComponent(a.id), { credentials: 'same-origin' });
      const data = await res.json();
      if (!stillCurrent()) return;
      if (!data.ok) throw new Error(data.message || 'failed');
      renderDocs(box, data, a);
    } catch (e) {
      if (stillCurrent()) box.replaceChildren(el('div', 'detail-empty', 'Could not load the documents.'));
    }
  };

  const loadActivity = async (a, thread, hist, stillCurrent) => {
    try {
      const res = await fetch(notesApi + '?id=' + encodeURIComponent(a.id), { credentials: 'same-origin' });
      const data = await res.json();
      if (!stillCurrent()) return;
      if (!data.ok) throw new Error(data.message || 'failed');
      renderThread(thread, { ready: data.notes_ready, notes: data.notes, me: data.me, canDeleteAny: data.can_delete_any }, a);
      if (data.history_ready) renderHistory(hist, data.history);
      else { hist.replaceChildren(el('div', 'detail-empty', 'Status history is not set up yet. Run connection/features_update.sql once to turn it on.')); }
    } catch (e) {
      if (!stillCurrent()) return;
      thread.replaceChildren(el('div', 'detail-empty', 'Could not load staff notes.'));
      hist.replaceChildren(el('div', 'detail-empty', 'Could not load the status history.'));
    }
  };

  // Clicking anywhere on a row opens it, except on its own buttons and links.
  document.addEventListener('click', ev => {
    const tr = ev.target.closest('tr[data-detail]');
    if (!tr || ev.target.closest('a, button, .btn-group, .dropdown, .dropdown-menu')) return;
    const link = tr.querySelector('.name-link');
    if (link) link.click();
  });

  modal.addEventListener('show.bs.modal', ev => {
    row = ev.relatedTarget ? ev.relatedTarget.closest('tr') : null;
    if (!row) return;
    const editBtn = row.querySelector('[data-bs-target="#appModal"]');
    const cvBtn = row.querySelector('[data-bs-target="#cvModal"]');
    const a = JSON.parse(editBtn.dataset.json);
    const [sc, si] = STATUS[a.status] || ['secondary', 'circle'];

    // Header
    const av = $('dAv');
    av.textContent = (a.applicant_name || '?').trim().charAt(0).toUpperCase();
    av.className = 'av dp-av st-' + slug(a.status);
    $('detailTitle').textContent = a.applicant_name || '';
    $('dSub').textContent = a.position || '';

    // Badges and progress
    const badges = $('dBadges');
    badges.replaceChildren(badge(sc, si, a.status || ''));
    badges.append(a.source === 'public' ? badge('light', 'globe2', 'Applied on the careers page') : badge('light', 'person-walking', 'Walk-in' + (a.created_by_name ? ', entered by ' + a.created_by_name + (a.created_by_role ? ' (' + a.created_by_role + ')' : '') : '')));
    if (a.self_updated_at) badges.append(badge('info', 'pencil-square', 'Edited by applicant'));
    steps(a.status);

    // Quick actions
    const actions = $('dActions');
    actions.replaceChildren();
    const act = (node, ic, label) => { node.prepend(icon(ic + ' me-1'), document.createTextNode(label)); actions.append(node); return node; };
    if (a.email) act(Object.assign(el('a', 'btn btn-sm btn-outline-primary'), { href: 'mailto:' + a.email }), 'envelope', 'Email');
    if (a.phone) act(Object.assign(el('a', 'btn btn-sm btn-outline-primary'), { href: 'tel:' + a.phone.replace(/[^\d+]/g, '') }), 'telephone', 'Call');
    if (cvBtn) {
      const prev = act(el('button', 'btn btn-sm btn-outline-primary'), 'eye', 'Preview CV');
      prev.type = 'button';
      prev.addEventListener('click', () => { afterClose = () => cvBtn.click(); bootstrap.Modal.getInstance(modal).hide(); });
    }
    actions.classList.toggle('d-none', !actions.children.length);

    // Cards
    const grid = $('dGrid');
    grid.replaceChildren();

    const nameParts = a.last_name && a.first_name ? a.last_name + ', ' + a.first_name + (a.middle_initial ? ' ' + a.middle_initial + '.' : '') : '';
    grid.append(card('Contact', 'person-lines-fill', [
      ['Full name', a.applicant_name],
      nameParts ? ['Last, first M.I.', nameParts] : null,
      ['Email', a.email ? link('mailto:' + a.email, a.email) : '', a.email ? copyBtn(a.email, 'email') : null],
      ['Phone', a.phone ? link('tel:' + a.phone.replace(/[^\d+]/g, ''), a.phone) : '', a.phone ? copyBtn(a.phone, 'phone number') : null]
    ]));

    grid.append(card('Application', 'briefcase', [
      ['Position', a.position],
      ['Applicant no.', '#' + a.id],
      ['Source', a.source === 'public' ? 'Public careers page' : 'Walk-in, entered by ' + (a.created_by_name ? a.created_by_name + (a.created_by_role ? ' (' + a.created_by_role + ')' : '') : 'a staff member')],
      ...('owner_name' in a ? [['In charge', a.owner_name || 'Nobody yet']] : []),
      ...(secretApi ? [['Secret key', secretBox(a)]] : [])
    ]));

    // Interview card (only while one is scheduled)
    if (a.interview_at) {
      const [modeName, whereLabel] = MODES[a.interview_mode] || MODES.in_person;
      let whereNode = a.interview_where || '';
      if (/^https?:\/\//i.test(whereNode)) { whereNode = link(whereNode, whereNode); whereNode.target = '_blank'; whereNode.rel = 'noopener'; }
      const startD = parse(a.interview_at);
      const whenText = isNaN(startD) ? a.interview_at : fmt(startD, { weekday: true });
      const ivCard = card('Interview', 'calendar-event', [
        ['When', el('span', '', whenText + (inTime(a.interview_at) ? ' · ' + inTime(a.interview_at) : ''))],
        ['Length', a.interview_duration ? a.interview_duration + ' minutes' : ''],
        ['Held', modeName],
        [whereLabel, whereNode],
        ['Interviewer', a.interviewer_name || '']
      ], 'dp-wide dp-interview');
      // Reschedule: opens the shared window (components/reschedule-modal.php, scripts/reschedule.js)
      const rs = el('button', 'btn btn-sm btn-outline-secondary dp-card-action js-resched');   // amber: a change to take care with
      rs.type = 'button';
      rs.append(icon('calendar2-week me-1'), document.createTextNode('Reschedule'));
      rs.dataset.reschedule = JSON.stringify({
        app: a.id, name: a.applicant_name, role: a.position, at: String(a.interview_at).replace(' ', 'T').slice(0, 16),
        duration: a.interview_duration, mode: a.interview_mode, where: a.interview_where || '', who_id: a.interviewer_id || '', who_name: a.interviewer_name || '',
        when: isNaN(startD) ? a.interview_at : fmt(startD, { weekday: true })
      });
      ivCard.querySelector('.dp-card-title').append(rs);
      grid.append(ivCard);
    } else if (a.status === 'Scheduled for Interview') {
      const c = card('Interview', 'calendar-event', [], 'dp-wide dp-interview');
      c.querySelector('.dp-dl').replaceWith(el('div', 'detail-empty', 'No interview date has been set yet.'));
      const set = el('button', 'btn btn-sm btn-outline-secondary dp-card-action');
      set.type = 'button';
      set.append(icon('calendar-plus me-1'), document.createTextNode('Set a date'));
      set.dataset.reschedule = JSON.stringify({ app: a.id, name: a.applicant_name, role: a.position, at: '', duration: 30, mode: 'in_person', where: '', who_id: '', who_name: '', when: '' });
      c.querySelector('.dp-card-title').append(set);
      grid.append(c);
    }

    // CV card
    const cvBox = el('div', 'dp-cv');
    if (cvBtn) {
      const ext = (cvBtn.dataset.ext || '').toLowerCase();
      const ico = el('span', 'dp-cv-ico ' + (ext === 'pdf' ? 'pdf' : 'doc'));
      ico.append(icon(ext === 'pdf' ? 'file-earmark-pdf' : 'file-earmark-word'));
      const meta = el('div', 'dp-cv-meta');
      meta.append(el('strong', 'text-truncate', cvBtn.dataset.file || 'resume'), el('small', '', (ext || 'file').toUpperCase() + ' document'));
      const btns = el('div', 'dp-cv-btns');
      const view = el('button', 'btn btn-sm btn-outline-secondary');
      view.type = 'button';
      view.append(icon('eye me-1'), document.createTextNode('Preview'));
      view.addEventListener('click', () => { afterClose = () => cvBtn.click(); bootstrap.Modal.getInstance(modal).hide(); });
      const dl = el('a', 'btn btn-sm btn-outline-secondary');
      dl.href = cvBtn.dataset.download;
      dl.append(icon('download me-1'), document.createTextNode('Download'));
      btns.append(view, dl);
      cvBox.append(ico, meta, btns);
    } else {
      const ico = el('span', 'dp-cv-ico none');
      ico.append(icon('file-earmark-x'));
      const meta = el('div', 'dp-cv-meta');
      meta.append(el('strong', '', 'No CV on file'), el('small', '', 'Use Edit to upload one for this applicant.'));
      cvBox.append(ico, meta);
    }
    const cvCard = card('CV / resume', 'paperclip', [], 'dp-wide');
    cvCard.querySelector('.dp-dl').replaceWith(cvBox);
    grid.append(cvCard);

    // Documents (loaded from the server)
    const docsCard = card('Documents', 'folder2-open', [], 'dp-wide');
    const docsBox = el('div', 'dp-docs-box');
    docsBox.append(el('div', 'detail-empty', 'Loading…'));
    docsCard.querySelector('.dp-dl').replaceWith(docsBox);
    grid.append(docsCard);

    // Notes
    const notesCard = card('About the applicant', 'chat-left-text', [], 'dp-wide');
    notesCard.querySelector('.dp-dl').replaceWith(a.notes ? el('div', 'detail-notes dp-notes', a.notes) : el('div', 'detail-empty', 'Nothing written yet.'));
    grid.append(notesCard);

    // Staff notes and status history load from the server
    const mine = ++loadToken;
    const staffCard = card('Staff notes', 'journal-text', [], 'dp-wide');
    staffCard.querySelector('.dp-card-title').append(el('span', 'dp-private', 'Private: applicants never see these'));
    const thread = el('div', 'dp-thread');
    staffCard.querySelector('.dp-dl').replaceWith(thread);
    const histCard = card('Status history', 'arrow-repeat', [], 'dp-wide');
    const hist = el('div', 'dp-hist');
    histCard.querySelector('.dp-dl').replaceWith(hist);
    thread.append(el('div', 'detail-empty', 'Loading…'));
    hist.append(el('div', 'detail-empty', 'Loading…'));
    grid.append(staffCard, histCard);
    loadActivity(a, thread, hist, () => mine === loadToken);
    loadDocs(a, docsBox, () => mine === loadToken);

    // Activity
    const open = a.source === 'public' && a.secret_expires_at ? parse(a.secret_expires_at) > new Date() : null;
    const when2 = v => { const t = when(v), r = ago(v); return t ? el('span', '', t + (r ? ' · ' + r : '')) : ''; };
    grid.append(card('Activity', 'clock-history', [
      ['Applied', when2(a.created_at)],
      a.updated_at && a.updated_at !== a.created_at ? ['Last updated', when2(a.updated_at)] : null,
      a.self_updated_at ? ['Edited by applicant', when2(a.self_updated_at)] : null,
      a.source === 'public' && a.secret_expires_at ? ['Applicant can edit', open ? 'Until ' + when(a.secret_expires_at) : 'No (secret key expired ' + when(a.secret_expires_at) + ')'] : null
    ], 'dp-wide'));
  });

  // ---- Side panel: move to the previous / next applicant in the list (buttons, or the ↑ and ↓ keys) ----
  const listRows = () => Array.from(document.querySelectorAll('table.dtable tbody tr')).filter(tr => tr.querySelector('[data-bs-target="#appModal"][data-json]') && tr.offsetParent !== null);
  const markRow = () => {
    document.querySelectorAll('tr.row-current').forEach(tr => tr.classList.remove('row-current'));
    const rows = listRows(), i = rows.indexOf(row);
    if (row) { row.classList.add('row-current'); row.scrollIntoView({ block: 'nearest' }); }
    $('dPrev').disabled = i <= 0;
    $('dNext').disabled = i < 0 || i >= rows.length - 1;
    $('dPos').textContent = i >= 0 ? (i + 1) + ' of ' + rows.length : '';
  };
  const goTo = step => {
    const rows = listRows(), i = rows.indexOf(row), next = rows[i + step];
    if (!next) return;
    // Re-run the same filling-in as when the panel opens, for the other row.
    const ev = new Event('show.bs.modal');
    Object.defineProperty(ev, 'relatedTarget', { value: next.querySelector('.name-link') || next.querySelector('[data-bs-target="#appModal"]') });
    modal.dispatchEvent(ev);
    modal.querySelector('.modal-body')?.scrollTo(0, 0);
    markRow();
  };
  $('dPrev').addEventListener('click', () => goTo(-1));
  $('dNext').addEventListener('click', () => goTo(1));
  modal.addEventListener('shown.bs.modal', markRow);
  modal.addEventListener('hide.bs.modal', () => document.querySelectorAll('tr.row-current').forEach(tr => tr.classList.remove('row-current')));
  modal.addEventListener('keydown', e => {
    if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
    if (e.altKey || e.ctrlKey || e.metaKey || e.target.closest('input, textarea, select, [contenteditable="true"], .dropdown-menu')) return;
    e.preventDefault();
    goTo(e.key === 'ArrowUp' ? -1 : 1);
  });

  $('dEdit').addEventListener('click', () => {
    const editBtn = row && row.querySelector('[data-bs-target="#appModal"]');
    if (!editBtn) return;
    afterClose = () => editBtn.click();
    bootstrap.Modal.getInstance(modal).hide();
  });

  // Open Edit or the CV preview only after this window has fully closed, so two windows never stack.
  modal.addEventListener('hidden.bs.modal', () => {
    // A new CV was uploaded from the Documents section: reload so the list's CV button shows it
    // (not when a preview is about to open; the reload then happens the next time this window closes).
    if (reloadOnClose && !afterClose) { reloadOnClose = false; window.location.reload(); return; }
    const next = afterClose;
    afterClose = null;
    if (next) next();
  });
})();
