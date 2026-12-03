// Careers page: search, department filter, role details, mobile detail view and the apply pop-up.
(() => {
  const root = document.querySelector('.careers');
  if (!root) return;

  const cards = [...root.querySelectorAll('.job-card')];
  const details = [...root.querySelectorAll('.job-detail')];
  const chips = [...root.querySelectorAll('.chip')];

  const search = document.getElementById('jobSearch');
  const none = document.getElementById('noJobs');
  const showing = document.getElementById('showing');
  const panel = root.querySelector('.job-panel');

  const mobile = matchMedia('(max-width: 991.98px)');

  let dept = 'All';
  let current = cards[0] && cards[0].dataset.job;

  const select = (id, open) => {
    current = id;

    cards.forEach(c => {
      const on = c.dataset.job === id;

      c.classList.toggle('active', on);

      if (on) {
        c.setAttribute('aria-current', 'true');
      } else {
        c.removeAttribute('aria-current');
      }
    });

    details.forEach(d => {
      const on = d.id === 'detail-' + id;

      if (on && d.hidden) {
        d.classList.remove('swap');
        void d.offsetWidth;
        d.classList.add('swap');
      }

      d.hidden = !on;
    });

    if (open && mobile.matches) {
      panel.classList.add('open');
      document.documentElement.style.overflow = 'hidden';
      panel.scrollTop = 0;
      panel.focus();
    }
  };

  const close = () => {
    panel.classList.remove('open');
    document.documentElement.style.overflow = '';

    const c = root.querySelector('.job-card.active');

    if (c) c.focus();
  };

  cards.forEach(c => {
    c.addEventListener('click', ev => {
      ev.preventDefault();
      select(c.dataset.job, true);
    });
  });

  root.querySelector('.panel-back').addEventListener('click', close);

  addEventListener('keydown', ev => {
    if (ev.key === 'Escape' && panel.classList.contains('open')) {
      close();
    }
  });

  const filter = () => {
    const q = search.value.trim().toLowerCase();

    let shown = 0;
    let first = null;

    cards.forEach(c => {
      const ok =
        (dept === 'All' || c.dataset.dept === dept) &&
        (!q || c.dataset.search.includes(q));

      c.parentElement.hidden = !ok;

      if (ok) {
        shown++;
        if (!first) first = c.dataset.job;
      }
    });

    none.hidden = shown > 0;
    panel.hidden = shown === 0;

    showing.textContent =
      shown === cards.length
        ? ''
        : shown + ' of ' + cards.length + ' roles shown';

    const cur = cards.find(c => c.dataset.job === current);

    if (first && (!cur || cur.parentElement.hidden)) {
      select(first, false);
    }
  };

  chips.forEach(ch => {
    ch.addEventListener('click', () => {
      dept = ch.dataset.dept;

      chips.forEach(x => {
        const on = x === ch;

        x.classList.toggle('active', on);
        x.setAttribute('aria-pressed', on);
      });

      filter();
    });
  });

  search.addEventListener('input', filter);

  // Open the role named in the link (also when the address changes, e.g. from "Other roles you might like").
  const openFromHash = open => {
    const id = decodeURIComponent(location.hash).replace('#job-', '');
    if (!id || !cards.some(c => c.dataset.job === id)) return false;
    const card = cards.find(c => c.dataset.job === id);
    if (card && card.closest('li').hidden) {   // hidden by the current search or department: show everything again
      search.value = ''; const all = chips.find(ch => ch.dataset.dept === 'All'); if (all) all.click(); else filter();
    }
    select(id, open);
    return true;
  };
  openFromHash(false);

  root.addEventListener('click', ev => {
    const a = ev.target.closest('.js-goto-role');
    if (!a) return;
    ev.preventDefault();
    history.replaceState(null, '', '#job-' + a.dataset.job);
    openFromHash(true);
    const card = cards.find(c => c.dataset.job === a.dataset.job);
    if (!mobile.matches) {
      panel.scrollTop = 0;
      const d = document.getElementById('detail-' + a.dataset.job);
      if (d) { d.setAttribute('tabindex', '-1'); d.focus({ preventScroll: true }); }
      if (card) card.scrollIntoView({ block: 'nearest' });
      panel.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    }
  });

  // Share button: uses the phone's or computer's own share sheet where there is one.
  if (navigator.share) {
    root.querySelectorAll('.js-native-share').forEach(b => {
      b.hidden = false;
      b.addEventListener('click', () => navigator.share({ title: b.dataset.title, url: b.dataset.url }).catch(() => {}));
    });
  }

  // Application modal.
  const modal = document.getElementById('applyModal');

  const keyPanel = modal.querySelector('.key-panel');
  const applyForm = modal.querySelector('form');
  const keyBox = document.getElementById('secretKey');

  const keySavedBox = document.getElementById('keySaved');
  const keyDoneBtn = document.getElementById('keyDone');
  const copyBtn = document.getElementById('keyCopy');

  const revealBtn = document.getElementById('keyReveal');
  const keyHint = document.getElementById('keyHint');

  let keyData = null;
  let revealed = false;

  // Hidden state: one asterisk per character, in the same ABCD-EFGH-JKLM-NPQR layout.
  const maskKey = key => key.replace(/[^-]/g, '*');

  // Show either the asterisks (default) or the real key. While hidden, the real key
  // lives only in keyData and is never written into the page.
  const renderKey = async () => {
    if (!keyData) return;

    const data = keyData;

    keyBox.classList.toggle('is-hashed', !revealed);

    revealBtn.setAttribute('aria-pressed', String(revealed));
    revealBtn.firstElementChild.className = revealed ? 'bi bi-eye-slash' : 'bi bi-eye';
    revealBtn.lastElementChild.textContent = revealed ? 'Hide key' : 'Reveal key';

    keyBox.setAttribute('aria-label', revealed ? 'Your secret key' : 'Your secret key is hidden');

    keyHint.hidden = revealed;

    if (revealed) {
      keyBox.textContent = data.secret_key;
      return;
    }

    keyBox.textContent = maskKey(data.secret_key);
  };

  revealBtn.addEventListener('click', () => {
    revealed = !revealed;
    renderKey();
  });

  const showKey = on => {
    keyPanel.hidden = !on;

    [...applyForm.children].forEach(c => {
      if (c !== keyPanel && !c.matches('input, .d-none')) {
        c.hidden = on;
      }
    });

    if (!on) {
      keyData = null;
      revealed = false;
      keyBox.textContent = '';
      keyBox.classList.add('is-hashed');
      keyHint.hidden = false;
      revealBtn.setAttribute('aria-pressed', 'false');
      revealBtn.firstElementChild.className = 'bi bi-eye';
      revealBtn.lastElementChild.textContent = 'Reveal key';
      keySavedBox.checked = false;
      keyDoneBtn.disabled = true;
      copyBtn.lastElementChild.textContent = 'Copy key';
    }
  };

  // Prepare the application form whenever the modal opens.
  modal.addEventListener('show.bs.modal', ev => {
    const t = (ev.relatedTarget && ev.relatedTarget.dataset.title) || '';

    applyForm.reset();

    applyForm.elements.position.value = t;

    modal.querySelector('.js-job-title').textContent = t;

    const m = modal.querySelector('.form-msg');

    m.className = 'alert form-msg d-none mb-0';
    m.textContent = '';

    showKey(false);
  });

  // Display the generated secret key.
  applyForm.addEventListener('form:ok', ev => {
    const d = ev.detail;

    if (!d.secret_key) return;

    // CRITICAL: prevent crud.js from resetting the form.
    ev.preventDefault();

    keyData = d;
    revealed = false;

    renderKey();   // starts hidden: shows asterisks, not the key

    keyPanel.querySelector('.js-key-role').textContent =
      d.position || '';

    keyPanel.querySelector('.js-key-expires').textContent =
      d.expires || '';

    showKey(true);

    keyPanel.querySelector('.modal-title').scrollIntoView({
      block: 'nearest'
    });

    revealBtn.focus();
  });

  // The three parts of the form get a tick once their required fields are filled in correctly.
  const secs = [...applyForm.querySelectorAll('.ap-sec')];
  const markSections = () => {
    secs.forEach(sec => {
      const fields = [];
      for (let el = sec.nextElementSibling; el && !el.classList.contains('ap-sec'); el = el.nextElementSibling)
        fields.push(...el.querySelectorAll('input:not([type=hidden]), select, textarea'));
      const req = fields.filter(f => f.required);
      const ok = req.length ? req.every(f => f.checkValidity()) : fields.some(f => f.value.trim() !== '');
      sec.classList.toggle('is-done', ok);
    });
  };
  applyForm.addEventListener('input', markSections);
  applyForm.addEventListener('change', markSections);
  applyForm.addEventListener('reset', () => setTimeout(markSections));

  // Applicant confirmation.
  keySavedBox.addEventListener('change', () => {
    keyDoneBtn.disabled = !keySavedBox.checked;
  });

  // Copy secret key.
  copyBtn.addEventListener('click', async () => {
    if (!keyData) return;

    try {
      await navigator.clipboard.writeText(keyData.secret_key);
    } catch (e) {
      // Fallback: copy from a temporary field so the real key is copied even
      // while it is hidden on screen.
      const t = document.createElement('textarea');

      t.value = keyData.secret_key;
      t.setAttribute('readonly', '');
      t.style.cssText = 'position:fixed;opacity:0;top:0;left:0';

      document.body.appendChild(t);
      t.select();

      document.execCommand('copy');

      t.remove();
    }

    copyBtn.lastElementChild.textContent = 'Copied!';
  });

  // Download secret key.
  document.getElementById('keyDownload').addEventListener('click', () => {
    if (!keyData) return;

    const text =
      'La Rose Noire - application secret key\r\n\r\n' +
      'Secret key: ' + keyData.secret_key + '\r\n' +
      'Role: ' + keyData.position + '\r\n' +
      'Valid until: ' + keyData.expires + '\r\n\r\n' +
      'Keep this safe. Use it with the Check my application button on the careers page to see your progress.\r\n' +
      'Until the date above, it also lets you change your details.\r\n';

    const a = document.createElement('a');

    a.href = URL.createObjectURL(
      new Blob([text], { type: 'text/plain' })
    );

    a.download = 'la-rose-noire-secret-key.txt';

    document.body.appendChild(a);

    a.click();
    a.remove();

    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  });

  // Copy a link that opens this role directly.
  root.addEventListener('click', async ev => {
    const b = ev.target.closest('.js-copy-role-link');

    if (!b) return;

    const link = location.origin + location.pathname + '#job-' + b.dataset.slug;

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

    const label = b.querySelector('span');
    const idle = label.textContent;

    label.textContent = 'Link copied';

    setTimeout(() => { label.textContent = idle; }, 1800);
  });

  // CV / resume picker.
  const cv = document.getElementById('pub-cv');

  if (cv) {
    const drop = modal.querySelector('.file-drop');

    const text = drop.querySelector('strong');
    const hint = drop.querySelector('small');
    const icon = drop.querySelector('i');
    const err = modal.querySelector('.file-error');

    const idle = [text.textContent, hint.textContent];

    const max = +cv.dataset.max * 1048576;

    const okName = n => /\.(pdf|docx?)$/i.test(n);

    const refresh = () => {
      let f = cv.files[0];

      err.hidden = true;

      if (f && (!okName(f.name) || f.size > max)) {
        err.textContent = !okName(f.name)
          ? 'Please choose a PDF or Word file (.pdf, .doc or .docx).'
          : 'That file is too big. Please choose one under ' + cv.dataset.max + ' MB.';

        err.hidden = false;

        cv.value = '';
        f = null;
      }

      drop.classList.toggle('has-file', !!f);

      icon.className = f
        ? 'bi bi-check-circle-fill'
        : 'bi bi-cloud-arrow-up';

      text.textContent = f ? f.name : idle[0];

      hint.textContent = f
        ? (
            f.size >= 104858
              ? (f.size / 1048576).toFixed(1) + ' MB'
              : Math.max(1, Math.round(f.size / 1024)) + ' KB'
          ) + ' · select to change it'
        : idle[1];
    };

    cv.addEventListener('change', refresh);

    applyForm.addEventListener('reset', () => setTimeout(refresh));

    ['dragenter', 'dragover'].forEach(t => {
      drop.addEventListener(t, e => {
        e.preventDefault();
        drop.classList.add('drag');
      });
    });

    ['dragleave', 'drop'].forEach(t => {
      drop.addEventListener(t, e => {
        e.preventDefault();
        drop.classList.remove('drag');
      });
    });

    drop.addEventListener('drop', e => {
      if (e.dataTransfer.files.length) {
        cv.files = e.dataTransfer.files;
        refresh();
      }
    });
  }

})();