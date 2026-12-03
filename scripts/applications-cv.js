
// Staff CV preview for the Applications page.
(() => {
  const modal = document.getElementById('cvModal');
  if (!modal) return;

  const title = document.getElementById('cvTitle');
  const fileLabel = document.getElementById('cvFile');
  const loading = document.getElementById('cvLoading');
  const fallback = document.getElementById('cvFallback');
  const fallbackMsg = document.getElementById('cvFallbackMsg');
  const frame = document.getElementById('cvFrame');
  const doc = document.getElementById('cvDoc');
  const open = document.getElementById('cvOpen');
  const download = document.getElementById('cvDownload');

  const libs = [
    'https://cdn.jsdelivr.net/npm/jszip@3.10.1/dist/jszip.min.js',
    'https://cdn.jsdelivr.net/npm/docx-preview@0.3.3/dist/docx-preview.min.js'
  ];

  let librariesPromise;
  let objectUrl = null;
  let requestToken = 0;

  function loadLibraries() {
    if (window.docx && window.JSZip) {
      return Promise.resolve();
    }

    if (!librariesPromise) {
      librariesPromise = libs.reduce(
        (chain, src) =>
          chain.then(
            () =>
              new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = src;
                script.onload = resolve;
                script.onerror = () =>
                  reject(new Error('Could not load document preview library.'));
                document.head.appendChild(script);
              })
          ),
        Promise.resolve()
      );
    }

    return librariesPromise;
  }

  function resetPreview() {
    requestToken++;

    loading.classList.add('d-none');
    fallback.classList.add('d-none');
    frame.classList.add('d-none');

    frame.onload = null;
    frame.removeAttribute('src');

    doc.classList.add('d-none');
    doc.innerHTML = '';

    open.classList.add('d-none');
    open.removeAttribute('href');

    if (objectUrl) {
      URL.revokeObjectURL(objectUrl);
      objectUrl = null;
    }
  }

  function showFallback(message) {
    loading.classList.add('d-none');
    fallbackMsg.textContent = message;
    fallback.classList.remove('d-none');
  }

  modal.addEventListener('show.bs.modal', async event => {
    resetPreview();

    const button = event.relatedTarget;
    if (!button) return;

    const token = requestToken;

    const viewUrl = button.dataset.view;
    const downloadUrl = button.dataset.download;
    const name = button.dataset.name || 'Applicant';
    const fileName = button.dataset.file || 'CV';
    const ext = (button.dataset.ext || '').toLowerCase();

    title.textContent = name;
    fileLabel.textContent = fileName;

    // The same window previews other applicant documents too (Documents section of the applicant popup).
    const eyebrow = modal.querySelector('.eyebrow');
    if (eyebrow) eyebrow.textContent = button.dataset.eyebrow || 'CV preview';

    download.href = downloadUrl || '#';
    loading.classList.remove('d-none');

    // PDF PREVIEW
    if (ext === 'pdf') {
      try {
        const response = await fetch(viewUrl, {
          credentials: 'same-origin'
        });

        if (!response.ok) {
          throw new Error(
            'The CV could not be retrieved (HTTP ' +
              response.status +
              ').'
          );
        }

        const pdfBlob = await response.blob();

        if (token !== requestToken) return;

        objectUrl = URL.createObjectURL(
          new Blob([pdfBlob], {
            type: 'application/pdf'
          })
        );

        frame.onload = () => {
          if (token === requestToken) {
            loading.classList.add('d-none');
          }
        };

        frame.src = objectUrl + '#toolbar=1&navpanes=0&view=FitH';
        frame.classList.remove('d-none');

        open.href = objectUrl;
        open.classList.remove('d-none');

        window.setTimeout(() => {
          if (
            token === requestToken &&
            !frame.classList.contains('d-none')
          ) {
            loading.classList.add('d-none');
          }
        }, 1800);

      } catch (error) {
        console.error('CV preview error:', error);

        if (token === requestToken) {
          showFallback(
            'The PDF could not be previewed. Please use Download to view the file.'
          );
        }
      }

      return;
    }

    // DOCX PREVIEW
    if (ext === 'docx') {
      try {
        const response = await fetch(viewUrl, {
          credentials: 'same-origin'
        });

        if (!response.ok) {
          throw new Error(
            'The CV could not be retrieved (HTTP ' +
              response.status +
              ').'
          );
        }

        const blob = await response.blob();

        if (token !== requestToken) return;

        const arrayBuffer = await blob.arrayBuffer();

        await loadLibraries();

        if (token !== requestToken) return;

        doc.classList.remove('d-none');

        await window.docx.renderAsync(
          arrayBuffer,
          doc,
          null,
          {
            inWrapper: true,
            ignoreWidth: false,
            ignoreHeight: true,
            breakPages: true
          }
        );

        if (token === requestToken) {
          loading.classList.add('d-none');
        }

      } catch (error) {
        console.error('CV preview error:', error);

        if (token === requestToken) {
          doc.classList.add('d-none');

          showFallback(
            'The Word document could not be previewed. You can still download it using the Download button.'
          );
        }
      }

      return;
    }

    // PHOTO OR SCAN (ID documents and certificates may be .jpg or .png)
    if (['jpg', 'jpeg', 'png'].includes(ext)) {
      try {
        const response = await fetch(viewUrl, { credentials: 'same-origin' });
        if (!response.ok) throw new Error('The file could not be retrieved (HTTP ' + response.status + ').');
        const blob = await response.blob();
        if (token !== requestToken) return;
        objectUrl = URL.createObjectURL(blob);
        const img = document.createElement('img');
        img.src = objectUrl;
        img.alt = fileName;
        img.className = 'cv-img';
        doc.replaceChildren(img);
        doc.classList.remove('d-none');
        loading.classList.add('d-none');
        open.href = objectUrl;
        open.classList.remove('d-none');
      } catch (error) {
        console.error('Image preview error:', error);
        if (token === requestToken) showFallback('The image could not be previewed. Please use Download to view it.');
      }
      return;
    }

    // OLD WORD DOCUMENT
    if (ext === 'doc') {
      showFallback(
        'This is an older Word (.doc) file. Your browser cannot display this format directly. Please use Download to view it.'
      );

      return;
    }

    // UNSUPPORTED FILE
    showFallback(
      'This file type is not supported for preview. Please download the file to view it.'
    );
  });

  modal.addEventListener('hidden.bs.modal', resetPreview);
})();
