export const phaseCategories = ['rs', 'sc', 'st'];
const phases = ['R', 'Y', 'B'];

function phaseCountBounds(conductors) {
    const availability = phases.map(phase => conductorAvailability(conductors?.[phase]));
    return {min: availability.filter(value => value === true).length, max: availability.filter(value => value !== false).length};
}

export function spanHasNeutral(row, rows) {
    const start = rows.find(candidate => Number(candidate.pair_number) === Number(row.pair_number) && candidate.designation === 'S');
    return conductorAvailability(start?.conductors?.N) === true;
}

function changedConsumerFields(row, saved = {}) {
    const fields = [];
    const phaseCounts = entry => entry.consumer_phases ?? entry.original_entry?.consumer_phases ?? {};
    for (const key of new Set([...Object.keys(row.consumers || {}), ...Object.keys(saved.consumers || {})])) {
        if (String(row.consumers?.[key] ?? '') !== String(saved.consumers?.[key] ?? '')) fields.push(`consumers.${key}`);
    }
    for (const category of phaseCategories) for (const phase of phases) {
        if (String(phaseCounts(row)[category]?.[phase] ?? '') !== String(phaseCounts(saved)[category]?.[phase] ?? '')) fields.push(`consumer_phases.${category}.${phase}`);
    }
    const pv = entry => {
        const records = (entry.pv_details || []).map(record => ['reference', 'service_load_kw', 'installed_capacity_kw', 'meter_number', 'remarks'].map(key => {
            const value = String(record[key] ?? '').trim();
            return key.endsWith('_kw') && value !== '' ? String(Number(value)) : value;
        }));
        return JSON.stringify(Number(entry.consumers?.pv) > 0 ? records : records.filter(record => record.some(Boolean)));
    };
    if (pv(row) !== pv(saved)) fields.push('pv_details');
    return fields;
}

// Match SurveyPhaseConsistency: unknown differs from explicitly absent.
export function conductorAvailability(value) {
    if (value === null || value === undefined) return null;
    return !['', '__none__', '+', '-', '–', '—', 'x', '×'].includes(String(value).trim().toLowerCase());
}

export function phaseConsistencyIssues(rows, transformer = '(unrecorded)', requiredPhases = []) {
    const issues = [];
    for (const row of rows) {
        const start = rows.find(candidate => String(candidate.pair_number) === String(row.pair_number) && candidate.designation === 'S');
        if (!start) continue;
        const counts = row.consumer_phases ?? row.original_entry?.consumer_phases ?? {};
        for (const category of phaseCategories) for (const phase of ['R', 'Y', 'B']) {
            const count = counts[category]?.[phase];
            const available = conductorAvailability(start.conductors?.[phase]);
            if (Number(count) > 0 && (available === false || (available === null && requiredPhases.includes(phase)))) {
                issues.push({row, phase, category, count, field: `consumer_phases.${category}.${phase}`,
                    message: `Transformer ${transformer}, pair ${row.pair_number} ${row.designation} ${row.waypoint_reference || '(waypoint unrecorded)'}: ${category.toUpperCase()} ${phase}-phase customer count ${count} conflicts with the missing ${phase} conductor on the section S row. Check the recorded conductor and customer count; no values were changed.`});
            }
        }
    }
    return issues;
}

export function phaseEntryState(payload, savedRows = [], transformer = '(unrecorded)') {
    const pair = Number(payload.pair_number);
    const savedRow = savedRows.find(row => Number(row.pair_number) === pair && row.designation === payload.designation);
    const rows = savedRows.filter(row => !(String(row.pair_number) === String(payload.pair_number) && row.designation === payload.designation));
    rows.push(payload);
    const start = rows.find(row => String(row.pair_number) === String(payload.pair_number) && row.designation === 'S');
    const errors = {};
    const previous = savedRows.find(row => String(row.pair_number) === String(payload.pair_number) && row.designation === 'S');
    const removed = payload.designation === 'S' ? ['R','Y','B'].filter(phase => conductorAvailability(previous?.conductors?.[phase]) === true && conductorAvailability(payload.conductors?.[phase]) !== true) : [];
    for (const issue of phaseConsistencyIssues(rows.filter(row => String(row.pair_number) === String(payload.pair_number)), transformer, removed)) {
        const key = issue.row === payload ? issue.field : `conductors.${issue.phase}`;
        (errors[key] ??= []).push(issue.message);
    }
    const consumerLock = payload.designation !== 'E' ? 'Consumer fields are read-only on S rows. Enter consumer data on the E row.'
        : !spanHasNeutral(payload, rows) ? 'Record a neutral conductor on this pair’s S row before entering consumer data on E.' : '';
    if (consumerLock) {
        for (const field of changedConsumerFields(payload, savedRow)) (errors[field] ??= []).push(consumerLock);
    }

    let phaseLimit = null;
    const starts = savedRows.filter(row => row.designation === 'S').sort((a, b) => a.pair_number - b.pair_number);
    const preceding = starts.filter(row => Number(row.pair_number) < pair).at(-1);
    const current = phaseCountBounds(payload.conductors), saved = phaseCountBounds(savedRow?.conductors);
    if (preceding) {
        phaseLimit = phaseCountBounds(preceding.conductors).max;
        if ((!savedRow || current.min > saved.min) && current.min > phaseLimit) {
            (errors['conductors.R'] ??= []).push(`Pair ${pair} cannot have more phases than previous pair ${preceding.pair_number}.`);
        }
    }
    if (payload.designation === 'S') {
        const following = starts.find(row => Number(row.pair_number) > pair);
        if (following && (!previous || current.max < saved.max) && current.max < phaseCountBounds(following.conductors).min) {
            (errors['conductors.R'] ??= []).push(`Adjust the phase count on pair ${following.pair_number} before reducing the phase count on pair ${pair}.`);
        }
        const end = rows.find(row => Number(row.pair_number) === pair && row.designation === 'E');
        if ((!previous || spanHasNeutral(payload, savedRows)) && !spanHasNeutral(payload, rows) && end && changedConsumerFields(end).length) {
            (errors['conductors.N'] ??= []).push('Keep a neutral conductor on this S row while its E row has recorded consumer data.');
        }
    }
    return {errors, consumerLock, phaseLimit, availability: Object.fromEntries(phases.map(phase => [phase, conductorAvailability(start?.conductors?.[phase])]))};
}

/** Unavailable values stay visible; clearing one requires an explicit action. */
export function updatePhaseFields(form, payload, savedRows, transformer, editable = true) {
    const state = phaseEntryState(payload, savedRows, transformer);
    form.querySelectorAll('[data-phase-consistency-note]').forEach(note => note.remove());
    form.querySelectorAll('[data-phase-consistency-invalid]').forEach(input => {
        input.removeAttribute('aria-invalid'); input.removeAttribute('data-phase-consistency-invalid');
    });
    for (const category of phaseCategories) for (const phase of ['R', 'Y', 'B']) {
        const input = form.elements.namedItem(`consumer_phases[${category}][${phase}]`);
        if (!input) continue;
        const available = state.availability[phase], retained = input.value !== '';
        input.disabled = !editable || (!state.consumerLock && available !== true && !retained);
        input.readOnly = !!state.consumerLock || available !== true;
        const message = state.errors[`consumer_phases.${category}.${phase}`]?.join(' ');
        if ((!state.consumerLock && available !== true) || message) {
            const note = form.ownerDocument.createElement('small');
            note.dataset.phaseConsistencyNote = 'true';
            note.className = message ? 'entry-phase-error' : 'entry-phase-help';
            note.textContent = message || (available === false ? `${phase} conductor absent on section S row.` : `Record the section S row ${phase} conductor first.`);
            if (message) { input.setAttribute('aria-invalid', 'true'); input.dataset.phaseConsistencyInvalid = 'true'; }
            if (retained && available !== true && editable && !state.consumerLock) {
                const clear = form.ownerDocument.createElement('button');
                clear.type = 'button'; clear.className = 'btn btn-sm btn-light'; clear.textContent = 'Clear recorded value';
                clear.addEventListener('click', () => { input.value = ''; input.dispatchEvent(new form.ownerDocument.defaultView.Event('input', {bubbles:true})); });
                note.append(clear);
            }
            input.parentElement.append(note);
        }
    }
    const counts = payload.consumer_phases ?? payload.original_entry?.consumer_phases ?? {};
    for (const input of Array.from(form.elements).filter(element => element.name?.startsWith('consumers['))) {
        const category = input.name.slice('consumers['.length, -1);
        input.readOnly = !!state.consumerLock || Object.values(counts[category] || {}).some(value => value != null && value !== '');
        input.tabIndex = input.readOnly ? -1 : 0;
    }
    for (const input of form.querySelectorAll('[data-pv-key], [data-edit-path^="pv_details."]')) input.readOnly = !!state.consumerLock;
    for (const button of form.querySelectorAll('[data-pv-add], [data-pv-remove], #verification-add-pv, [data-remove-pv]')) button.disabled = !editable || !!state.consumerLock;
    const lockNote = form.querySelector('[data-consumer-lock-note]');
    if (lockNote) { lockNote.hidden = !state.consumerLock; lockNote.textContent = state.consumerLock; }
    const phaseCount = phaseCountBounds(payload.conductors).min;
    for (const phase of phases) {
        const select = form.elements.namedItem(`conductors[${phase}]`);
        if (!select?.options) continue;
        const atLimit = state.phaseLimit !== null && phaseCount >= state.phaseLimit && conductorAvailability(select.value) !== true;
        for (const option of select.options) option.disabled = atLimit && conductorAvailability(option.value) === true;
    }
    for (const [key, messages] of Object.entries(state.errors).filter(([key]) => key.startsWith('conductors.'))) {
        const input = form.elements.namedItem(`conductors[${key.split('.')[1]}]`);
        if (!input) continue;
        input.setAttribute('aria-invalid', 'true'); input.dataset.phaseConsistencyInvalid = 'true';
        const note = form.ownerDocument.createElement('small'); note.dataset.phaseConsistencyNote = 'true'; note.className = 'entry-phase-error'; note.textContent = messages.join(' '); input.parentElement.append(note);
    }
    let summary = form.querySelector('[data-phase-consistency-summary]');
    if (!summary) { summary = form.ownerDocument.createElement('div'); summary.dataset.phaseConsistencySummary = 'true'; summary.setAttribute('role', 'alert'); summary.className = 'entry-phase-error'; form.append(summary); }
    summary.hidden = Object.keys(state.errors).length === 0;
    summary.textContent = [...new Set(Object.values(state.errors).flat())].join(' ');
    return state;
}
