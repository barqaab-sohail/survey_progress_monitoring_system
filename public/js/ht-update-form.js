(() => {
    const nodes = document.getElementById('ht-nodes');
    if (!nodes) return;
    const form = document.getElementById('ht-update-form');
    const kinds = [...form.querySelectorAll('input[name="kind"]')];
    const extension = () => kinds.some(input => input.checked && input.value === 'ht_extension');
    const add = document.getElementById('ht-add-node');
    const routeRow = document.getElementById('ht-route-row');
    const routePoints = document.getElementById('ht-route-points');
    const saveNext = document.getElementById('ht-save-next');
    const upstream = document.getElementById('ht-upstream');
    const field = (row, name) => row.querySelector('[name$="[' + name + ']"]');
    const routeRows = () => extension() ? [...nodes.children] : [nodes.firstElementChild, nodes.lastElementChild];
    let activeRow = nodes.children[Number(routeRow.value)] || nodes.firstElementChild;
    let upstreamWaypoint = upstream.selectedOptions[0]?.dataset.waypoint || '';

    function refresh(focus = false) {
        const rows = [...nodes.children];
        const route = routeRows();
        if (!route.includes(activeRow)) activeRow = route[0];
        rows.forEach(row => {
            row.hidden = row !== activeRow;
            row.querySelectorAll('input,select,textarea').forEach(input => { input.disabled = !route.includes(row); });
        });
        routePoints.replaceChildren();
        route.forEach((row, index) => {
            const first = index === 0;
            const last = index === route.length - 1;
            const label = first ? 'Existing connection' : last ? 'Transformer' : 'Pole ' + index;
            row.querySelector('[data-ht-node-label]').textContent = first ? 'Existing HT connection' : last ? 'New transformer' : 'New HT pole ' + index;
            row.querySelector('[data-ht-remove]').hidden = first || last;
            row.querySelectorAll('[name]').forEach(input => { input.name = input.name.replace(/nodes\[[^\]]+\]/, 'nodes[' + index + ']'); });
            row.querySelector('[data-ht-coordinate-status]').textContent = field(row, 'latitude').value && field(row, 'longitude').value
                ? 'Coordinates on file'
                : 'Coordinates will match from the survey sources.';
            const waypoint = field(row, 'waypoint').value.trim();
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm ' + (row === activeRow ? 'btn-primary' : 'btn-light');
            button.setAttribute('aria-pressed', String(row === activeRow));
            button.textContent = waypoint ? label + ' · ' + waypoint : label;
            button.addEventListener('click', () => { activeRow = row; refresh(true); });
            routePoints.append(button);
        });
        routePoints.hidden = false;
        routeRow.value = String(route.indexOf(activeRow));
        const poles = route.length - 2;
        document.getElementById('ht-route-summary').textContent = extension()
            ? 'Existing connection → ' + poles + (poles === 1 ? ' new pole' : ' new poles') + ' → transformer'
            : 'Existing connection → transformer';
        saveNext.textContent = activeRow === nodes.lastElementChild ? 'Save Transformer Draft' : 'Save & Add Next';
        add.hidden = !extension();
        add.disabled = rows.length >= 200;
        if (focus) field(activeRow, 'waypoint').focus();
    }

    function addPole() {
        if (!extension() || nodes.children.length >= 200) return;
        const blank = routeRows().slice(1, -1).find(row => !field(row, 'waypoint').value.trim());
        if (blank) {
            activeRow = blank;
        } else {
            const fragment = document.getElementById('ht-node-template').content.cloneNode(true);
            activeRow = fragment.firstElementChild;
            nodes.insertBefore(fragment, nodes.lastElementChild);
        }
        refresh(true);
    }

    function clearCoordinates(row) {
        field(row, 'latitude').value = '';
        field(row, 'longitude').value = '';
    }

    add.addEventListener('click', addPole);
    nodes.addEventListener('click', event => {
        if (!event.target.matches('[data-ht-remove]')) return;
        const row = event.target.closest('[data-ht-node]');
        if (row === nodes.firstElementChild || row === nodes.lastElementChild) return;
        activeRow = row.nextElementSibling;
        row.remove();
        refresh(true);
    });
    nodes.addEventListener('input', event => {
        if (event.target.matches('[name$="[waypoint]"]')) {
            clearCoordinates(event.target.closest('[data-ht-node]'));
            refresh();
        }
    });
    upstream.addEventListener('change', () => {
        const newWaypoint = upstream.selectedOptions[0]?.dataset.waypoint || '';
        const start = nodes.firstElementChild;
        const input = field(start, 'waypoint');
        if (!input.value.trim() || input.value === upstreamWaypoint) input.value = newWaypoint;
        upstreamWaypoint = newWaypoint;
        clearCoordinates(start);
        refresh();
    });
    form.addEventListener('submit', event => {
        if (event.submitter?.value !== 'submit' || !extension()) return;
        const emptyPoles = routeRows().slice(1, -1).filter(row =>
            [...row.querySelectorAll('input, select')].every(input => !input.value.trim()));
        emptyPoles.forEach(row => row.remove());
        if (emptyPoles.length) refresh();
    });
    const pdfInput = document.getElementById('ht-pdf-source');
    const pdfLink = document.getElementById('ht-open-pdf');
    const savedPdf = pdfLink.getAttribute('href');
    let pdfUrl;
    pdfInput.addEventListener('change', () => {
        if (pdfUrl) URL.revokeObjectURL(pdfUrl);
        pdfUrl = pdfInput.files[0] ? URL.createObjectURL(new Blob([pdfInput.files[0]], {type: 'application/pdf'})) : null;
        const url = pdfUrl || savedPdf;
        if (url) pdfLink.href = url;
        else pdfLink.removeAttribute('href');
        pdfLink.hidden = !url;
    });

    const gpxInput = document.getElementById('ht-gpx-source');
    const useGpx = document.getElementById('ht-use-gpx');
    const gpxStatus = document.getElementById('ht-gpx-status');
    const showGpxAction = () => { useGpx.hidden = !gpxInput.files.length && !gpxInput.hasAttribute('data-attached'); };
    gpxInput.addEventListener('change', () => {
        gpxStatus.hidden = true;
        showGpxAction();
    });
    useGpx.addEventListener('click', async () => {
        const file = gpxInput.files[0];
        const body = new FormData();
        body.append('_token', form.elements._token.value);
        if (file) body.append('gps_gpx', file);
        useGpx.disabled = true;
        gpxStatus.hidden = false;
        gpxStatus.textContent = 'Matching GPX waypoints…';
        try {
            const response = await fetch(form.dataset.gpxPreview, {method: 'POST', body, headers: {Accept: 'application/json'}});
            const result = await response.json();
            if (!response.ok) throw new Error(result.errors?.gps_gpx?.[0] || 'The GPX could not be read.');
            if (gpxInput.files[0] !== file) return;
            const unmatched = [];
            let matched = 0;
            for (const row of routeRows()) {
                const name = row.querySelector('[name$="[waypoint]"]').value.trim();
                if (!name) continue;
                const latitude = row.querySelector('[name$="[latitude]"]');
                const longitude = row.querySelector('[name$="[longitude]"]');
                if (row === nodes.firstElementChild && latitude.value && longitude.value) continue;
                const key = `waypoint:${name}`;
                const point = result.matches[key];
                if (point) {
                    latitude.value = point.latitude;
                    longitude.value = point.longitude;
                    matched++;
                } else if (Object.hasOwn(result.matches, key) || !latitude.value || !longitude.value) {
                    unmatched.push(name);
                }
            }
            const message = matched ? `${matched} route ${matched === 1 ? 'waypoint matched' : 'waypoints matched'}.` : 'No route waypoints matched uniquely.';
            gpxStatus.textContent = unmatched.length ? `${message} Check missing or repeated waypoints: ${unmatched.join(', ')}.` : message;
            refresh();
        } catch (error) {
            gpxStatus.textContent = gpxInput.files[0] === file ? error.message || 'The GPX could not be read.' : '';
        } finally {
            useGpx.disabled = false;
        }
    });
    showGpxAction();
    kinds.forEach(input => input.addEventListener('change', () => refresh()));
    if (form.dataset.addPole === '1' && extension()) addPole();
    else refresh();
})();
