// Profile picture: choose or drop a photo, preview it, then save or remove it.
(function () {
  var card = document.getElementById('avatarCard');
  if (!card) return;
  var csrf = document.body.dataset.csrf || '';
  var api = card.dataset.api;
  var maxMb = parseInt(card.dataset.max, 10) || 2;
  var input = document.getElementById('avatarFile');
  var drop = document.getElementById('avatarDrop');
  var preview = document.getElementById('avatarPreview');
  var save = document.getElementById('avatarSave');
  var cancel = document.getElementById('avatarCancel');
  var msg = document.getElementById('avatarMsg');
  var rmBtn = document.getElementById('rmConfirm');
  var rmMsg = document.getElementById('rmMsg');
  var original = preview.innerHTML;
  var okTypes = ['image/jpeg', 'image/png', 'image/webp'];
  var chosen = null, blobUrl = null;

  function say(text, bad) { msg.textContent = text || ''; msg.className = 'avatar-msg' + (bad ? ' bad' : ''); }

  function reset() {
    if (blobUrl) URL.revokeObjectURL(blobUrl);
    blobUrl = null; chosen = null; input.value = '';
    preview.innerHTML = original;
    save.hidden = true; cancel.hidden = true;
    say('');
  }

  function pick(file) {
    if (!file) return;
    if (okTypes.indexOf(file.type) < 0) { say('Please choose a JPG, PNG or WebP picture.', true); return; }
    if (file.size > maxMb * 1024 * 1024) { say('That picture is too big. Please choose one under ' + maxMb + ' MB.', true); return; }
    if (blobUrl) URL.revokeObjectURL(blobUrl);
    blobUrl = URL.createObjectURL(file);
    chosen = file;
    preview.innerHTML = '<img class="avatar" style="--av:168px" alt="" width="168" height="168" src="' + blobUrl + '">';
    save.hidden = false; cancel.hidden = false;
    say('Looks good? Press Save photo.');
  }

  function send(data, button, onFail) {
    button.disabled = true;
    fetch(api, { method: 'POST', body: data, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Something went wrong. Please try again.' }; }); })
      .then(function (d) {
        if (d.ok) { location.reload(); return; }
        button.disabled = false; onFail(d.message || 'Could not save.');
      })
      .catch(function () { button.disabled = false; onFail('Could not save. Check your connection.'); });
  }

  input.addEventListener('change', function () { pick(input.files[0]); });
  ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('drag'); }); });
  ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('drag'); }); });
  drop.addEventListener('drop', function (e) { pick(e.dataTransfer && e.dataTransfer.files[0]); });
  cancel.addEventListener('click', reset);

  save.addEventListener('click', function () {
    if (!chosen) return;
    var fd = new FormData();
    fd.append('csrf', csrf); fd.append('action', 'upload'); fd.append('avatar', chosen);
    say('Saving…');
    send(fd, save, function (m) { say(m, true); });
  });

  if (rmBtn) rmBtn.addEventListener('click', function () {
    var fd = new FormData();
    fd.append('csrf', csrf); fd.append('action', 'remove');
    rmMsg.classList.add('d-none');
    send(fd, rmBtn, function (m) { rmMsg.textContent = m; rmMsg.classList.remove('d-none'); });
  });
})();
