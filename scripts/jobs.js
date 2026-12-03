// Jobs page: the open / close confirmation window and the "copy link" buttons.
(() => {
  // Open / close confirmation.
  const modal = document.getElementById('jobStatusModal');

  if (modal) {
    const words = {
      open: {
        title: 'Open this role',
        text: 'will appear on the careers page and start taking applications.',
        btn: 'Open role',
        cls: 'btn btn-primary js-btn'
      },
      closed: {
        title: 'Close this role',
        text: 'will be taken off the careers page. Applications it already has are kept.',
        btn: 'Close role',
        cls: 'btn btn-danger js-btn'
      }
    };

    modal.addEventListener('show.bs.modal', ev => {
      const t = ev.relatedTarget;

      if (!t) return;

      const w = words[t.dataset.status] || words.open;
      const f = modal.querySelector('form');

      f.elements.id.value = t.dataset.id;
      f.elements.status.value = t.dataset.status;

      modal.querySelector('.js-title').textContent = w.title;
      modal.querySelector('.js-name').textContent = t.dataset.name;
      modal.querySelector('.js-text').textContent = w.text;

      const btn = modal.querySelector('.js-btn');

      btn.textContent = w.btn;
      btn.className = w.cls;

      modal.querySelector('.form-msg').classList.add('d-none');
    });
  }

  // Dropdowns with an "Other" choice: show a text box under the dropdown only when "Other" is picked.
  const syncOther = sel => {
    const box = document.getElementById(sel.dataset.other);

    if (!box) return;

    const on = sel.value === '__other__';

    box.hidden = !on;
    box.required = on;

    if (!on) box.value = '';
    if (on) box.focus();
  };

  document.addEventListener('change', ev => {
    if (ev.target.matches('select.js-other')) syncOther(ev.target);
  });

  // The role form: hide every "Other" box when the window opens (after crud.js has filled the form).
  const roleModal = document.getElementById('jobModal');

  if (roleModal) {
    roleModal.addEventListener('show.bs.modal', () => {
      roleModal.querySelectorAll('select.js-other').forEach(sel => {
        const box = document.getElementById(sel.dataset.other);

        if (box) {
          box.hidden = true;
          box.required = false;
          box.value = '';
        }
      });
    });
  }

  // Calendar for the closing date: the button (or the field itself) opens it; the X clears it.
  const openCalendar = input => {
    if (input._flatpickr) { input._flatpickr.open(); return; }   // the pop-up calendar from scripts/app.js
    try {
      if (input.showPicker) input.showPicker();
      else input.focus();
    } catch (e) {
      input.focus();
    }
  };

  document.addEventListener('click', ev => {
    const pick = ev.target.closest('[data-pick-date]');
    const clear = ev.target.closest('[data-clear-date]');

    if (pick) {
      openCalendar(document.getElementById(pick.dataset.pickDate));
    } else if (clear) {
      const box = document.getElementById(clear.dataset.clearDate);
      if (box._flatpickr) box._flatpickr.clear(); else box.value = '';
    } else if (ev.target.matches('input[type="date"]')) {
      openCalendar(ev.target);
    }
  });

  // Copy the link to a role.
  document.addEventListener('click', async ev => {
    const b = ev.target.closest('[data-copy-link]');

    if (!b) return;

    const link = new URL(b.dataset.copyLink, location.href).href;

    try {
      await navigator.clipboard.writeText(link);
    } catch (e) {
      const t = document.createElement('textarea');

      t.value = link;
      t.setAttribute('readonly', '');
      t.style.cssText = 'position:fixed;opacity:0;top:0;left:0';

      document.body.appendChild(t);
      t.select();
      document.execCommand('copy');
      t.remove();
    }

    const icon = b.querySelector('i');
    const old = icon.className;

    icon.className = 'bi bi-check-lg';
    b.setAttribute('title', 'Link copied');

    setTimeout(() => {
      icon.className = old;
      b.setAttribute('title', 'Copy link to this role');
    }, 1800);
  });
})();
