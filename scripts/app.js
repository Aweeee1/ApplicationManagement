// ---------- Copy text to the clipboard (used by every Copy button) ----------
// The modern clipboard only works on https:// or localhost. The company server is plain http://10.2.0.167, so there
// the text is copied from a hidden box instead. That box goes inside the open pop-up (if any): a pop-up keeps the
// keyboard focus inside itself, and a box outside it could not be selected, so nothing was copied before.
// Returns true when the text was copied.
window.copyText = async (text, near) => {
  text = String(text ?? '');
  if (navigator.clipboard && window.isSecureContext) {
    try { await navigator.clipboard.writeText(text); return true; } catch (e) { /* fall through to the hidden box */ }
  }
  const host = (near && near.closest && near.closest('.modal, .offcanvas, .dropdown-menu')) || document.body;
  const box = document.createElement('textarea');
  box.value = text;
  box.setAttribute('readonly', '');
  box.setAttribute('aria-hidden', 'true');
  box.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;padding:0;border:0;opacity:0;pointer-events:none';
  host.appendChild(box);
  const back = document.activeElement;
  box.focus({ preventScroll: true });
  box.select();
  box.setSelectionRange(0, text.length);
  let ok = false;
  try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
  box.remove();
  if (back && back.focus) back.focus({ preventScroll: true });
  return ok;
};
// Shown when copying is blocked (old browser or a strict setting): the person can still copy by hand.
window.copyFailed = what => {
  const msg = 'Could not copy ' + (what || 'that') + ' automatically. Select it and press Ctrl+C.';
  if (window.appToast) appToast(msg, 'warning'); else alert(msg);
};

// Display settings, idle sign-out, count-up numbers, and the sign-in / sign-up helpers.
(() => {
  const root = document.documentElement;
  const base = document.body.dataset.base || '';
  const calm = matchMedia('(prefers-reduced-motion: reduce)').matches || root.dataset.motion === '1';
  const save = (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} };

  // ---- Personal display settings (only exist for signed-in users; saved to the account) ----
  const panel = document.getElementById('prefsPanel');
  if (panel) {
    const status = document.getElementById('prefStatus');
    let timer;
    const apply = p => {
      const dark = p.theme === 'dark' || (p.theme === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);
      root.classList.add('theme-fade');
      root.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
      root.style.fontSize = p.size + '%'; root.style.setProperty('--accent', p.accent);
      const sw = panel.querySelector('input[data-pref="accent"]:checked'); if (sw) root.style.setProperty('--on-accent', sw.dataset.on);
      setTimeout(() => root.classList.remove('theme-fade'), 450);
    };
    const read = () => { const o = {}; panel.querySelectorAll('input[data-pref]:checked').forEach(i => o[i.dataset.pref] = i.value); return o; };
    const saveNow = () => {
      const body = new FormData(); body.append('csrf', document.body.dataset.csrf);
      Object.entries(read()).forEach(([k, v]) => body.append(k, v));
      status.textContent = 'Saving…';
      fetch(base + '/api/prefs.php', { method: 'POST', body, credentials: 'same-origin' })
        .then(r => r.json()).then(d => { status.textContent = d.ok ? 'Saved to your account ✓' : 'Could not save.'; })
        .catch(() => { status.textContent = 'Could not save. Check your connection.'; });
    };
    panel.addEventListener('change', e => { if (!e.target.dataset.pref) return; apply(read()); clearTimeout(timer); timer = setTimeout(saveNow, 350); });
    document.getElementById('prefReset').addEventListener('click', () => {
      panel.querySelectorAll('input[data-pref]').forEach(i => { i.checked = i.hasAttribute('data-default'); });
      apply(read()); clearTimeout(timer); saveNow();
    });
  }

  // ---- Numbers count up on the dashboard ----
  document.querySelectorAll('[data-count]').forEach(el => {
    const end = +el.dataset.count;
    if (calm || end < 2) return;
    const t0 = performance.now(), dur = 900;
    const step = now => {
      const p = Math.min(1, (now - t0) / dur);
      el.textContent = Math.round(end * (1 - Math.pow(1 - p, 3)));
      if (p < 1) requestAnimationFrame(step);
    };
    el.textContent = '0';
    requestAnimationFrame(step);
  });

  // ---- Sign in / sign up helpers ----
  document.querySelectorAll('.pw-toggle').forEach(btn => {
    const input = btn.parentElement.querySelector('input');
    btn.addEventListener('click', () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-pressed', show);
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      btn.querySelector('i').className = 'bi bi-eye' + (show ? '-slash' : '');
      btn.querySelector('span').textContent = show ? 'Hide' : 'Show';
      input.focus();
    });
    const note = btn.parentElement.parentElement.querySelector('.caps-note');
    if (note) {
      const caps = e => note.classList.toggle('d-none', !(e.getModifierState && e.getModifierState('CapsLock')));
      input.addEventListener('keyup', caps); input.addEventListener('keydown', caps); input.addEventListener('blur', () => note.classList.add('d-none'));
    }
  });

  const signup = document.querySelector('.js-signup');
  if (signup) {
    const pw = signup.elements.password, cf = signup.elements.confirm;
    const meter = signup.querySelector('.meter'), help = document.getElementById('pwHelp'), match = document.getElementById('matchNote');
    const min = +pw.getAttribute('minlength') || 10, words = ['', 'Too weak', 'Okay', 'Good', 'Strong'];
    const check = () => {
      const v = pw.value, n = v.length;
      let lvl = n === 0 ? 0 : n < min ? 1 : n >= 18 ? 4 : n >= 14 ? 3 : 2;
      if (n && new Set(v).size < 5) lvl = 1;
      meter.dataset.level = lvl; meter.firstElementChild.style.width = (lvl * 25) + '%';
      if (n) help.textContent = n < min ? 'Add ' + (min - n) + ' more character' + (min - n > 1 ? 's' : '') + '.' : words[lvl] + '. This password is long enough.';
      if (cf.value) {
        const ok = cf.value === v;
        match.textContent = ok ? 'The passwords match.' : 'The passwords do not match yet.';
        match.className = 'form-text ' + (ok ? 'ok-note' : 'bad-note');
      } else match.textContent = '';
    };
    pw.addEventListener('input', check); cf.addEventListener('input', check);
    const rules = signup.querySelectorAll('.pw-rules li');
    const upd = () => rules.forEach(li => {
      const ok = li.dataset.rule === 'len' ? pw.value.length >= min : cf.value !== '' && cf.value === pw.value;
      li.classList.toggle('done', ok); li.querySelector('i').className = ok ? 'bi bi-check-circle-fill' : 'bi bi-circle';
    });
    pw.addEventListener('input', upd); cf.addEventListener('input', upd);

    // Contact number: digits only. Anything else is blocked as it is typed and removed when pasted.
    const phone = signup.elements.contact_number;
    if (phone) {
      phone.addEventListener('keypress', e => { if (e.key.length === 1 && !/\d/.test(e.key) && !e.ctrlKey && !e.metaKey) e.preventDefault(); });
      phone.addEventListener('input', () => { const v = phone.value.replace(/\D/g, ''); if (v !== phone.value) phone.value = v; });
    }
    // Middle initial: a single letter, shown in capitals.
    const mi = signup.elements.middle_initial;
    if (mi) mi.addEventListener('input', () => { mi.value = mi.value.replace(/[^\p{L}]/gu, '').slice(0, 1).toUpperCase(); });
  }

  // Friendly checks + a loading state on the sign-in / sign-up buttons
  document.querySelectorAll('form.js-auth').forEach(form => {
    const anchor = i => i.closest('.pw-field') || i;
    const clear = i => { i.classList.remove('is-invalid'); i.removeAttribute('aria-invalid'); const n = anchor(i).nextElementSibling; if (n && n.classList.contains('invalid-note')) n.remove(); };
    form.querySelectorAll('input').forEach(i => i.addEventListener('input', () => clear(i)));
    form.addEventListener('submit', ev => {
      const empty = [...form.querySelectorAll('[required]')].filter(i => !i.value.trim());
      if (empty.length) {
        ev.preventDefault();
        empty.forEach(i => {
          clear(i); i.classList.add('is-invalid'); i.setAttribute('aria-invalid', 'true');
          anchor(i).insertAdjacentHTML('afterend', '<div class="invalid-note bad-note" role="alert">Please fill this in.</div>');
        });
        empty[0].focus();
        const card = form.closest('.card'); card.classList.remove('shake'); void card.offsetWidth; card.classList.add('shake');
        return;
      }
      const btn = form.querySelector('.js-submit');
      if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Please wait…'; }
    });
  });

  // ---- Gentle reveal as sections scroll into view ----
  const reveals = document.querySelectorAll('.reveal');
  if ('IntersectionObserver' in window && !calm) {
    const io = new IntersectionObserver(es => es.forEach(e => { if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); } }), { threshold: .12 });
    reveals.forEach(r => io.observe(r));
  } else reveals.forEach(r => r.classList.add('in'));

  // ---- Idle sign-out (the server enforces the same limit) ----
  if (document.body.dataset.auth) {
    const LIMIT = 15 * 60 * 1000, WARN = LIMIT - 60 * 1000;
    const warn = document.getElementById('idleWarn'), count = document.getElementById('idleCount');
    let last = Date.now(), lastPing = Date.now();
    const ping = () => fetch(base + '/api/ping.php', { credentials: 'same-origin' })
      .then(r => { if (r.status === 401) location.href = base + '/auth/login.php'; }).catch(() => {});
    const activity = () => {
      last = Date.now();
      if (last - lastPing > 20000) { lastPing = last; ping(); }   // keeps the PHP session alive while the person is active
    };
    ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart', 'click'].forEach(ev => addEventListener(ev, activity, { passive: true }));
    document.getElementById('idleStay')?.addEventListener('click', () => { last = lastPing = Date.now(); ping(); warn.classList.add('d-none'); });
    setInterval(() => {
      const idle = Date.now() - last;
      if (idle >= LIMIT) { location.href = base + '/auth/logout.php?idle=1'; return; }
      warn.classList.toggle('d-none', idle < WARN);
      if (idle >= WARN) count.textContent = Math.max(0, Math.ceil((LIMIT - idle) / 1000));
    }, 1000);
  }
})();

// ---------- Messages in the corner (toasts) ----------
// window.appToast('Saved.', 'success' | 'info' | 'warning' | 'danger'). Success and info close by themselves
// after a few seconds (the timer pauses while the pointer or keyboard is on the message); warnings and errors stay.
(() => {
  const stack = document.getElementById('toastStack');
  const ICON = { success: 'check-circle-fill', danger: 'exclamation-octagon-fill', warning: 'exclamation-triangle-fill', info: 'info-circle-fill' };
  const close = t => { t.classList.add('is-leaving'); setTimeout(() => t.remove(), 200); };
  const wire = t => {
    t.querySelector('.btn-close')?.addEventListener('click', () => close(t));
    if (t.dataset.auto !== '1') return;
    let left = Number(t.dataset.ms) || 6000, started = Date.now(), timer = setTimeout(() => close(t), left);
    const pause = () => { clearTimeout(timer); left -= Date.now() - started; };
    const resume = () => { started = Date.now(); timer = setTimeout(() => close(t), Math.max(1500, left)); };
    t.addEventListener('mouseenter', pause); t.addEventListener('mouseleave', resume);
    t.addEventListener('focusin', pause); t.addEventListener('focusout', resume);
  };
  if (stack) stack.querySelectorAll('.app-toast').forEach(wire);
  window.appToast = (text, type = 'info') => {
    if (!stack) { alert(text); return; }
    const t = document.createElement('div');
    t.className = 'app-toast flash-in is-' + type;
    t.setAttribute('role', type === 'danger' || type === 'warning' ? 'alert' : 'status');
    t.dataset.auto = type === 'danger' || type === 'warning' ? '0' : '1';
    t.innerHTML = '<i class="bi bi-' + (ICON[type] || ICON.info) + '" aria-hidden="true"></i><span class="app-toast-text"></span><button type="button" class="btn-close" aria-label="Close message"></button>';
    t.querySelector('.app-toast-text').textContent = text;
    stack.append(t);
    wire(t);
  };
})();

// ---------- Page loading bar ----------
// A thin bar at the top while the next page loads after a filter, search, sort or page link, so a slow
// database never looks like a dead click.
(() => {
  const bar = document.createElement('div');
  bar.className = 'page-loading'; bar.setAttribute('aria-hidden', 'true');
  document.body.append(bar);
  const start = () => document.documentElement.classList.add('is-navigating');
  addEventListener('pageshow', () => document.documentElement.classList.remove('is-navigating'));   // also when coming back with the Back button
  document.addEventListener('submit', ev => {
    const f = ev.target;
    if (f.method && f.method.toLowerCase() === 'get' && !f.target) setTimeout(() => { if (!ev.defaultPrevented) start(); });
  });
  document.addEventListener('click', ev => {
    const a = ev.target.closest('a[href]');
    if (!a || ev.defaultPrevented || ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
    if (a.target || a.hasAttribute('download') || a.dataset.bsToggle) return;
    const url = new URL(a.href, location.href);
    if (url.origin !== location.origin || /\/api\//.test(url.pathname) || (url.pathname === location.pathname && url.search === location.search && url.hash)) return;
    start();
  });
})();

// ---------- Search as you type (Jobs, Users, Audit logs) ----------
// On these pages the list reloads by itself a moment after typing stops, and the search box keeps its focus.
// (Applications has its own faster version in applications-list.js.)
(() => {
  const KEY = 'apptrack.liveSearch';
  document.querySelectorAll('form:not(#filterForm) input[type="search"][name="q"]').forEach(input => {
    const form = input.form;
    if (!form || (form.method || 'get').toLowerCase() !== 'get') return;
    let timer = 0, start = input.value;
    const go = () => {
      if (input.value.trim() === start.trim()) return;
      try { sessionStorage.setItem(KEY, JSON.stringify({ path: location.pathname, pos: input.selectionStart })); } catch (e) {}
      const page = form.elements.page; if (page) page.value = '';
      form.requestSubmit ? form.requestSubmit() : form.submit();
    };
    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(go, 600); });
    input.addEventListener('search', () => { clearTimeout(timer); go(); });
    form.addEventListener('change', ev => { if (ev.target.tagName === 'SELECT') { clearTimeout(timer); form.requestSubmit ? form.requestSubmit() : form.submit(); } });
    // The Filter / Search button is no longer needed (Reset stays).
    form.querySelectorAll('.tb-actions button').forEach(b => { if (b.type === 'submit') b.hidden = true; });
    // Coming back after the reload: put the cursor back where it was.
    try {
      const saved = JSON.parse(sessionStorage.getItem(KEY) || 'null');
      if (saved && saved.path === location.pathname) {
        sessionStorage.removeItem(KEY);
        input.focus();
        const p = Math.min(saved.pos ?? input.value.length, input.value.length);
        input.setSelectionRange(p, p);
      }
    } catch (e) {}
  });
})();

// ---------- Mobile numbers: 11 digits starting with 09 ----------
// Every field marked data-ph-mobile (apply form, Check my application, staff Edit window, sign-up).
// Only digits can be typed, at most 11. A pasted +63 917 123 4567 becomes 09171234567.
// The browser's message for a wrong number says what is wrong in plain words.
(() => {
  const clean = raw => {
    let d = String(raw).replace(/\D/g, '');
    if (d.length === 12 && d.startsWith('639')) d = '0' + d.slice(2);
    else if (d.length === 10 && d.startsWith('9')) d = '0' + d;
    return d.slice(0, 11);
  };
  const check = el => {
    const v = el.value;
    let msg = '';
    if (v !== '') {
      if (!v.startsWith('09')) msg = 'Mobile numbers start with 09, for example 09171234567.';
      else if (v.length < 11) msg = 'Enter all 11 digits (' + v.length + ' so far).';
    }
    el.setCustomValidity(msg);
  };
  document.addEventListener('keypress', e => {
    if (!e.target.matches || !e.target.matches('[data-ph-mobile]')) return;
    if (e.key.length === 1 && !/\d/.test(e.key) && !e.ctrlKey && !e.metaKey) e.preventDefault();
  });
  document.addEventListener('paste', e => {
    const el = e.target;
    if (!el.matches || !el.matches('[data-ph-mobile]')) return;
    e.preventDefault();
    const text = (e.clipboardData || window.clipboardData).getData('text');
    const start = el.selectionStart ?? el.value.length, end = el.selectionEnd ?? el.value.length;
    const pasted = clean(text);
    el.value = clean(pasted.length >= 10 ? pasted : el.value.slice(0, start) + pasted + el.value.slice(end));   // a whole number replaces what was there
    el.dispatchEvent(new Event('input', { bubbles: true }));
  });
  document.addEventListener('input', e => {
    const el = e.target;
    if (!el.matches || !el.matches('[data-ph-mobile]')) return;
    const v = el.value.replace(/\D/g, '').slice(0, 11);
    if (v !== el.value) el.value = v;
    check(el);
  });
  // Values filled in by a script (editing a saved application) are checked too.
  document.querySelectorAll('[data-ph-mobile]').forEach(check);
  document.addEventListener('shown.bs.modal', ev => ev.target.querySelectorAll('[data-ph-mobile]').forEach(el => { if (el.value) el.value = clean(el.value); check(el); }));
  window.phMobileClean = clean;
})();

// ---------- Date fields: a pop-up calendar instead of the browser's mm/dd/yyyy box ----------
// Every <input type="date"> gets a calendar (flatpickr, loaded from the CDN only on pages that have a date field).
// The real field still sends 2026-12-03 to the server; people see and pick "Dec 3, 2026". min and max are kept.
(() => {
  const fields = [...document.querySelectorAll('input[type="date"]:not([data-native-date])')];
  if (!fields.length) return;
  const FP = 'https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/';
  const load = () => new Promise((resolve, reject) => {
    if (window.flatpickr) return resolve();
    if (!document.querySelector('link[href*="flatpickr"]')) {
      const css = document.createElement('link'); css.rel = 'stylesheet'; css.href = FP + 'flatpickr.min.css'; document.head.append(css);
    }
    const js = document.createElement('script'); js.src = FP + 'flatpickr.min.js'; js.onload = resolve; js.onerror = reject; document.head.append(js);
  });
  const day = v => (v || '').slice(0, 10);
  load().then(() => {
    fields.forEach(input => {
      if (input._flatpickr) return;
      const label = input.getAttribute('aria-label') || (input.id && document.querySelector('label[for="' + input.id + '"]')?.textContent.trim()) || 'Date';
      const fp = window.flatpickr(input, {
        dateFormat: 'Y-m-d', altInput: true, altFormat: 'M j, Y', disableMobile: true,
        minDate: input.min || null, maxDate: input.max || null, defaultDate: day(input.value) || null,
        onReady: (_, __, inst) => {
          inst.calendarContainer.classList.add('date-pop');
          inst.altInput.placeholder = input.placeholder || 'Pick a date';
          inst.altInput.setAttribute('aria-label', label + ' (opens a calendar)');
          if (input.id) { inst.altInput.id = input.id + '_view'; const l = document.querySelector('label[for="' + input.id + '"]'); if (l) l.htmlFor = inst.altInput.id; }
        },
        onChange: () => input.dispatchEvent(new Event('change', { bubbles: true })),
      });
      // A form filled in by a script (Edit window) or reset puts its value in the real field: show it in the calendar box too.
      const sync = () => fp.setDate(day(input.value) || null, false);
      input.form?.addEventListener('reset', () => setTimeout(sync));
      input.closest('.modal')?.addEventListener('shown.bs.modal', sync);
    });
  }).catch(() => { /* no internet for the CDN: the browser's own date box keeps working */ });
})();

// ---------- Interview room dropdown ----------
// For an in-person interview the location is picked from a list (INTERVIEW_ROOMS in services/tracking.php).
// "Another location" shows the text box to type a place. Phone and video interviews keep the text box
// (number or link). The text box is what is saved, so the server side did not change.
(() => {
  const OTHER = '__other__';
  const parts = input => {
    const sel = document.querySelector('select.js-room[data-for="' + input.id + '"]');
    const mode = input.form && input.form.elements.interview_mode;
    const label = document.querySelector('label[for="' + input.id + '"], label[for="' + input.id + '_room"]');
    return { sel, mode, label };
  };
  const isRoom = (sel, v) => [...sel.options].some(o => o.value === v && v !== '' && v !== OTHER);
  window.roomSync = input => {
    if (!input) return;
    const { sel, mode, label } = parts(input);
    if (!sel || !mode) return;
    const inPerson = mode.value === 'in_person';
    sel.hidden = !inPerson;
    if (inPerson) {
      const v = input.value.trim();
      if (isRoom(sel, v)) sel.value = v;
      else if (v !== '') sel.value = OTHER;
      else if (sel.value !== OTHER) sel.value = '';
      input.hidden = sel.value !== OTHER;
      input.placeholder = 'Type the place, for example the HR office';
      input.setAttribute('aria-label', 'Interview place');
      if (label) label.htmlFor = sel.id;
    } else {
      if (isRoom(sel, input.value.trim())) input.value = '';   // a room name makes no sense as a phone number or link
      input.hidden = false;
      input.removeAttribute('aria-label');
      if (label) label.htmlFor = input.id;
    }
    input.classList.toggle('mt-2', inPerson && !input.hidden);
  };
  document.addEventListener('change', ev => {
    const sel = ev.target.closest && ev.target.closest('select.js-room');
    if (!sel) return;
    const input = document.getElementById(sel.dataset.for);
    if (!input) return;
    if (sel.value === OTHER) { if (isRoom(sel, input.value)) input.value = ''; input.hidden = false; input.classList.add('mt-2'); input.focus(); }
    else { input.value = sel.value; input.hidden = true; input.classList.remove('mt-2'); }
  });
  document.querySelectorAll('select.js-room').forEach(sel => window.roomSync(document.getElementById(sel.dataset.for)));
})();

// ---------- Clock in the top bar (staff pages) ----------
// Time with seconds and today's date, from this computer's clock, updated every second.
(() => {
  const clock = document.getElementById('navClock');
  if (!clock) return;
  const t = clock.querySelector('.nav-clock-time'), d = clock.querySelector('.nav-clock-date');
  const fTime = new Intl.DateTimeFormat('en-US', { hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
  const fDate = new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
  const fFull = new Intl.DateTimeFormat('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true });
  const tick = () => {
    const now = new Date();
    t.textContent = fTime.format(now);
    d.textContent = fDate.format(now).replace(',', '');   // "Thu 3 Dec 2026"
    clock.dateTime = now.toISOString();
    clock.title = fFull.format(now);
  };
  tick();
  setTimeout(() => { tick(); setInterval(tick, 1000); }, 1000 - (Date.now() % 1000));   // tick on the second
})();

// ---------- Sidebar: collapse to icons (large screens), remembered on this computer ----------
(() => {
  const btn = document.getElementById('sideMiniBtn');
  if (!btn) return;
  const root = document.documentElement;
  const label = btn.querySelector('.side-label');
  const sync = () => {
    const mini = root.classList.contains('side-mini');
    btn.setAttribute('aria-pressed', String(mini));
    btn.title = mini ? 'Expand menu' : 'Collapse menu';
    label.textContent = mini ? 'Expand menu' : 'Collapse menu';
  };
  btn.addEventListener('click', () => {
    root.classList.toggle('side-mini');
    try { localStorage.setItem('apptrack.sideMini', root.classList.contains('side-mini') ? '1' : '0'); } catch (e) {}
    sync();
  });
  sync();
})();


// ---------- Undo after archiving ----------
// The message shown right after archiving has an Undo button; it puts those applications back.
document.addEventListener('click', async ev => {
  const b = ev.target.closest('.js-undo-archive');
  if (!b) return;
  b.disabled = true;
  b.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Restoring…';
  try {
    const res = await fetch(b.dataset.api, { method: 'POST', credentials: 'same-origin',
      body: new URLSearchParams({ csrf: document.body.dataset.csrf, action: 'undo_delete' }) });
    if (res.status === 401) { location.href = (document.body.dataset.base || '') + '/auth/login.php'; return; }
    const data = await res.json().catch(() => ({}));
    if (res.ok && data.ok) { location.reload(); return; }   // the "restored" message shows after the reload
    if (window.appToast) appToast(data.message || 'Could not undo. You can restore it from the Archive.', 'warning');
  } catch (e) {
    if (window.appToast) appToast('Could not reach the server. Check your connection and try again.', 'danger');
  }
  b.closest('.app-toast')?.querySelector('.btn-close')?.click();
});
