// "Email" button in the applicant details window: pick a ready-made template (interview invitation,
// acceptance, rejection), review and edit it, then open it in your email app or copy it.
(() => {
  const detail = document.getElementById('detailModal');
  const modalEl = document.getElementById('emailModal');
  const btn = document.getElementById('dEmail');
  if (!detail || !modalEl || !btn || !window.bootstrap) return;

  const api = modalEl.dataset.api, csrf = modalEl.dataset.csrf;
  const $ = id => document.getElementById(id);
  const sel = $('emTemplate'), to = $('emTo'), subject = $('emSubject'), body = $('emBody'), warn = $('emWarn'), err = $('emErr');
  const openBtn = $('emOpen'), copyBtn = $('emCopy');
  const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
  let app = null, token = 0;

  // Remember which applicant the details window is showing.
  detail.addEventListener('show.bs.modal', ev => {
    const tr = ev.relatedTarget && ev.relatedTarget.closest('tr');
    const b = tr && tr.querySelector('[data-json]');
    app = null;
    if (!b) return;
    try { const d = JSON.parse(b.dataset.json); app = { id: d.id, email: d.email, status: d.status }; } catch (e) { /* ignore */ }
  });

  const say = (el, text) => { el.textContent = text || ''; el.classList.toggle('d-none', !text); };
  const busy = on => { openBtn.disabled = copyBtn.disabled = on; };

  const load = async () => {
    const mine = ++token;
    say(err, ''); say(warn, ''); busy(true);
    try {
      const res = await fetch(api + '?' + new URLSearchParams({ id: app.id, code: sel.value }), { credentials: 'same-origin' });
      const data = await res.json();
      if (mine !== token) return;
      if (!res.ok || !data.ok) { say(err, data.message || 'Could not load that template.'); return; }
      to.value = data.to || '';
      subject.value = data.subject;
      body.value = data.body;
      if (data.missing) say(warn, 'Some details are still shown as [to be confirmed]. Edit the message to fill them in, or close this window and use Edit to set the interview date and time first.');
      busy(false);
    } catch (e) {
      if (mine === token) say(err, 'Could not reach the server. Check your connection and try again.');
    }
  };

  const log = via => {
    if (!app) return;
    fetch(api, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ csrf, id: app.id, code: sel.value, via }) }).catch(() => {});
  };

  // The details window closes first, then the email window opens (two windows cannot be open at once).
  btn.addEventListener('click', () => {
    if (!app) return;
    const pick = { 'Scheduled for Interview': 'interview_invite', Accepted: 'application_accepted', Rejected: 'application_rejected' }[app.status];
    if (pick && sel.querySelector('option[value="' + pick + '"]')) sel.value = pick;
    to.value = app.email || '';
    subject.value = body.value = '';
    const go = () => { modal.show(); load(); };
    const dm = bootstrap.Modal.getInstance(detail);
    if (dm) { detail.addEventListener('hidden.bs.modal', go, { once: true }); dm.hide(); } else go();
  });
  sel.addEventListener('change', load);

  openBtn.addEventListener('click', () => {
    say(err, '');
    const href = 'mailto:' + encodeURIComponent(to.value) + '?subject=' + encodeURIComponent(subject.value) + '&body=' + encodeURIComponent(body.value.replace(/\r?\n/g, '\r\n'));
    if (href.length > 1900) { say(err, 'This message is too long for an email link. Use Copy and paste it into a new email instead.'); return; }
    log('email app');
    window.location.href = href;
  });

  copyBtn.addEventListener('click', async () => {
    say(err, '');
    const text = 'To: ' + to.value + '\nSubject: ' + subject.value + '\n\n' + body.value;
    try {
      if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(text);
      else { const ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.append(ta); ta.select(); const ok = document.execCommand('copy'); ta.remove(); if (!ok) throw new Error('copy'); }
      log('copy');
      const label = copyBtn.lastChild; const old = label.textContent;
      label.textContent = ' Copied';
      setTimeout(() => { label.textContent = old; }, 1800);
    } catch (e) { say(err, 'Could not copy. Select the text in the box and copy it yourself.'); }
  });
})();
