// Bell dropdown in the navbar: mark notifications as read without leaving the page.
(() => {
  const root = document.querySelector('.bell');
  if (!root) return;
  const base = document.body.dataset.base || '', csrf = document.body.dataset.csrf || '';
  const api = base + '/api/notifications.php';
  const btn = root.querySelector('.bell-btn'), badge = root.querySelector('.bell-badge'), icon = btn.querySelector('i');
  const readAll = root.querySelector('.bell-readall');

  const post = (data, keepalive = false) => {
    const fd = new FormData();
    fd.append('csrf', csrf);
    Object.entries(data).forEach(([k, v]) => fd.append(k, v));
    return fetch(api, { method: 'POST', body: fd, credentials: 'same-origin', keepalive })
      .then(r => r.json()).catch(() => ({ ok: false }));
  };

  // Redraw the badge, the bell icon and the "mark all" link from what is currently unread.
  const refresh = () => {
    const n = root.querySelectorAll('.bell-item.unread').length;
    badge.textContent = n > 99 ? '99+' : n;
    badge.hidden = n === 0;
    readAll.hidden = n === 0;
    icon.className = 'bi bi-bell' + (n ? '-fill' : '');
    btn.setAttribute('aria-label', 'Notifications' + (n ? ', ' + n + ' unread' : ''));
  };
  const setRead = item => { item.classList.remove('unread'); item.querySelector('.bell-mark').hidden = true; };

  // The check button on one notification
  root.addEventListener('click', async ev => {
    const mark = ev.target.closest('.bell-mark');
    if (!mark) return;
    ev.preventDefault(); ev.stopPropagation();
    const item = mark.closest('.bell-item');
    setRead(item); refresh();
    const res = await post({ do: 'read_one', id: item.dataset.id });
    if (!res.ok) { item.classList.add('unread'); mark.hidden = false; refresh(); }   // could not save: put it back
  });

  // Opening a notification marks it read as the page changes
  root.addEventListener('click', ev => {
    const link = ev.target.closest('.bell-link');
    const item = link && link.closest('.bell-item');
    if (item && item.classList.contains('unread')) post({ do: 'read_one', id: item.dataset.id }, true);
  });

  // "Mark all as read"
  readAll.addEventListener('click', async () => {
    const items = [...root.querySelectorAll('.bell-item.unread')];
    items.forEach(setRead); refresh();
    const res = await post({ do: 'read_all' });
    if (!res.ok) { items.forEach(i => { i.classList.add('unread'); i.querySelector('.bell-mark').hidden = false; }); refresh(); }
  });

  // Tabs: All / Unread / In charge / Interviews / Updates. Day headings hide when nothing under them is shown.
  const tabs = [...root.querySelectorAll('.bell-tab')];
  const none = root.querySelector('.bell-none');
  let filter = 'all';
  const applyFilter = () => {
    const items = [...root.querySelectorAll('.bell-item')];
    let shown = 0;
    items.forEach(it => {
      const ok = filter === 'all' || (filter === 'unread' ? it.classList.contains('unread') : it.dataset.group === filter);
      it.hidden = !ok; if (ok) shown++;
    });
    root.querySelectorAll('.bell-day').forEach(d => {
      let n = d.nextElementSibling, any = false;
      while (n && !n.classList.contains('bell-day')) { if (n.classList.contains('bell-item') && !n.hidden) { any = true; break; } n = n.nextElementSibling; }
      d.hidden = !any;
    });
    if (none) none.hidden = !(items.length && shown === 0);
  };
  tabs.forEach(t => t.addEventListener('click', ev => {
    ev.stopPropagation();
    filter = t.dataset.filter;
    tabs.forEach(x => { x.classList.toggle('on', x === t); x.setAttribute('aria-pressed', String(x === t)); });
    applyFilter();
  }));
  // Marking read while on "Unread" takes the item away from that view.
  root.addEventListener('click', ev => { if (filter === 'unread' && (ev.target.closest('.bell-mark') || ev.target.closest('.bell-readall'))) setTimeout(applyFilter, 0); });
})();
