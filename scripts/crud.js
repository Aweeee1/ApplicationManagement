
// Generic CRUD wiring: fills modals, submits forms to the api/ endpoints with fetch, shows errors.
(() => {
  const base = document.body.dataset.base || '';

  // Move modals to the body so they appear above the backdrop.
  document.querySelectorAll('.modal').forEach(m => {
    if (m.parentElement !== document.body) {
      document.body.appendChild(m);
    }
  });

  const show = (box, text, type) => {
    if (!box) { if (window.appToast) window.appToast(text, type); return; }

    box.textContent = text;

    if (type === 'success') {
      box.insertAdjacentHTML(
        'afterbegin',
        '<i class="bi bi-check-circle-fill check-pop me-2" aria-hidden="true"></i>'
      );
    }

    box.className = 'alert form-msg mb-0 flash-in alert-' + type;
    box.setAttribute('role', 'alert');

    if (type === 'danger') {
      const c = box.closest('.modal-content, .card');

      if (c) {
        c.classList.remove('shake');
        void c.offsetWidth;
        c.classList.add('shake');
      }
    }
  };

  // Create/edit modals.
  document.querySelectorAll('.modal[data-crud="form"]').forEach(modal => {
    const form = modal.querySelector('form');

    modal.addEventListener('show.bs.modal', ev => {
      form.reset();

      // Drop options added for a previous record (see below).
      form.querySelectorAll('option[data-temp]').forEach(o => o.remove());

      const msg = modal.querySelector('.form-msg');
      if (msg) msg.classList.add('d-none');

      const raw = ev.relatedTarget && ev.relatedTarget.dataset.json;
      const mode = raw ? 'edit' : 'new';

      form.elements.action.value = raw ? 'update' : 'create';

      if (raw) {
        const d = JSON.parse(raw);

        Object.keys(d).forEach(k => {
          if (k !== 'action' && form.elements[k] && d[k] !== null) {
            const el = form.elements[k];

            el.value = d[k];

            // A value that is not in the list (for example a role that has since been closed) is added so it is kept.
            if (el.tagName === 'SELECT' && d[k] !== '' && el.value !== String(d[k])) {
              const o = new Option(d[k], d[k]);

              o.dataset.temp = '1';
              el.add(o);
              el.value = d[k];
            }
          }
        });
      }

      modal.querySelector('.modal-title').textContent =
        modal.querySelector('.modal-title').dataset[mode];

      const pw = form.elements.password;
      if (pw) pw.required = !raw;

      const hint = modal.querySelector('.js-pw-hint');
      if (hint) hint.textContent = hint.dataset[mode];
    });
  });

  // Delete modals.
  document.querySelectorAll('.modal[data-crud="delete"]').forEach(modal => {
    modal.addEventListener('show.bs.modal', ev => {
      modal.querySelector('[name=id]').value =
        ev.relatedTarget.dataset.id;

      modal.querySelector('.js-name').textContent =
        ev.relatedTarget.dataset.name;

      modal.querySelector('.form-msg').classList.add('d-none');
    });
  });

  // Submit forms using the API.
  document.addEventListener('submit', async ev => {
    const form = ev.target.closest('form[data-api]');

    if (!form) return;

    ev.preventDefault();

    const btn = form.querySelector('button[type=submit]');
    const box = form.querySelector('.form-msg');
    const label = btn ? btn.innerHTML : '';

    let leaving = false;

    if (btn) {
      btn.disabled = true;
      // Says what is happening: data-busy on the button, or a word that fits the action.
      const act = form.elements.action ? form.elements.action.value : '';
      const busyText = btn.dataset.busy || (act === 'delete' ? 'Moving…' : act === 'create' || act === 'update' ? 'Saving…' : form.dataset.reload === '0' ? 'Sending…' : 'Please wait…');
      btn.setAttribute('aria-busy', 'true');
      btn.innerHTML =
        '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>' + busyText;
    }

    try {
      const res = await fetch(form.dataset.api, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin'
      });

      if (res.status === 401 && document.body.dataset.auth) {
        location.href = base + '/auth/login.php';
        return;
      }

      // Read the reply as text first. If the server printed a PHP warning before its answer, the answer is still
      // found (it always starts with {"ok"), and the extra text is shown in the console so it can be fixed.
      const raw = await res.text();
      let data;
      try { data = JSON.parse(raw); }
      catch (e) {
        // Take just the JSON object that starts at {"ok" (text may come before or after it).
        const at = raw.indexOf('{"ok"');
        data = null;
        if (at >= 0) {
          let depth = 0, inStr = false, esc = false, end = -1;
          for (let i = at; i < raw.length; i++) {
            const c = raw[i];
            if (inStr) { if (esc) esc = false; else if (c === '\\') esc = true; else if (c === '"') inStr = false; continue; }
            if (c === '"') inStr = true; else if (c === '{') depth++; else if (c === '}' && --depth === 0) { end = i + 1; break; }
          }
          try { if (end > 0) data = JSON.parse(raw.slice(at, end)); } catch (e2) { data = null; }
        }
        console.error('Form reply from ' + form.dataset.api + ' (HTTP ' + res.status + ') was not plain JSON. Start of the reply:\n' + raw.slice(0, 1500));
        if (!data || at < 0) data = { ok: false, message: 'The server had a problem (error ' + res.status + '). Please try again in a moment.' };
      }

      if (data.ok) {

        if (form.dataset.reload === '0') {

          // Show success message.
          show(box, data.message, 'success');

          // Dispatch the success event BEFORE resetting the form.
          // The Careers page can prevent the reset to preserve the key.
          const successEvent = new CustomEvent('form:ok', {
            detail: data,
            cancelable: true
          });

          form.dispatchEvent(successEvent);

          // Reset only if the event handler did not cancel it.
          if (!successEvent.defaultPrevented) {
            form.reset();
          }

        } else {

          leaving = true;
          location.reload();

        }

      } else {

        show(
          box,
          data.message || 'Something went wrong.',
          'danger'
        );

      }

    } catch (e) {

      console.error('Form submission error:', e);

      show(
        box,
        'Could not reach the server. Check your connection and try again.',
        'danger'
      );

    } finally {

      if (btn && !leaving) {
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
        btn.innerHTML = label;
      }

    }
  });

  // Dashboard deep links.
  const p = new URLSearchParams(location.search);

  // Remove ?open= and ?new= from the address once used. Otherwise the page reload that follows a save
  // would read them again and pop the same window back open.
  const forgetDeepLink = () => {
    p.delete('open');
    p.delete('new');
    const q = p.toString();
    history.replaceState(null, '', location.pathname + (q ? '?' + q : '') + location.hash);
  };

  if (p.get('open')) {

    const row = document.getElementById('row-' + p.get('open'));

    if (row) {
      row.classList.add('flash-row');
      row.scrollIntoView({ block: 'center' });
      row.querySelector('[data-json]').click();
    }

    forgetDeepLink();

  } else if (
    p.get('new') &&
    document.getElementById('addBtn')
  ) {

    document.getElementById('addBtn').click();

    forgetDeepLink();

  }

  // Public page: preselect the position.
  document.querySelectorAll('.js-pick-role').forEach(a => {
    a.addEventListener('click', () => {
      const sel = document.getElementById('publicPosition');

      if (sel) {
        sel.value = a.dataset.position;
      }
    });
  });

})();
