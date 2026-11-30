const form = document.getElementById('missing-transformer-form');
if (form) {
    const message = document.getElementById('missing-transformer-message');
    const button = form.querySelector('button[type="submit"]');
    const pdfPicker = document.getElementById('entry-pdf-source');
    const openReport = (code = '') => {
        const panel = document.getElementById('missing-transformers');
        panel.open = true;
        if (code && !form.elements.transformer_code.value) form.elements.transformer_code.value = code;
        panel.scrollIntoView?.({behavior: 'smooth', block: 'center'});
        form.elements.transformer_code.focus({preventScroll: true});
    };
    document.getElementById('entry-report-missing-transformer')?.addEventListener('click', () => openReport());
    document.addEventListener('mdb:report-missing-transformer', event => openReport(event.detail?.code || ''));
    // Opening the report uses the PDF currently being viewed, including after page navigation.
    document.getElementById('missing-transformers').addEventListener('toggle', (event) => {
        if (event.target.open && !form.dataset.changed && pdfPicker?.selectedOptions[0]) {
            const name = [...document.querySelectorAll('#missing-transformer-pdfs option')].find(option => option.dataset.sourceId === pdfPicker.value);
            if (name) form.elements.pdf_name.value = name.value;
        }
    });
    form.addEventListener('input', () => { form.dataset.changed = '1'; });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (button.disabled) return;
        button.disabled = true;
        message.textContent = 'Saving missing transformer…';
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form),
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await response.json();
            if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'Unable to save. Please retry.');
            message.textContent = `${data.message} Recorded by ${data.record.recorder_name}.`;
            form.elements.transformer_code.value = '';
            form.elements.notes.value = '';
            form.elements.client_uuid.value = crypto.randomUUID();
            delete form.dataset.changed;
            const summary = document.querySelector('#missing-transformers > summary');
            summary.textContent = 'Transformer not found? Record for later completion (saved; view register for all pending reports)';
        } catch (error) {
            message.textContent = error.message || 'Unable to save. Your information is retained; retry saving.';
        } finally {
            button.disabled = false;
        }
    });
}
