(() => {
    const editor = document.querySelector('[data-catalog-editor]');
    const gallery = editor?.querySelector('[data-catalog-gallery-order]');
    const save = editor?.querySelector('[data-catalog-order-save]');
    if (!gallery || !save || !window.ajaxurl) return;

    const reset = editor.querySelector('[data-catalog-order-reset]');
    const feedback = editor.querySelector('[data-catalog-order-feedback]');
    const rows = () => Array.from(gallery.querySelectorAll('[data-gallery-row]'));
    const order = () => rows().map((row) => row.dataset.galleryRow);
    let saved = order().join(',');
    let busy = false;

    const update = () => {
        const items = rows();
        items.forEach((row, index) => {
            row.querySelector('[data-gallery-move="up"]').disabled = busy || index === 0;
            row.querySelector('[data-gallery-move="down"]').disabled = busy || index === items.length - 1;
        });
        save.disabled = busy || order().join(',') === saved;
        reset.disabled = busy;
    };

    gallery.addEventListener('click', (event) => {
        const control = event.target.closest('[data-gallery-move]');
        if (!control || busy) return;
        const row = control.closest('[data-gallery-row]');
        if (control.dataset.galleryMove === 'up' && row.previousElementSibling) {
            gallery.insertBefore(row, row.previousElementSibling);
        } else if (control.dataset.galleryMove === 'down' && row.nextElementSibling) {
            gallery.insertBefore(row.nextElementSibling, row);
        }
        feedback.textContent = '';
        update();
        if (control.disabled) row.querySelector('[data-gallery-move]:not(:disabled)')?.focus();
        else control.focus();
    });

    const persist = async (useSourceOrder) => {
        if (busy) return;
        busy = true;
        update();
        feedback.textContent = '';
        const body = new URLSearchParams({
            action: 'sidroc_catalog_gallery_order', product: editor.dataset.product, _ajax_nonce: editor.dataset.nonce,
        });
        order().forEach((id) => body.append('order[]', id));
        if (useSourceOrder) body.set('reset', '1');

        try {
            const response = await fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body });
            const result = await response.json();
            feedback.textContent = result.data?.message || editor.dataset.saveError;
            if (result.success) {
                const byId = new Map(rows().map((row) => [row.dataset.galleryRow, row]));
                result.data.order.forEach((id) => {
                    const row = byId.get(String(id));
                    if (row) gallery.append(row);
                });
                saved = order().join(',');
            }
        } catch {
            feedback.textContent = editor.dataset.saveError;
        } finally {
            busy = false;
            update();
        }
    };

    save.addEventListener('click', () => persist(false));
    reset.addEventListener('click', () => persist(true));
    update();
})();
