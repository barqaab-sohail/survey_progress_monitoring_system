(() => {
    const select = document.getElementById('pv-transformer');
    if (!select) return;
    const options = Array.from(select.options).filter(option => option.value);
    const normalize = value => value.trim().toLowerCase().replace(/[^a-z0-9]/g, '').replace(/^t/, '');
    const input = document.createElement('input');
    input.type = 'search';
    input.id = 'pv-transformer-search';
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('aria-label', 'Search transformer code');
    input.setAttribute('aria-controls', select.id);
    input.placeholder = 'Search transformer digits, e.g. 1367 (T is optional)';
    input.style.width = '100%';
    const status = document.createElement('small');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    select.before(input);
    select.after(status);
    input.addEventListener('input', () => {
        const query = normalize(input.value);
        const selected = select.value;
        const matches = options.filter(option => normalize(option.dataset.transformerCode).includes(query));
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = matches.length ? 'Choose a matching transformer' : 'No matching transformers';
        // Remove nonmatches from the actual dropdown; browser datalist filtering varies.
        select.replaceChildren(placeholder, ...matches);
        select.value = matches.some(option => option.value === selected) ? selected : '';
        select.size = query ? Math.min(8, matches.length + 1) : 1;
        status.textContent = `${matches.length} matching transformer(s)`;
    });
})();
