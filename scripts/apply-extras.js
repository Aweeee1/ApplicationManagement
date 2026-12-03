// Extras for the two applicant forms (Apply, and Change my application):
//   1. Phone number accepts digits only; the middle initial is a single capital letter.
//   2. Preview of the CV / resume the person picked, so they can check it is the right file before sending.
//      PDFs show in the browser's own viewer, .docx files are drawn on the page with docx-preview (the same
//      library the staff preview uses, loaded from the CDN only when first needed), and old .doc files cannot
//      be shown by a browser, so the file name and size are shown instead.
(() => {
  // ---------- 1. Digits-only phone, single-letter middle initial ----------
  document.querySelectorAll('#applyModal form, #helpModal form, #appModal form').forEach(form => {
    const phone = form.elements.phone;
    if (phone) {
      phone.addEventListener('keypress', e => {
        if (e.key && e.key.length === 1 && !/\d/.test(e.key) && !e.ctrlKey && !e.metaKey) e.preventDefault();
      });
      phone.addEventListener('input', () => {
        const v = phone.value.replace(/\D/g, '');
        if (v !== phone.value) phone.value = v;
      });
    }
    const mi = form.elements.middle_initial;
    if (mi) mi.addEventListener('input', () => {
      mi.value = mi.value.replace(/[^\p{L}]/gu, '').slice(0, 1).toUpperCase();
    });
  });

  // ---------- 2. CV preview ----------
  const LIBS = [
    'https://cdn.jsdelivr.net/npm/jszip@3.10.1/dist/jszip.min.js',
    'https://cdn.jsdelivr.net/npm/docx-preview@0.3.3/dist/docx-preview.min.js'
  ];
  let libs;   // one shared promise, so the scripts are fetched at most once
  const loadLibs = () => libs || (libs = LIBS.reduce((p, src) => p.then(() => new Promise((ok, no) => {
    const s = document.createElement('script');
    s.src = src; s.onload = ok; s.onerror = () => no(new Error('Could not load ' + src));
    document.head.appendChild(s);
  })), Promise.resolve()));

  const size = n => n >= 104858 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';

  const attach = input => {
    const anchor = input.closest('.col-12') && input.closest('.col-12').querySelector('.file-error');
    if (!anchor) return;

    const panel = document.createElement('div');
    panel.className = 'file-preview';
    panel.hidden = true;
    panel.innerHTML =
      '<div class="file-preview-bar">' +
        '<div class="file-preview-heading"><i class="bi bi-eye" aria-hidden="true"></i>' +
          '<span><strong>Is this the right file?</strong> <small class="js-fp-name"></small></span></div>' +
        '<div class="file-preview-actions">' +
          '<a class="btn btn-sm btn-outline-secondary js-fp-open d-none" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open in new tab</a>' +
          '<button type="button" class="btn btn-sm btn-outline-secondary js-fp-change"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Choose a different file</button>' +
        '</div>' +
      '</div>' +
      '<div class="file-preview-body">' +
        '<div class="cv-state js-fp-state d-none" role="status"></div>' +
        '<iframe class="cv-frame d-none" title="Preview of the file you chose"></iframe>' +
        '<div class="cv-doc d-none"></div>' +
      '</div>';
    anchor.insertAdjacentElement('afterend', panel);

    const nameEl = panel.querySelector('.js-fp-name'), openEl = panel.querySelector('.js-fp-open');
    const stateEl = panel.querySelector('.js-fp-state'), frame = panel.querySelector('iframe'), doc = panel.querySelector('.cv-doc');

    let token = 0, url = null, lastFile = null;   // token lets a slow load be ignored if the file changed meanwhile

    const clearView = () => {
      token++;
      frame.classList.add('d-none'); frame.removeAttribute('src'); frame.onload = null;
      doc.classList.add('d-none'); doc.innerHTML = '';
      stateEl.classList.add('d-none'); stateEl.innerHTML = '';
      openEl.classList.add('d-none'); openEl.removeAttribute('href');
      if (url) { URL.revokeObjectURL(url); url = null; }
    };
    const say = (html) => { stateEl.innerHTML = html; stateEl.classList.remove('d-none'); };
    const note = text => { const s = document.createElement('span'); s.textContent = text; return s.outerHTML; };

    const render = async () => {
      const f = input.files && input.files[0];
      clearView();
      if (!f) { panel.hidden = true; lastFile = null; return; }

      const fresh = f !== lastFile;
      lastFile = f;
      panel.hidden = false;
      nameEl.textContent = f.name + ' · ' + size(f.size);
      const my = token, ext = f.name.split('.').pop().toLowerCase();

      if (ext === 'pdf') {
        url = URL.createObjectURL(new Blob([f], { type: 'application/pdf' }));
        say('<div class="spinner-border" aria-hidden="true"></div>' + note('Preparing preview…'));
        frame.onload = () => { if (my === token) stateEl.classList.add('d-none'); };
        frame.src = url + '#view=FitH';
        frame.classList.remove('d-none');
        openEl.href = url; openEl.classList.remove('d-none');   // some phones cannot show a PDF inside a page
      } else if (ext === 'docx') {
        say('<div class="spinner-border" aria-hidden="true"></div>' + note('Preparing preview…'));
        try {
          await loadLibs();
          if (my !== token) return;
          doc.classList.remove('d-none');
          await window.docx.renderAsync(f, doc, null, { inWrapper: true, ignoreWidth: false, ignoreHeight: true, breakPages: true });
          if (my === token) stateEl.classList.add('d-none');
        } catch (err) {
          console.error('File preview error:', err);
          if (my === token) { doc.classList.add('d-none'); doc.innerHTML = ''; say('<i class="bi bi-file-earmark-word" aria-hidden="true"></i>' + note('We could not draw a preview of this document, but your file is selected and will be sent as it is.')); }
        }
      } else {
        say('<i class="bi bi-file-earmark-word" aria-hidden="true"></i>' + note('Older Word files (.doc) cannot be previewed in the browser. Check the file name above. It is selected and will be sent as it is.'));
      }
      if (fresh && my === token) panel.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };

    panel.querySelector('.js-fp-change').addEventListener('click', () => input.click());

    input.addEventListener('change', render);
    // Dropping a file onto the box sets the file without a "change" event, so watch for the drop too.
    const drop = input.closest('.col-12').querySelector('.file-drop');
    if (drop) drop.addEventListener('drop', () => setTimeout(render, 0));
    // The form is reset every time its window opens; the reset event fires just before the file is cleared.
    if (input.form) input.form.addEventListener('reset', () => setTimeout(render, 0));
    // Let go of the preview when the window closes.
    const modal = input.closest('.modal');
    if (modal) modal.addEventListener('hidden.bs.modal', () => { clearView(); panel.hidden = true; lastFile = null; });
  };

  ['pub-cv', 'he-cv', 'app-cv'].forEach(id => { const el = document.getElementById(id); if (el) attach(el); });
})();
