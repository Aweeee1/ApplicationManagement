// Interview calendar: filters submit on change, and selecting an interview opens its details pop-up.
// "Add to my calendar" saves a standard .ics file that Outlook, Google Calendar and phones can open.
(() => {
  const filters = document.querySelector('.cal-filters');
  if (filters) filters.addEventListener('change', () => filters.submit());

  const modalEl = document.getElementById('calModal');
  if (!modalEl) return;
  const $ = id => document.getElementById(id);
  const STATUS = {
    scheduled: ['Scheduled', 'calendar-event'],
    completed: ['Completed', 'check-circle'],
    cancelled: ['Cancelled', 'x-circle'],
    no_show: ['Did not attend', 'person-x']
  };
  const WHERE = { 'In person': 'Location', 'Phone call': 'Phone number', 'Video call': 'Meeting link' };
  let current = null;

  const setText = (id, text) => { $(id).textContent = text || 'Not set'; $(id).classList.toggle('cal-m-empty', !text); };

  const open = ev => {
    current = ev;
    $('calTitle').textContent = ev.name;
    $('calRole').textContent = ev.role || '';
    const [label, icon] = STATUS[ev.status] || ['', 'calendar-event'];
    const st = $('calStatus');
    st.className = 'cal-m-status s-' + ev.status;
    st.replaceChildren();
    const i = document.createElement('i'); i.className = 'bi bi-' + icon; i.setAttribute('aria-hidden', 'true');
    st.append(i, document.createTextNode(' ' + label));
    setText('calWhen', ev.when);
    setText('calTime', ev.time + ' (' + ev.minutes + ' minutes)');
    setText('calMode', ev.mode);
    $('calWhereLabel').textContent = WHERE[ev.mode] || 'Location';
    const where = $('calWhere');
    where.replaceChildren();
    if (/^https?:\/\//i.test(ev.where)) {
      const a = document.createElement('a'); a.href = ev.where; a.target = '_blank'; a.rel = 'noopener'; a.textContent = ev.where;
      where.append(a); where.classList.remove('cal-m-empty');
    } else setText('calWhere', ev.where);
    setText('calWho2', ev.who);
    const contact = $('calContact');
    contact.replaceChildren();
    [['mailto:', ev.email], ['tel:', ev.phone]].forEach(([scheme, v]) => {
      if (!v) return;
      const a = document.createElement('a'); a.href = scheme + v.replace(scheme === 'tel:' ? /[^\d+]/g : /^$/, ''); a.textContent = v;
      if (contact.childNodes.length) contact.append(document.createElement('br'));
      contact.append(a);
    });
    if (!contact.childNodes.length) setText('calContact', '');
    else contact.classList.remove('cal-m-empty');
    $('calOpen').href = ev.url;
    $('calIcs').hidden = ev.status === 'cancelled';
    // Only a scheduled interview can be moved; the Reschedule window reads these values (scripts/reschedule.js).
    const rs = $('calResched');
    rs.hidden = ev.status !== 'scheduled';
    rs.dataset.reschedule = JSON.stringify({ app: ev.app, name: ev.name, role: ev.role, at: ev.at, duration: ev.minutes, mode: ev.mode_key, where: ev.where, who_id: ev.who_id, who_name: ev.who, when: ev.when_short });
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  };

  document.addEventListener('click', e => {
    if (e.target.closest('[data-reschedule]')) return;   // handled by scripts/reschedule.js
    const b = e.target.closest('[data-ev]');
    if (!b) return;
    try { open(JSON.parse(b.dataset.ev)); } catch (err) { console.error('Could not read this interview', err); }
  });

  // .ics: local times are written as "floating" times, so the interview shows at the same clock time it was booked for.
  const icsDate = s => s.replace(/[-:]/g, '').slice(0, 15);
  const esc = s => String(s || '').replace(/\\/g, '\\\\').replace(/;/g, '\\;').replace(/,/g, '\\,').replace(/\r?\n/g, '\\n');
  $('calIcs').addEventListener('click', () => {
    if (!current) return;
    const ev = current;
    const now = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
    const lines = [
      'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//La Rose Noire//Applications//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
      'BEGIN:VEVENT',
      'UID:interview-' + ev.id + '@larosenoire-applications',
      'DTSTAMP:' + now,
      'DTSTART:' + icsDate(ev.start),
      'DTEND:' + icsDate(ev.end),
      'SUMMARY:' + esc('Interview: ' + ev.name + (ev.role ? ' (' + ev.role + ')' : '')),
      'LOCATION:' + esc(ev.where || ev.mode),
      'DESCRIPTION:' + esc([ev.mode, ev.who ? 'Interviewer: ' + ev.who : '', ev.email ? 'Applicant email: ' + ev.email : '', ev.phone ? 'Applicant phone: ' + ev.phone : '', 'Application: ' + location.origin + ev.url].filter(Boolean).join('\n')),
      'END:VEVENT', 'END:VCALENDAR'
    ];
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([lines.join('\r\n') + '\r\n'], { type: 'text/calendar' }));
    a.download = 'interview-' + ev.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') + '.ics';
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  });
})();
