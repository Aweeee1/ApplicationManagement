// Recycle Bin page: fills the restore / delete-for-good / empty windows. The forms themselves are sent by crud.js.
(() => {
  document.querySelectorAll('.js-rb-modal').forEach(modal => {
    modal.addEventListener('show.bs.modal', ev => {
      const d = (ev.relatedTarget && ev.relatedTarget.dataset) || {};
      const set = (sel, val) => { const el = modal.querySelector(sel); if (el) el.value = val || ''; };
      set('[name=type]', d.type);
      set('[name=id]', d.id);
      modal.querySelectorAll('.js-name').forEach(n => { n.textContent = d.name || ''; });
      modal.querySelectorAll('.js-kind').forEach(n => { n.textContent = d.kind || ''; });
      modal.querySelectorAll('.js-count').forEach(n => { n.textContent = d.count || ''; });
      const msg = modal.querySelector('.form-msg');
      if (msg) msg.classList.add('d-none');
    });
  });
})();
