// User guide: search box filters the sections, and the contents list marks the section being read.
(() => {
  const input = document.getElementById('gdSearch');
  const secs = [...document.querySelectorAll('.gd-sec')];
  const links = [...document.querySelectorAll('.gd-toc a[data-gd]')];
  const none = document.getElementById('gdNone');
  if (!input || !secs.length) return;
  const text = new Map(secs.map(s => [s, s.textContent.toLowerCase()]));
  input.addEventListener('input', () => {
    const words = input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
    let shown = 0;
    secs.forEach(s => {
      const ok = words.every(w => text.get(s).includes(w));
      s.hidden = !ok; if (ok) shown++;
      const l = links.find(a => a.dataset.gd === s.id); if (l) l.parentElement.hidden = !ok;
    });
    none.hidden = shown > 0;
  });
  // Highlight the section in view.
  if ('IntersectionObserver' in window) {
    const io = new IntersectionObserver(entries => {
      entries.forEach(en => {
        if (!en.isIntersecting) return;
        links.forEach(a => { const on = a.dataset.gd === en.target.id; a.classList.toggle('on', on); if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current'); });
      });
    }, { rootMargin: '-20% 0px -70% 0px' });
    secs.forEach(s => io.observe(s));
  }
})();
