/* Visionneuse plein écran : fichiers du dossier courant, navigation entre dossiers, liens ordinaires si dialog indisponible. */
(() => {
    const host = document.querySelector('.marcpo-examiner[data-candidate]');
    const links = Array.from(document.querySelectorAll('a[data-marcpo-viewer]'));
    if (!links.length || !window.HTMLDialogElement || !HTMLDialogElement.prototype.showModal) return;
    const ajax = host?.dataset.viewerAjax || '';
    const nonce = host?.dataset.viewerNonce || '';
    const fileFromLink = link => ({
        label: link.dataset.label || 'Fichier',
        url: link.href,
        type: link.dataset.marcpoViewer || 'image',
        preview: link.dataset.preview || link.href
    });
    const initialId = Number(host?.dataset.candidate || 0);
    const state = {
        id: initialId,
        initial: initialId,
        name: host?.dataset.candidateName || '',
        edition: host?.dataset.candidateEdition || '',
        prev: host?.dataset.candidatePrev || '',
        next: host?.dataset.candidateNext || '',
        url: window.location.href,
        files: links.map(fileFromLink),
        index: 0,
        busy: false
    };

    const dialog = document.createElement('dialog');
    dialog.className = 'marcpo-viewer';
    dialog.setAttribute('aria-labelledby', 'marcpo-viewer-name');
    dialog.innerHTML = `<header class="marcpo-viewer-bar"><div class="marcpo-viewer-heading"><p class="marcpo-viewer-title" id="marcpo-viewer-name" aria-live="polite"></p><p class="marcpo-viewer-file" aria-live="polite"></p></div><a class="marcpo-viewer-open" target="_blank" rel="noopener noreferrer">Ouvrir le fichier</a><a class="marcpo-viewer-download" target="_blank" rel="noopener noreferrer">Télécharger</a><button type="button" class="marcpo-viewer-close" aria-label="Fermer la visionneuse">Fermer ×</button></header><div class="marcpo-viewer-stage"><button type="button" class="marcpo-viewer-prev" aria-label="Fichier précédent">‹</button><div class="marcpo-viewer-content"></div><button type="button" class="marcpo-viewer-next" aria-label="Fichier suivant">›</button></div><p class="marcpo-viewer-help">Flèches pour parcourir les fichiers · Échap pour fermer. Le dossier suivant se charge sans fermer la visionneuse.</p><footer class="marcpo-viewer-candidates"><button type="button" class="marcpo-viewer-candidate-prev">‹ Dossier précédent</button><button type="button" class="marcpo-viewer-candidate-next">Dossier suivant ›</button></footer>`;
    document.body.append(dialog);

    const content = dialog.querySelector('.marcpo-viewer-content');
    const close = dialog.querySelector('.marcpo-viewer-close');
    const filePrev = dialog.querySelector('.marcpo-viewer-prev');
    const fileNext = dialog.querySelector('.marcpo-viewer-next');
    const candidatePrev = dialog.querySelector('.marcpo-viewer-candidate-prev');
    const candidateNext = dialog.querySelector('.marcpo-viewer-candidate-next');
    const title = dialog.querySelector('.marcpo-viewer-title');
    const fileTitle = dialog.querySelector('.marcpo-viewer-file');
    const openLink = dialog.querySelector('.marcpo-viewer-open');
    const downloadLink = dialog.querySelector('.marcpo-viewer-download');
    let opener = null, overflow = '';

    function render() {
        const heading = state.name || 'Dossier';
        title.textContent = state.edition ? heading + ' / ' + state.edition : heading;
        const file = state.files[state.index];
        fileTitle.textContent = file ? file.label + ' — ' + (state.index + 1) + ' / ' + state.files.length : 'Aucune photo ni pièce dans ce dossier pour l’instant';
        filePrev.hidden = fileNext.hidden = state.files.length < 2;
        candidatePrev.disabled = state.busy || !state.prev;
        candidateNext.disabled = state.busy || !state.next;
        dialog.toggleAttribute('aria-busy', state.busy);
        openLink.hidden = !file;
        downloadLink.hidden = !file || 'pdf' !== file.type;
        content.replaceChildren();
        if (!file) {
            const empty = document.createElement('p');
            empty.className = 'marcpo-viewer-empty';
            empty.textContent = 'Ce dossier n’a encore aucune photo. Utilisez « Dossier suivant » ou « Dossier précédent » pour continuer.';
            content.append(empty);
            return;
        }
        openLink.href = file.preview || file.url;
        downloadLink.href = file.url;
        if ('pdf' === file.type) {
            const frame = document.createElement('iframe');
            frame.title = file.label;
            frame.src = file.preview || file.url;
            content.append(frame);
        } else {
            const image = document.createElement('img');
            image.alt = file.label;
            image.addEventListener('error', () => { content.textContent = 'Image indisponible. Essayez « Ouvrir le fichier » ou rechargez le dossier.'; });
            image.src = file.url;
            content.append(image);
        }
    }

    function move(step) {
        if (!state.files.length) return;
        state.index = (state.index + step + state.files.length) % state.files.length;
        render();
    }

    function apply(payload) {
        state.id = Number(payload.id) || 0;
        state.name = payload.name || '';
        state.edition = payload.edition || '';
        state.prev = payload.prev || '';

        state.next = payload.next || '';
        state.url = payload.url || state.url;
        state.files = Array.isArray(payload.files) ? payload.files.map(file => ({
            label: file.label || 'Fichier',
            url: file.url,
            type: file.type || 'image',
            preview: file.preview || file.url
        })) : [];
        state.index = 0;
        history.replaceState(null, '', state.url);
    }

    async function load(url) {
        if (!url || state.busy || !ajax || !nonce) return;
        const target = new URL(url, window.location.href);
        const id = Number(target.searchParams.get('candidature') || 0);
        if (!id) return;
        state.busy = true;
        render();
        try {
            const body = new FormData();
            body.append('action', 'marcpo_viewer');
            body.append('nonce', nonce);
            body.append('candidature', String(id));
            body.append('context', window.location.search.replace(/^\?/, ''));
            const response = await fetch(ajax, { method: 'POST', credentials: 'same-origin', body });
            const json = await response.json();
            if (!json || !json.success || !json.data) throw new Error((json && json.data && json.data.message) || 'Chargement du dossier impossible. Réessayez.');
            apply(json.data);
        } catch (error) {
            const message = document.createElement('p');
            message.className = 'marcpo-viewer-empty';
            message.textContent = (error && error.message ? error.message : 'Chargement impossible.') + ' Vous pouvez réessayer ou fermer la visionneuse.';
            content.replaceChildren();
            content.append(message);
        } finally {
            state.busy = false;
            render();
        }
    }

    openLink.addEventListener('click', event => {
      // Ctrl/Cmd/maj/alt et clic-milieu conservent l'ouverture dans un nouvel onglet.
      if (!event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) event.preventDefault();
    });
    links.forEach((link, position) => link.addEventListener('click', event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
        event.preventDefault();
        state.index = position;
        opener = link;
        overflow = document.documentElement.style.overflow;
        render();
        dialog.showModal();
        document.documentElement.style.overflow = 'hidden';
        close.focus();
    }));
    close.addEventListener('click', () => dialog.close());
    filePrev.addEventListener('click', () => move(-1));
    fileNext.addEventListener('click', () => move(1));
    candidatePrev.addEventListener('click', () => load(state.prev));
    candidateNext.addEventListener('click', () => load(state.next));
    dialog.addEventListener('keydown', event => {
        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            if (event.altKey) { load(event.key === 'ArrowLeft' ? state.prev : state.next); }
            else { move(event.key === 'ArrowLeft' ? -1 : 1); }
        }
    });
    dialog.addEventListener('close', () => {
        content.replaceChildren();
        document.documentElement.style.overflow = overflow;
        if (state.id !== state.initial) { window.location.assign(state.url); return; }
        opener?.focus();
    });
})();
