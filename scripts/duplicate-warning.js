// Staff New/Edit application window: warns (without blocking) when another application for the same position
// already uses the same email address or phone number.
(() => {
  const modal = document.getElementById('appModal');
  const box = document.getElementById('dupWarn');
  if (!modal || !box) return;
  const form = modal.querySelector('form');
  const f = n => form.elements[n];
  let timer = null, seq = 0;

  const hide = () => { box.classList.add('d-none'); box.textContent = ''; };
  const show = matches => {
    box.textContent = '';
    const alert = document.createElement('div');
    alert.className = 'alert alert-warning mb-0';
    const head = document.createElement('div');
    head.className = 'fw-semibold mb-1';
    const ico = document.createElement('i');
    ico.className = 'bi bi-people-fill me-2';
    ico.setAttribute('aria-hidden', 'true');
    head.append(ico, 'Possible duplicate. You can still save this application.');
    const ul = document.createElement('ul');
    ul.className = 'mb-0 ps-3';
    matches.forEach(m => {
      const li = document.createElement('li');
      const who = document.createElement('strong');
      who.textContent = m.name;
      li.append(who, ' (' + m.status + ', added ' + m.added + ' by ' + m.source + ') has the same ' + m.match + ' for this position.');
      ul.append(li);
    });
    alert.append(head, ul);
    box.append(alert);
    box.classList.remove('d-none');
  };

  const check = async () => {
    const mine = ++seq;
    const email = (f('email').value || '').trim(), phone = (f('phone').value || '').trim(), position = f('position').value || '';
    if (!position || (!email && phone.replace(/\D/g, '').length < 7)) { hide(); return; }
    const q = new URLSearchParams({ email, phone, position, exclude_id: f('id').value || '0' });
    try {
      const res = await fetch(box.dataset.api + '?' + q, { credentials: 'same-origin' });
      const data = await res.json();
      if (mine !== seq) return;   // a newer check is already running
      if (data.ok && data.matches && data.matches.length) show(data.matches); else hide();
    } catch (e) { if (mine === seq) hide(); }   // a failed check must never get in the way of saving
  };
  const later = () => { clearTimeout(timer); timer = setTimeout(check, 450); };

  ['email', 'phone', 'position'].forEach(n => { const el = f(n); if (el) { el.addEventListener('input', later); el.addEventListener('change', later); } });
  modal.addEventListener('show.bs.modal', () => { seq++; clearTimeout(timer); hide(); });
  modal.addEventListener('shown.bs.modal', check);   // the form is filled by now when editing
})();
