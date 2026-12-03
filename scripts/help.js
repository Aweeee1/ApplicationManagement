// "Check my application" pop-up: step 1 checks the secret key; step 2 shows where the application is and,
// while the key is still valid, lets the applicant change their details.
// (These forms use data-endpoint, not data-api, so the generic crud.js handler leaves them alone.)
(() => {
  const modal = document.getElementById('helpModal');
  if (!modal) return;
  const keyForm = document.getElementById('keyForm'), editForm = document.getElementById('editForm');
  const keyInput = keyForm.elements.secret_key, keyMsg = keyForm.querySelector('.form-msg'), editMsg = editForm.querySelector('.form-msg');

  const wd = editForm.querySelector('.js-withdraw'), wdConfirm = wd.querySelector('.js-withdraw-confirm'), wdOpen = wd.querySelector('.js-withdraw-open');
  const wdMsg = editForm.querySelector('.js-withdraw-msg'), wdReason = document.getElementById('he-withdraw-reason');
  let checkedKey = '';   // the key that was checked, kept for withdrawing (the edit form clears its copy when read-only)
  const say = (box, text, type) => {
    box.textContent = text;
    if (type === 'success') box.insertAdjacentHTML('afterbegin', '<i class="bi bi-check-circle-fill check-pop me-2" aria-hidden="true"></i>');
    box.className = 'alert form-msg mt-3 mb-0 flash-in alert-' + type; box.setAttribute('role', 'alert');
    if (type === 'danger') { const c = box.closest('.modal-content'); c.classList.remove('shake'); void c.offsetWidth; c.classList.add('shake'); }
  };
  const clear = box => { box.className = 'alert form-msg d-none mt-3 mb-0'; box.textContent = ''; };
  const busy = (form, on, label) => {
    const b = form.querySelector('button[type=submit]');
    if (on) { b.dataset.label = b.innerHTML; b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>' + label; }
    else { b.disabled = false; if (b.dataset.label) b.innerHTML = b.dataset.label; }
  };
  const post = async form => {
    let res;
    try {
      res = await fetch(form.dataset.endpoint, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
    } catch (e) {   // the browser could not get any reply at all (server down, wrong address, connection dropped)
      console.error('Request help: network error for', form.dataset.endpoint, e);
      return { ok: false, message: 'Could not reach the server. Check your connection and try again.' };
    }
    try { return await res.json(); } catch (e) {   // the server replied, but not with JSON (usually a PHP or database error)
      console.error('Request help: HTTP ' + res.status + ' from ' + form.dataset.endpoint + ' was not JSON');
      return { ok: false, message: 'The server had a problem (error ' + res.status + '). Please try again in a moment.' };
    }
  };

  // CV picker for the edit form
  const cv = document.getElementById('he-cv'), drop = editForm.querySelector('.file-drop'), err = editForm.querySelector('.file-error');
  const text = drop.querySelector('strong'), hint = drop.querySelector('small'), icon = drop.querySelector('i');
  const idle = [text.textContent, hint.textContent], max = +cv.dataset.max * 1048576, okName = n => /\.(pdf|docx?)$/i.test(n);
  const refreshCv = () => {
    let f = cv.files[0]; err.hidden = true;
    if (f && (!okName(f.name) || f.size > max)) {
      err.textContent = !okName(f.name) ? 'Please choose a PDF or Word file (.pdf, .doc or .docx).' : 'That file is too big. Please choose one under ' + cv.dataset.max + ' MB.';
      err.hidden = false; cv.value = ''; f = null;
    }
    drop.classList.toggle('has-file', !!f);
    icon.className = f ? 'bi bi-check-circle-fill' : 'bi bi-cloud-arrow-up';
    text.textContent = f ? f.name : idle[0];
    hint.textContent = f ? (f.size >= 104858 ? (f.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(f.size / 1024)) + ' KB') + ' · select to change it' : idle[1];
  };
  cv.addEventListener('change', refreshCv);
  ['dragenter', 'dragover'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('drag'); }));
  ['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('drag'); }));
  drop.addEventListener('drop', e => { if (e.dataTransfer.files.length) { cv.files = e.dataTransfer.files; refreshCv(); } });
  const showCv = name => { const p = editForm.querySelector('.js-cv-current'); p.hidden = !name; p.querySelector('strong').textContent = name || ''; };

  // Status steps: Received, Reviewed, Interview, Decision
  const ICONS = { done: 'bi-check-lg', current: 'bi-arrow-right-short', upcoming: '', skipped: 'bi-dash' };
  const STATE_WORDS = { done: 'Done', current: 'Now', upcoming: 'Next', skipped: 'Not needed' };
  const renderTrack = p => {
    const list = editForm.querySelector('.js-track-steps'), sum = editForm.querySelector('.js-track-summary');
    list.replaceChildren(); sum.textContent = p ? p.summary : '';
    (p ? p.steps : []).forEach(st => {
      const li = document.createElement('li'); li.className = 'ap-step is-' + st.state;
      if (st.state === 'current') li.setAttribute('aria-current', 'step');
      const dot = document.createElement('span'); dot.className = 'ap-dot'; dot.setAttribute('aria-hidden', 'true');
      if (ICONS[st.state]) dot.innerHTML = '<i class="bi ' + ICONS[st.state] + '"></i>';
      const body = document.createElement('div'); body.className = 'ap-step-body';
      const top = document.createElement('div'); top.className = 'ap-step-top';
      const t = document.createElement('strong'); t.textContent = st.title;
      const sr = document.createElement('span'); sr.className = 'visually-hidden'; sr.textContent = ' (' + STATE_WORDS[st.state] + ')';
      t.append(sr); top.append(t);
      if (st.date) { const d = document.createElement('span'); d.className = 'ap-step-date'; d.textContent = st.date; top.append(d); }
      body.append(top);
      if (st.text) { const x = document.createElement('p'); x.textContent = st.text; body.append(x); }
      li.append(dot, body); list.append(li);
    });
  };

  // Closed application (Rejected or Withdrawn): show the closed note instead of the "key expired" one.
  const showClosed = text => {
    const closed = editForm.querySelector('.js-closed');
    closed.hidden = !text;
    if (text) { closed.querySelector('.js-closed-text').textContent = text; editForm.querySelector('.js-readonly').hidden = true; }
  };

  // Fresh start every time the pop-up opens
  modal.addEventListener('show.bs.modal', () => {
    keyForm.reset(); editForm.reset(); refreshCv(); clear(keyMsg); clear(editMsg);
    editForm.elements.secret_key.value = ''; editForm.hidden = true; keyForm.hidden = false;
    checkedKey = ''; wd.hidden = true; wdConfirm.hidden = true; wdOpen.hidden = false; wdOpen.setAttribute('aria-expanded', 'false'); wdReason.value = '';
    wdMsg.className = 'alert d-none mt-3 mb-0 js-withdraw-msg'; wdMsg.textContent = '';
  });
  modal.addEventListener('shown.bs.modal', () => { if (!keyForm.hidden) keyInput.focus(); });
  keyInput.addEventListener('input', () => { keyInput.value = keyInput.value.toUpperCase(); });

  // Step 1: check the key
  keyForm.addEventListener('submit', async ev => {
    ev.preventDefault();
    if (!keyInput.value.trim()) { say(keyMsg, 'Please enter your secret key.', 'danger'); keyInput.focus(); return; }
    busy(keyForm, true, 'Checking…'); clear(keyMsg);
    try {
      const data = await post(keyForm);
      if (!data.ok) { say(keyMsg, data.message || 'That key did not work.', 'danger'); return; }
      renderTrack(data.progress);
      const a = data.application, f = editForm.elements, canEdit = data.can_edit !== false;
      editForm.querySelector('.js-position').textContent = a.position ? 'Applied for ' + a.position : '';
      editForm.querySelector('.js-edit-head').hidden = !canEdit;
      editForm.querySelector('.js-edit-fields').hidden = !canEdit;
      editForm.querySelector('.js-readonly').hidden = canEdit;
      editForm.querySelector('.js-save').hidden = !canEdit;
      editForm.querySelector('.js-expired-on').textContent = canEdit ? '' : data.expires;
      showClosed(data.closed ? (data.withdrawn ? 'You withdrew this application, so its details can no longer be changed.' : 'This application is closed, so its details can no longer be changed.') : '');
      checkedKey = keyInput.value.trim();
      wd.hidden = !data.can_withdraw;
      editForm.querySelector('.js-withdraw-role').textContent = a.position || 'this role';
      if (!canEdit) { f.secret_key.value = ''; keyForm.hidden = true; editForm.hidden = false; document.getElementById('helpEditTitle').focus(); return; }
      f.secret_key.value = keyInput.value.trim();
      f.last_name.value = a.last_name || ''; f.first_name.value = a.first_name || ''; f.middle_initial.value = a.middle_initial || '';
      f.email.value = a.email; f.phone.value = window.phMobileClean ? window.phMobileClean(a.phone || '') : (a.phone || '').replace(/\D/g, ''); f.phone.dispatchEvent(new Event('input', { bubbles: true })); f.notes.value = a.notes || '';   // older numbers (+63..., with spaces or dashes) are shown as 09XXXXXXXXX
      if (![...f.position.options].some(o => o.value === a.position)) f.position.add(new Option(a.position, a.position));   // a role that is no longer listed
      f.position.value = a.position;
      showCv(a.cv_name); editForm.querySelector('.js-expires').textContent = data.expires;
      keyForm.hidden = true; editForm.hidden = false;
      document.getElementById('helpEditTitle').focus();
    } catch (e) {   // only a bug in this page's own code can land here (network problems are handled in post())
      console.error('Request help (key step):', e);
      say(keyMsg, 'Something went wrong on this page. Please refresh and try again.', 'danger');
    } finally { busy(keyForm, false); }
  });

  // Step 2: save the changes
  editForm.addEventListener('submit', async ev => {
    ev.preventDefault();
    if (editForm.querySelector('.js-save').hidden) return;   // read-only (expired key)
    if (!editForm.reportValidity()) return;
    busy(editForm, true, 'Saving…'); clear(editMsg);
    try {
      const data = await post(editForm);
      if (data.ok) {
        say(editMsg, data.message, data.changed ? 'success' : 'info');
        if (data.changed) { if (data.cv_name) showCv(data.cv_name); cv.value = ''; refreshCv(); cv.dispatchEvent(new Event('change')); }
      } else say(editMsg, data.message || 'Something went wrong.', 'danger');
      editMsg.scrollIntoView({ block: 'nearest' });
    } catch (e) {
      console.error('Request help (save step):', e);
      say(editMsg, 'Something went wrong on this page. Please refresh and try again.', 'danger');
    } finally { busy(editForm, false); }
  });

  // Withdraw: first click opens the confirmation, "Yes, withdraw" sends it.
  const wdToggle = open => {
    wdConfirm.hidden = !open; wdOpen.hidden = open; wdOpen.setAttribute('aria-expanded', String(open));
    (open ? wdReason : wdOpen).focus();
  };
  wdOpen.addEventListener('click', () => wdToggle(true));
  wd.querySelector('.js-withdraw-no').addEventListener('click', () => wdToggle(false));
  const wdYes = wd.querySelector('.js-withdraw-yes');
  wdYes.addEventListener('click', async () => {
    if (!checkedKey) return;
    const label = wdYes.innerHTML;
    wdYes.disabled = true; wdYes.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Withdrawing…';
    const body = new FormData();
    body.append('csrf', editForm.elements.csrf.value); body.append('secret_key', checkedKey); body.append('reason', wdReason.value);
    let data;
    try {
      const res = await fetch(wd.dataset.endpoint, { method: 'POST', body, credentials: 'same-origin' });
      try { data = await res.json(); } catch (e) { data = { ok: false, message: 'The server had a problem (error ' + res.status + '). Please try again in a moment.' }; }
    } catch (e) {
      console.error('Withdraw: network error', e);
      data = { ok: false, message: 'Could not reach the server. Check your connection and try again.' };
    }
    wdYes.disabled = false; wdYes.innerHTML = label;
    say(wdMsg, data.message || (data.ok ? 'Your application has been withdrawn.' : 'Something went wrong.'), data.ok ? 'success' : 'danger');
    if (!data.ok) return;
    // Now closed: show the new steps, and nothing that can be changed any more.
    if (data.progress) renderTrack(data.progress);
    wd.hidden = true;
    ['.js-edit-head', '.js-edit-fields', '.js-save'].forEach(sel => { editForm.querySelector(sel).hidden = true; });
    editForm.elements.secret_key.value = '';
    showClosed('You withdrew this application, so its details can no longer be changed.');
    wdMsg.scrollIntoView({ block: 'nearest' });
  });
})();