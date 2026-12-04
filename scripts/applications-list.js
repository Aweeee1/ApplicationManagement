// Applications list: row selection with bulk actions, rows-per-page, and saved views.
(() => {
  const table = document.querySelector('table.dtable');
  if (!table) return;


  // ---------- selection ----------
  const bar = document.getElementById('bulkBar');
  const all = document.getElementById('selAll');
  const boxes = () => Array.from(table.querySelectorAll('.row-sel'));
  const countEl = document.getElementById('bulkCount');
  const statusSel = document.getElementById('bulkStatus');
  const applyBtn = document.getElementById('bulkApply');
  const delBtn = document.getElementById('bulkDelete');
  const clearBtn = document.getElementById('bulkClear');
  const ownerSel = document.getElementById('bulkOwner');

  // Ticking a box must not open the applicant's details popup (a click on the row does that).
  table.addEventListener('click', ev => { if (ev.target.closest('.sel-cell')) ev.stopPropagation(); });

  const selected = () => boxes().filter(b => b.checked).map(b => b.value);
  const refresh = () => {
    const ids = selected(), n = ids.length, total = boxes().length;
    boxes().forEach(b => b.closest('tr').classList.toggle('row-picked', b.checked));
    if (all) { all.checked = n > 0 && n === total; all.indeterminate = n > 0 && n < total; }
    if (bar) bar.classList.toggle('d-none', n === 0);
    if (countEl) countEl.textContent = n + ' selected';
    if (applyBtn) applyBtn.disabled = !(n > 0 && statusSel && statusSel.value);
    if (ownerSel) ownerSel.disabled = n === 0;
  };
  table.addEventListener('change', ev => {
    if (ev.target === all) boxes().forEach(b => { b.checked = all.checked; });
    if (ev.target === all || ev.target.classList.contains('row-sel')) refresh();
  });
  if (statusSel) statusSel.addEventListener('change', refresh);
  if (clearBtn) clearBtn.addEventListener('click', () => { boxes().forEach(b => { b.checked = false; }); refresh(); });
  document.addEventListener('keydown', ev => { if (ev.key === 'Escape' && selected().length && !document.querySelector('.modal.show')) clearBtn && clearBtn.click(); });
  refresh();

  // ---------- bulk actions (confirm first, then post to the API) ----------
  const modalEl = document.getElementById('bulkModal');
  if (bar && modalEl && window.bootstrap) {
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const title = document.getElementById('bulkModalTitle');
    const text = document.getElementById('bulkModalText');
    const err = document.getElementById('bulkModalErr');
    const go = document.getElementById('bulkConfirm');
    let job = null, goLabel = '';

    const ask = (j, heading, message, label, danger) => {
      job = j;
      title.textContent = heading;
      text.textContent = message;
      err.classList.add('d-none');
      go.textContent = label; goLabel = label;
      go.className = 'btn ' + (danger ? 'btn-danger' : 'btn-primary');
      go.disabled = false;
      modal.show();
    };
    const people = n => n + (n === 1 ? ' application' : ' applications');

    applyBtn.addEventListener('click', () => {
      const ids = selected(), st = statusSel.value;
      if (!ids.length || !st) return;
      ask({ action: 'bulk_status', ids, status: st }, 'Change status',
        'Set ' + people(ids.length) + ' to "' + st + '"? Each change is added to the status history. An open interview is marked completed or cancelled.', 'Change status', false);
    });
    if (ownerSel) ownerSel.addEventListener('change', () => {
      const ids = selected(), v = ownerSel.value;
      if (!ids.length || v === '') return;
      const who = ownerSel.options[ownerSel.selectedIndex].text;
      ask({ action: 'bulk_assign', ids, owner: v }, v === '0' ? 'Remove person in charge' : 'Assign applications',
        v === '0' ? 'Remove the person in charge from ' + people(ids.length) + '?' : 'Assign ' + people(ids.length) + ' to ' + (who === 'Me' ? 'yourself' : who) + '?' + (who === 'Me' ? '' : ' They get a notification.'),
        v === '0' ? 'Remove person in charge' : 'Assign', false);
      ownerSel.value = '';
    });
    if (delBtn) delBtn.addEventListener('click', () => {
      const ids = selected();
      if (!ids.length) return;
      ask({ action: 'bulk_delete', ids }, 'Archive',
        'Archive ' + people(ids.length) + '? They disappear from this list but stay in the database, and can be restored from the Archive at any time.', 'Archive', true);
    });

    go.addEventListener('click', async () => {
      if (!job) return;
      go.disabled = true;
      const body = new URLSearchParams({ csrf: bar.dataset.csrf, action: job.action, ids: job.ids.join(',') });
      if (job.status) body.set('status', job.status);
      if (job.owner !== undefined) body.set('owner', job.owner);
      go.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Working…';
      try {
        const res = await fetch(bar.dataset.api, { method: 'POST', body, credentials: 'same-origin' });
        if (res.status === 401) { location.href = (document.body.dataset.base || '') + '/auth/login.php'; return; }
        let data = {};
        try { data = await res.json(); } catch (e) { /* not JSON */ }
        if (res.ok && data.ok) { location.reload(); return; }   // the flash message shows the result after the reload
        err.textContent = data.message || 'Something went wrong. Please try again.';
      } catch (e) {
        err.textContent = 'Could not reach the server. Check your connection and try again.';
      }
      err.classList.remove('d-none');
      go.disabled = false;
      go.textContent = goLabel;
    });

    // "Assign to me" in a row's menu: no confirmation needed, it only affects you.
    table.addEventListener('click', async ev => {
      const b = ev.target.closest('.js-assign-me');
      if (!b) return;
      b.disabled = true;
      b.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Assigning…';
      const me = bar.dataset.me || '';
      try {
        const res = await fetch(bar.dataset.api, { method: 'POST', credentials: 'same-origin',
          body: new URLSearchParams({ csrf: bar.dataset.csrf, action: 'bulk_assign', ids: b.dataset.id, owner: me }) });
        if (res.status === 401) { location.href = (document.body.dataset.base || '') + '/auth/login.php'; return; }
        const data = await res.json().catch(() => ({}));
        if (res.ok && data.ok) { location.reload(); return; }
        if (window.appToast) appToast(data.message || 'Could not assign it. Please try again.', 'danger');
      } catch (e) {
        if (window.appToast) appToast('Could not reach the server. Check your connection and try again.', 'danger');
      }
      b.disabled = false;
      b.innerHTML = '<i class="bi bi-person-check" aria-hidden="true"></i> Assign to me';
    });
  }

  // ---------- saved views (kept in this browser) ----------
  const KEY = 'apptrack.views.v1';
  const list = document.getElementById('viewsList');
  const empty = document.getElementById('viewsEmpty');
  const nameIn = document.getElementById('viewName');
  const saveBtn = document.getElementById('viewSave');
  if (!list || !nameIn || !saveBtn) return;

  const load = () => { try { const v = JSON.parse(localStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v.filter(x => x && typeof x.name === 'string' && typeof x.qs === 'string') : []; } catch (e) { return []; } };
  const store = v => { try { localStorage.setItem(KEY, JSON.stringify(v)); return true; } catch (e) { return false; } };
  // The page number is left out so a saved view always opens on page 1.
  const currentQs = () => { const p = new URLSearchParams(location.search); p.delete('page'); p.delete('export'); return p.toString(); };

  const render = () => {
    const views = load();
    list.textContent = '';
    if (empty) empty.classList.toggle('d-none', views.length > 0);
    views.forEach((v, i) => {
      const li = document.createElement('li');
      li.className = 'views-item';
      const a = document.createElement('a');
      a.className = 'dropdown-item';
      a.href = location.pathname + (v.qs ? '?' + v.qs : '');
      a.textContent = v.name;
      const x = document.createElement('button');
      x.type = 'button';
      x.className = 'btn btn-sm btn-link text-danger views-del';
      x.setAttribute('aria-label', 'Delete saved view ' + v.name);
      x.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';
      x.addEventListener('click', () => { const cur = load(); cur.splice(i, 1); store(cur); render(); });
      li.append(a, x);
      list.append(li);
    });
  };
  const save = () => {
    const name = nameIn.value.trim();
    if (!name) { nameIn.focus(); return; }
    const views = load().filter(v => v.name.toLowerCase() !== name.toLowerCase());   // same name replaces the old one
    views.unshift({ name: name.slice(0, 40), qs: currentQs() });
    if (!store(views.slice(0, 12))) { nameIn.setCustomValidity('Could not save in this browser.'); nameIn.reportValidity(); return; }
    nameIn.value = '';
    render();
  };
  saveBtn.addEventListener('click', save);
  nameIn.addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); save(); } });   // Enter must not submit the filter form
  nameIn.addEventListener('input', () => nameIn.setCustomValidity(''));
  render();

  // ---------- live search and filters ----------
  // Results update while typing (after a short pause) and as soon as a filter changes, without pressing Search.
  // The new list is fetched and swapped in, so the search box keeps its focus and what is being typed.
  const form = document.getElementById('filterForm');
  let tbody = table.tBodies[0];
  if (form && tbody && window.fetch && window.DOMParser) {
    const q = form.elements.q;
    let timer = 0, ctrl = null, lastUrl = '';
    const swap = (doc, sel) => { const a = document.querySelector(sel), b = doc.querySelector(sel); if (a && b) a.replaceWith(b); else if (a) a.replaceChildren(); };
    const urlFor = () => {
      const p = new URLSearchParams();
      new FormData(form).forEach((v, k) => { if (String(v).trim() !== '') p.append(k, String(v).trim()); });
      if (p.get('per') === '25') p.delete('per');
      const x = p.toString();
      return location.pathname + (x ? '?' + x : '');
    };
    // Fetches a list address and swaps the results in. how: 'replace' (filters), 'push' (page links, so Back works)
    // or 'none' (Back/Forward, the address is already right).
    const load = async (url, how, toTop) => {
      lastUrl = url;
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      document.documentElement.classList.add('is-navigating');
      const busyT = setTimeout(() => table.setAttribute('aria-busy', 'true'), 150);   // placeholders only if it takes a moment
      try {
        const res = await fetch(url, { credentials: 'same-origin', signal: ctrl.signal, headers: { 'X-Requested-With': 'fetch' } });
        if (res.redirected && /login\.php/.test(res.url)) { location.href = res.url; return; }
        const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
        const newBody = doc.querySelector('table.dtable tbody');
        if (!newBody) { location.href = url; return; }   // something unexpected came back: just load the page normally
        newBody.classList.add('no-anim');   // rows appear in place, without the fade-in
        tbody.replaceWith(newBody);
        ['#pagerWrap', '#resultCount', '.hero-actions', 'nav.chips', '.quick-views', '.af-more'].forEach(sel => swap(doc, sel));
        const oldPills = form.querySelector('.af-pills'), newPills = doc.querySelector('.af-pills');
        if (oldPills) oldPills.remove();
        if (newPills) form.append(newPills);
        if (how === 'push') history.pushState({ list: true }, '', url);
        else if (how === 'replace') history.replaceState({ list: true }, '', url);
        boxes().forEach(b => { b.checked = false; });
        refresh();
        tbody = newBody;
        if (toTop && table.getBoundingClientRect().top < 0) table.scrollIntoView({ block: 'start' });
      } catch (e) {
        if (e.name !== 'AbortError') location.href = url;
      } finally {
        document.documentElement.classList.remove('is-navigating');
        clearTimeout(busyT);
        table.removeAttribute('aria-busy');
      }
    };
    const run = () => { const url = urlFor(); if (url !== lastUrl) load(url, 'replace'); };

    // Page links (Previous / Next / Go) swap the list too, instead of reloading the whole screen.
    document.addEventListener('click', ev => {
      const a = ev.target.closest('#pagerWrap a[href]');
      if (!a || a.classList.contains('disabled') || ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
      ev.preventDefault();
      load(new URL(a.href, location.href).pathname + new URL(a.href, location.href).search, 'push', true);
    });
    document.addEventListener('submit', ev => {
      const f = ev.target.closest('#pagerWrap form');
      if (!f) return;
      ev.preventDefault();
      const p = new URLSearchParams(new FormData(f));
      load(location.pathname + '?' + p.toString(), 'push', true);
    });
    addEventListener('popstate', () => load(location.pathname + location.search, 'none'));

    // ---------- Change status straight from the list (the menu on each status badge) ----------
    // Moves that need more details (an interview date) open the Edit window with that status chosen.
    document.addEventListener('click', async ev => {
      const b = ev.target.closest('.js-quick-status');
      if (!b || !bar) return;
      const tr = b.closest('tr');
      if (b.dataset.edit) {
        const edit = tr && tr.querySelector('[data-bs-target="#appModal"][data-json]');
        const appModal = document.getElementById('appModal');
        if (!edit || !appModal) return;
        appModal.addEventListener('shown.bs.modal', () => {
          const sel = appModal.querySelector('select[name="status"]');
          if (sel) { sel.value = b.dataset.to; sel.dispatchEvent(new Event('change', { bubbles: true })); }
        }, { once: true });
        edit.click();
        return;
      }
      const name = tr ? (tr.querySelector('.name-link')?.textContent || '').trim() : '';
      b.disabled = true;
      try {
        const res = await fetch(bar.dataset.api, { method: 'POST', credentials: 'same-origin',
          body: new URLSearchParams({ csrf: bar.dataset.csrf, action: 'bulk_status', ids: b.dataset.id, status: b.dataset.to, status_note: 'Changed from the applications list', quiet: '1' }) });
        if (res.status === 401) { location.href = (document.body.dataset.base || '') + '/auth/login.php'; return; }
        const data = await res.json().catch(() => ({}));
        if (res.ok && data.ok) {
          await load(location.pathname + location.search, 'none');   // the row shows its new status
          if (window.appToast) appToast(data.count ? (name ? name + ' is now ' : 'Now ') + b.dataset.to + '.' + (data.extra ? ' ' + data.extra : '') : (data.message || 'Nothing was changed.'), data.count ? (data.warn ? 'warning' : 'success') : 'warning');
          return;
        }
        if (window.appToast) appToast(data.message || 'Could not change the status. Please try again.', 'danger');
      } catch (e) {
        if (window.appToast) appToast('Could not reach the server. Check your connection and try again.', 'danger');
      }
      b.disabled = false;
    });
    lastUrl = urlFor();
    q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 400); });
    q.addEventListener('search', () => { clearTimeout(timer); run(); });   // the little x in the search box
    form.addEventListener('change', ev => { if (ev.target !== q && ev.target.name) { clearTimeout(timer); run(); } });
    form.addEventListener('submit', ev => { ev.preventDefault(); clearTimeout(timer); run(); });   // Enter still works
    // The buttons are not needed any more when this works (they stay for browsers without JavaScript).
    form.querySelectorAll('.af-go, .af-more-actions').forEach(el => { el.hidden = true; });
  }
})();

