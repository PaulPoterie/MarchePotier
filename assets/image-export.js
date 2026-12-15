/* Génération des ZIP d'images par lots, avec progression et annulation. */
(() => {
    const root = document.querySelector('[data-marcpo-export]');
    if (!root) return;
    const select = root.querySelector('#marcpo-export-edition');
    const generate = root.querySelector('[data-generate]');
    const cancel = root.querySelector('[data-cancel]');
    const progress = root.querySelector('[data-progress]');
    const status = root.querySelector('[data-status]');
    const ajax = root.dataset.ajax;
    if (!select || !generate || !ajax) return;
    let cancelRequested = false;

    const post = async payload => {
        const body = new FormData();
        Object.keys(payload).forEach(key => body.append(key, payload[key]));
        const response = await fetch(ajax, { method: 'POST', credentials: 'same-origin', body });
        const json = await response.json().catch(() => null);
        if (!json || !json.success) throw new Error(json && json.data && json.data.message ? json.data.message : 'Opération impossible.');
        return json.data;
    };

    async function generateZip() {
        const option = select.options[select.selectedIndex];
        if (!option) return;
        const edition = option.value;
        const nonce = option.dataset.nonce;
        cancelRequested = false;
        generate.disabled = true;
        select.disabled = true;
        cancel.hidden = false;
        progress.hidden = false;
        progress.value = 0;
        status.textContent = 'Préparation…';
        try {
            let done = false;
            while (!done && !cancelRequested) {
                const data = await post({ action: 'marcpo_export_images_step', edition, nonce });
                progress.value = data.percent || 0;
                status.textContent = data.done
                    ? 'ZIP terminé.'
                    : data.processed + ' / ' + data.total + ' candidats traités — ' + data.files + ' fichiers.';
                done = !!data.done;
            }
            if (done) {
                const url = new URL(window.location.href);
                url.searchParams.set('marcpo_export_done', '1');
                window.location.assign(url.toString());
                return;
            }
            await post({ action: 'marcpo_export_images_step', edition, nonce, step: 'cancel' });
            status.textContent = 'Génération annulée.';
            progress.hidden = true;
        } catch (error) {
            status.textContent = error.message;
        } finally {
            generate.disabled = false;
            select.disabled = false;
            cancel.hidden = true;
        }
    }

    generate.addEventListener('click', generateZip);
    cancel.addEventListener('click', () => {
        cancelRequested = true;
        status.textContent = 'Annulation en cours…';
    });

    document.querySelectorAll('[data-marcpo-confirm]').forEach(link => {
        link.addEventListener('click', event => {
            if (!window.confirm(link.dataset.marcpoConfirm)) event.preventDefault();
        });
    });
})();
