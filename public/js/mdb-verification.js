import {parseServiceCableRoute, routeText} from './mdb-service-cables.js?v=13';
import {displayDate, isoDate} from './mdb-entry.js';
import {paperHeader, paperRows} from './mdb-verification-sheet.js?v=3';
import {phaseEntryState, updatePhaseFields} from './survey-phase-consistency.js?v=4';

export function initializeVerification(boot, root = document) {
    const $ = id => root.getElementById('verification-' + id);
    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const comparison = root.querySelector('[data-review-layout]');
    if (comparison) comparison.dataset.reviewLayout = 'paper';
    let state = boot, pairIndex = 0, busy = false, editing = null;
    let checked = new Set(state.checked);
    let sourceId = state.header.fields.find(field=>field.path==='source_pdf_id')?.value;
    let sourcePage = state.header.fields.find(field=>field.path==='source_page')?.value || 1;
    const pair = () => state.pairs[pairIndex];
    const allFields = () => [...state.header.fields, ...state.pairs.flatMap(p => Object.values(p.rows).flatMap(row => row.fields))];
    const complete = fields => fields.length > 0 && fields.every(field => checked.has(field.key));
    const rowFields = p => Object.values(p?.rows || {}).flatMap(row => row.fields);
    const errorBox = (box, error) => {
        box.hidden = false;
        box.textContent = [error.message, ...Object.values(error.errors || {}).flat()].filter(Boolean).join(' ');
    };
    async function api(url, method = 'GET', body) {
        const response = await fetch(url, {method, credentials:'same-origin', headers:{Accept:'application/json','Content-Type':'application/json',
            'X-CSRF-TOKEN':root.querySelector('meta[name="csrf-token"]').content}, ...(body ? {body:JSON.stringify(body)} : {})});
        let result;
        try { result = await response.json(); } catch { throw new Error('Could not read the server response. Your correction is retained. Refresh saved values before retrying.'); }
        if (!response.ok) { const error = new Error(result.message || 'Saving failed.'); error.errors = result.errors; throw error; }
        return result;
    }
    function paperCell(field, digits = false) {
        const done=checked.has(field.key), empty=field.value===null || field.value===undefined || field.value==='';
        let text=empty ? (field.empty_label || '\u2014') : field.value;
        if (!empty && field.type==='survey-date') text=displayDate(field.value);
        if (!empty && field.type==='date' && /^\d{4}-\d{2}-\d{2}$/.test(field.value)) text=field.value.split('-').reverse().join('/');
        if (!empty && field.type==='boolean') text=field.value ? 'Yes' : 'No';
        if (text==='__none__') text='None';
        if (field.path==='source_pdf_id') text=field.options?.[field.value] ?? text;
        const title=field.label+': '+(empty ? (field.empty_label || 'Not entered') : (field.options?.[field.value] ?? text));
        const value=digits && !empty ? `<span class="paper-digits">${String(text).split('').map(char=>`<span>${esc(char)}</span>`).join('')}</span>` : esc(text);
        return `<div class="paper-cell" data-checked="${done}" data-missing="${empty && !field.empty_label}">
            ${boot.can_correct && field.editable ? `<button type="button" class="paper-value" data-correct-key="${esc(field.key)}" title="Edit ${esc(title)}" aria-label="Edit ${esc(field.label)}" ${busy ? 'disabled' : ''}>${value}</button>` : `<span class="paper-value" title="${esc(title)}">${value}</span>`}
            <input type="checkbox" data-review-key="${esc(field.key)}" aria-label="Checked ${esc(field.label)}" title="Check ${esc(field.label)}" ${done ? 'checked' : ''} ${!boot.can_correct || busy ? 'disabled' : ''}>
        </div>`;
    }
    let cableView = 'pole';
    let cablePairIndex = null;

    const poleLabel = item => `Pair ${item.number}, E pole ${item.rows.E.data.waypoint_reference}`;
    function correctConnection(source, cableId, meter, removeCable = false) {
        const deleting = !cableId;
        const targetSelect = $('connection-target');
        targetSelect.disabled = removeCable;
        targetSelect.closest('label').hidden = removeCable;
        const start = source.rows.S?.data;
        const choices = state.pairs.filter(item => {
            if (item === source || !item.rows.E || !item.rows.S) return false;
            const end = item.rows.E.data;
            return !deleting || (start && (start.composite_identifier
                ? start.composite_identifier === end.composite_identifier
                : start.waypoint_reference === end.waypoint_reference && start.gpx_source_id === end.gpx_source_id));
        });
        const dialog = $('connection');
        $('connection-title').textContent = deleting ? 'Delete extra pole' : 'Move service cable';
        $('connection-detail').textContent = deleting
            ? `Remove ${poleLabel(source)} and its incoming S/E pair. All attached meters, customer counts and outgoing branches will move to the upstream pole. Check the PDF and GPX before confirming.`
            : `Move meter ${meter} from ${poleLabel(source)} with its customer. Consumer numbers will adjust to avoid duplicates.`;
        $('connection-target').innerHTML = '<option value="">Choose the correct E pole</option>' +
            choices.map(item => `<option value="${item.rows.E.id}">${esc(poleLabel(item))}</option>`).join('');
        $('connection-reason').value = '';
        $('connection-errors').hidden = choices.length > 0;
        $('connection-errors').textContent = deleting ? 'No upstream E pole matches this S point. Check the connection before deletion.' : 'No other complete E pole is available.';
        $('connection-save').disabled = !choices.length;
        $('connection-save').textContent = deleting ? 'Delete pole and reconnect' : 'Move cable';
        if (removeCable) {
            $('connection-title').textContent = 'Delete service cable ' + meter.slice(-3);
            $('connection-detail').textContent = `Delete meter ${meter} and its service cable from ${poleLabel(source)}? Check the consumer totals after deletion.`;
            $('connection-errors').hidden = true;
            $('connection-save').disabled = false;
            $('connection-save').textContent = 'Delete cable ' + meter.slice(-3);
        }
        $('connection-form').onsubmit = async event => {
            event.preventDefault();
            if (busy) return;
            const target = removeCable ? source.rows.E.id : Number(targetSelect.value);
            const change = removeCable ? {action:'delete_cable', cable_id:cableId} : {
                action: deleting ? 'delete' : 'move', source_id:source.rows.E.id, target_id:target,
                ...(cableId ? {cable_id:cableId} : {})
            };
            busy = true;
            $('connection-save').disabled = true;
            $('connection-cancel').disabled = true;
            try {
                state = await api(boot.connections_url, 'POST', {
                    ...change, revision: state.revision, correction_reason: $('connection-reason').value
                });
                pairIndex = state.pairs.findIndex(item => item.rows.E?.id === target);
                cablePairIndex = pairIndex;
                cableView = 'pole';
                dialog.close();
                $('message').textContent = removeCable ? 'Service cable deleted. Recheck the pole counts and transformer.' : 'Connections saved. Review the transformer again before approval.';
            } catch (error) {
                errorBox($('connection-errors'), error);
            } finally {
                busy = false;
                $('connection-save').disabled = false;
                $('connection-cancel').disabled = false;
                render();
            }
        };
        dialog.oncancel = event => { if (busy) event.preventDefault(); };
        $('connection-cancel').onclick = () => dialog.close();
        dialog.showModal();
    }

    function addConnection(source, action) {
        const pole = action === 'add_pole';
        const end = source.rows.E;
        const options = state.connection_options;
        const dialog = $('addition');
        const form = $('addition-form');
        const field = path => end.fields.find(item => item.path === path);
        const select = (name, label, items, value = '', required = true) =>
            `<label>${esc(label)}<select name="${name}" ${required ? 'required' : ''}>
            <option value="">${required ? 'Choose' : 'Not recorded'}</option>
            ${Object.entries(items).map(([key, text]) => `<option value="${esc(key)}" ${String(key) === String(value) ? 'selected' : ''}>${esc(text)}</option>`).join('')}</select></label>`;
        const input = (name, label, value = '', attrs = '') =>
            `<label>${esc(label)}<input name="${name}" value="${esc(value)}" ${attrs}></label>`;
        const gpx = field('gpx_source_id')?.options ?? {};
        const points = options.points.filter(point => {
            const sameFile = String(point.source_file_id) === String(end.data.gpx_source_id);
            if (!pole && !sameFile) return false;
            return !sameFile || String(point.name) !== String(end.data.waypoint_reference);
        });
        const pointName = pole ? 'pole_waypoint_id' : 'meter_waypoint_id';
        const codes = options.conductors;
        const pdf = field('source_pdf_id').options;
        const samePdf = String(sourceId) === String(end.data.source_pdf_id);
        const page = pole || samePdf ? sourcePage : end.data.source_page;
        const pointLabel = point => `${point.name} | ${gpx[point.source_file_id] ?? point.source_file_id} | ${point.latitude}, ${point.longitude}`;
        $('addition-title').textContent = pole ? 'Add pole' : 'Add service cable';
        $('addition-origin').textContent = `${pole ? 'Starting pole' : 'Connected to'}: ${poleLabel(source)}`;
        $('addition-errors').hidden = true;
        if (!pole) {
            $('addition-origin').textContent += ' | PDF: ' + (pdf[end.data.source_pdf_id] || 'Missing on E row');
        }
        $('addition-reason').value = '';
        $('addition-save').textContent = pole ? 'Save connected pole' : 'Save service cable';
        $('addition-fields').innerHTML = `
            <label>Find GPS number<input type="search" inputmode="numeric" maxlength="3" placeholder="3 digits" data-filter-point></label>
            <label style="grid-column:span 2">${pole ? 'New E pole' : 'Meter'} GPX waypoint<select name="${pointName}" required></select></label>
            ${pole ? `
                ${input('group_number','Survey group',end.data.group_number,'required pattern="[0-9]{2}" maxlength="2"')}
                ${input('row_date','Survey date',end.data.row_date,'required type="date"')}
                ${select('source_pdf_id','Survey PDF',pdf,sourceId || end.data.source_pdf_id)}` : ''}
            ${input('source_page','PDF page',page || end.data.source_page,'type="number" min="1" required')}
            ${pole ? `
                <h3 class="verification-editor-group">New pole and connecting span</h3>
                ${select('equipment_type','Type',field('equipment_type').options,end.data.equipment_type)}
                ${select('pole_class','Pole class',field('pole_class').options,end.data.pole_class)}
                ${input('pole_height','Pole height (ft)',field('pole_height').value,'required type="number" min="30" step="any"')}
                ${['R','Y','B','N'].map(key => {
                    const path = 'conductors.' + key;
                    const item = source.rows.S.fields.find(f => f.path === path);
                    return select('conductors.' + key, key === 'N' ? 'Neutral' : key + ' conductor', item.options, item.value);
                }).join('')}
                <label><input name="intersection" type="checkbox"> Intersection</label>
                <div style="display:contents" data-pdf-rows></div>
            ` : `
                ${select('category','Customer category',options.consumers)}
                ${input('consumer_number','Consumer number at this pole',1,'type="number" min="1" required')}
                ${select('phase','Recorded phase',Object.fromEntries(['R','Y','B','RY','RB','YB','RYB'].map(key=>[key,key])))}
                ${select('conductor_code','Cable library code',Object.fromEntries(codes.map(code=>[code,code])),'',false)}
                ${input('meter_number','Meter number')}
                ${input('consumer_reference','Consumer reference')}
                ${input('source_row','PDF row')}
                ${input('measured_length_m','Measured length (m)','','type="number" min="0.001" step="any"')}
                ${input('length_evidence','Length evidence')}
                ${input('remarks','Remarks')}
                <label><input name="phase_exception" type="checkbox"> Three-phase supply exception</label>
                ${input('phase_exception_reason','Supply exception reason')}
                <p class="verification-editor-group">Use a customer number within the saved count. If another customer is missing, update the count in Correct E first. Blank counts follow the saved cables.</p>
            `}`;
        const control = name => form.elements.namedItem(name);
        const filter = form.querySelector('[data-filter-point]');
        function refreshPoints() {
            const matches = points.filter(point => String(point.name).includes(filter.value.trim()));
            const list = control(pointName);
            list.innerHTML = (matches.length ? '<option value="">Choose a GPX waypoint</option>' : '<option value="">No matching GPX waypoint</option>') +
                matches.map(point => `<option value="${point.id}">${esc(pointLabel(point))}</option>`).join('');
            if (matches.length === 1 && filter.value.length === 3) list.value = matches[0].id;
            list.setCustomValidity(matches.length ? '' : 'Check the three-digit GPS number and uploaded GPX source.');
        }
        filter.oninput = refreshPoints;
        refreshPoints();
        if (pole) {
            const progress = () => {
                const rows = options.pdf_rows.filter(row => row.source_file_id == control('source_pdf_id').value && row.page == control('source_page').value);
                const available = Object.fromEntries(rows.map(row => [row.id, 'PDF row ' + row.row_number]));
                form.querySelector('[data-pdf-rows]').innerHTML = rows.length
                    ? select('start_pdf_row','S row',available) + select('end_pdf_row','E row',available) : '';
            };
            control('source_pdf_id').onchange = control('source_page').oninput = progress;
            progress();
        } else {
            control('category').onchange = () => {
                const used = new Set();
                for (const item of end.fields.filter(f => f.group === 'Service cables' && f.path.endsWith('.category') && f.value === control('category').value)) {
                    const number = end.fields.find(f => f.path === item.path.replace(/category$/, 'consumer_number'));
                    used.add(Number(number?.value));
                }
                let next = 1;
                while (used.has(next)) next++;
                control('consumer_number').value = next;
            };
        }
        form.onsubmit = async event => {
            event.preventDefault();
            if (busy) return;
            const body = {action, entry_row_id:end.id, revision:state.revision, correction_reason:$('addition-reason').value};
            for (const element of form.elements) {
                if (element.name) setPath(body, element.name, element.type === 'checkbox' ? element.checked : (element.value || null));
            }
            busy = true;
            $('addition-save').disabled = $('addition-cancel').disabled = true;
            try {
                const updated = await api(boot.connections_url, 'POST', body);
                pairIndex = pole ? updated.pairs.findIndex(item => item.rows.E && !state.pairs.some(old => old.rows.E?.id === item.rows.E.id))
                    : updated.pairs.findIndex(item => item.rows.E?.id === end.id);
                state = updated;
                if (pairIndex < 0) pairIndex = 0;
                cablePairIndex = pairIndex;
                cableView = 'pole';
                dialog.close();
                if (pole) showPage(pair()?.rows.E);
                $('message').textContent = (pole ? 'Connected pole saved.' : 'Service cable saved.') + ' Recheck the transformer before approval.';
            } catch (error) {
                errorBox($('addition-errors'),error);
            } finally {
                busy = false;
                $('addition-save').disabled = $('addition-cancel').disabled = false;
                render();
            }
        };
        dialog.oncancel = event => { if (busy) event.preventDefault(); };
        $('addition-cancel').onclick = () => dialog.close();
        dialog.showModal();
    }

    function cableTable({row, pair}) {
        const cables = new Map();
        for (const field of row.fields) {
            if (field.group !== 'Service cables') continue;
            const [, id, path] = field.path.split('.');
            if (!cables.has(id)) cables.set(id, new Map());
            cables.get(id).set(path, field);
        }
        if (cableView === 'page') {
            for (const [id, fields] of cables) {
                if (!sourceId || String(fields.get('source_pdf_id')?.value) !== String(sourceId)
                    || Number(fields.get('source_page')?.value) !== Number(sourcePage)) {
                    cables.delete(id);
                }
            }
        }
        if (!cables.size) return '';
        const columns = [
            ['Meter waypoint', 'composite_identifier'],
            ['Consumer', 'consumer_number', 'category'],
            ['Connection', 'phase', 'conductor_code'],
            ['Identifiers', 'consumer_reference', 'meter_number'],
            ['Length', 'measured_length_m', 'length_evidence'],
            ['PDF', 'source_pdf_id', 'source_page', 'source_row'],
            ['Location', 'latitude', 'longitude'],
            ['Remarks', 'remarks']
        ];
        if ([...cables.values()].some(fields => fields.has('phase_exception'))) {
            columns.push(['Supply exception', 'phase_exception', 'phase_exception_reason']);
        }
        const rows = [...cables.entries()].map(([id, fields]) => {
            const cells = columns.map(([, ...paths], index) => {
                const values = paths.map(path => fields.get(path)).filter(Boolean).map(field => {
                    const label = field.label.replace(/^Meter \S+ /, '');
                    return `<div class="cable-field"><span>${esc(label)}</span>${paperCell(field)}</div>`;
                });
                if (index === 0 && boot.connections_url) {
                    const meter = fields.get('composite_identifier')?.value;
                    const waypoint = String(meter ?? '').slice(-3);
                    if (fields.get('composite_identifier')?.editable && boot.can_correct) {
                        values.push(`<button type="button" class="btn btn-sm btn-light" data-edit-meter="${esc(id)}" ${busy ? 'disabled' : ''}>Edit cable ${esc(waypoint)}</button>`);
                    }
                    values.push(`<button type="button" class="btn btn-sm btn-primary" data-move-meter="${esc(id)}" data-source-end="${row.id}" data-meter-label="${esc(meter)}" ${busy ? 'disabled' : ''}>Move cable ${esc(waypoint)}</button>`);
                    if (boot.can_correct && fields.get('composite_identifier')?.editable) {
                        values.push(`<button type="button" class="btn btn-sm btn-danger" data-delete-meter="${esc(id)}" data-source-end="${row.id}" data-meter-label="${esc(meter)}" ${busy ? 'disabled' : ''}>Delete cable ${esc(waypoint)}</button>`);
                    }
                }
                return `<td>${values.join('')}</td>`;
            });
            return `<tr>${cells.join('')}</tr>`;
        });
        const pole = `Pair ${pair.number}, E pole ${esc(row.data.waypoint_reference)}`;
        return `<h4>${pole}</h4>
            <div class="cable-scroll" tabindex="0" role="region" aria-label="Service cables for ${pole}">
                <table class="cable-table" aria-label="${pole}">
                    <thead><tr>${columns.map(([label]) => `<th scope="col">${label}</th>`).join('')}</tr></thead>
                    <tbody>${rows.join('')}</tbody>
                </table>
            </div>`;
    }

    function renderCables() {
        const poles = state.pairs.map((pair, index) => ({pair, index, row: pair.rows.E}))
            .filter(({row}) => row?.fields.some(field => field.group === 'Service cables'));
        if (!poles.length) {
            const message = state.can_view_service_cables === false
                ? 'Your account does not have access to service cable records.'
                : boot.connections_url
                    ? 'Select a pair above and choose Add service cable to connect the first meter.'
                    : 'No service cable entries are saved against the E poles of this transformer. Check the selected transformer or return the survey for correction if cables are missing.';
            return `<section class="cable-review" id="verification-cable-list" tabindex="-1">
                <h3>Consumer service cables</h3><p>${message}</p></section>`;
        }

        const selected = poles.find(pole => pole.index === (cablePairIndex ?? pairIndex)) ?? poles[0];
        const byPage = cableView === 'page';
        const tables = byPage ? poles.map(cableTable).join('') : cableTable(selected);
        return `<section class="cable-review" id="verification-cable-list" tabindex="-1">
            <h3>Consumer service cables</h3>
            <div class="cable-filters">
                <label>Show <select data-cable-view>
                    <option value="pole" ${byPage ? '' : 'selected'}>All cables for this pole</option>
                    <option value="page" ${byPage ? 'selected' : ''}>Current PDF page</option>
                </select></label>
                ${byPage ? `<strong>PDF page ${esc(sourcePage)}</strong>` : `<label>Pole <select data-cable-pole>
                    ${poles.map(pole => `<option value="${pole.index}" ${pole === selected ? 'selected' : ''}>Pair ${pole.pair.number}, E pole ${esc(pole.row.data.waypoint_reference)}</option>`).join('')}
                </select></label>`}
            </div>
            <p>Check each cable against the PDF and GPX. ${boot.connections_url ? 'Choose Edit cable or click a value to correct the meter record. Use Move cable to change the starting pole.' : 'Return the survey for correction if a meter record needs changing.'}</p>
            ${tables || '<p>No cables recorded on this PDF page. Select “All cables for this pole” to review the full list.</p>'}
        </section>`;
    }

    function render() {
        checked = new Set(state.checked);
        if(pairIndex >= state.pairs.length) pairIndex = Math.max(0,state.pairs.length - 1);
        $('header-values').innerHTML = paperHeader(state.header.fields, paperCell);
        const headerCount = state.header.fields.filter(field=>checked.has(field.key)).length;
        $('header-progress').textContent = `${headerCount} / ${state.header.fields.length} checked`;
        $('progress').textContent = `${checked.size} / ${state.total} values checked`;
        $('check-header').disabled = busy || !boot.can_correct;
        $('edit-header').disabled = busy || !boot.can_correct;
        $('pair').innerHTML = state.pairs.map((p,index)=>`<option value="${index}" ${index===pairIndex ? 'selected' : ''}>Pair ${p.number}${complete(rowFields(p)) ? ' — checked' : ''}</option>`).join('');
        $('previous').disabled = busy || pairIndex <= 0;
        $('next').disabled = busy || pairIndex >= state.pairs.length - 1;
        $('next-unchecked').disabled = busy || state.pairs.every(p=>complete(rowFields(p)));
        $('empty').hidden = state.pairs.length > 0;
        $('row-tools').innerHTML = ['S','E'].map(designation => {
            const row = pair()?.rows[designation];
            if(!row)return `<div><strong>${designation}</strong><span>Row not entered</span></div>`;
            return `<div><strong>${designation} values</strong><button type="button" class="btn btn-sm btn-light" data-review-page="${designation}">Show PDF page ${esc(row.data.source_page || '')}</button><button type="button" class="btn btn-sm btn-light" data-check-row="${designation}" ${!boot.can_correct || busy ? 'disabled' : ''}>Check ${designation} values</button><button type="button" class="btn btn-sm btn-light" data-edit-row="${designation}" ${!boot.can_correct || busy ? 'disabled' : ''}>Edit ${designation} pole ${esc(row.data.waypoint_reference)}</button></div>`;
        }).join('');
        if (boot.connections_url && state.connection_options && pair()?.rows.E && pair().rows.S) {
            $('row-tools').innerHTML += `<div class="verification-tools">
                <button type="button" class="btn btn-sm btn-primary" data-add-connection="add_pole" ${busy ? 'disabled' : ''}>Add pole</button>
                ${state.can_view_service_cables ? `<button type="button" class="btn btn-sm btn-primary" data-add-connection="add_cable" ${busy ? 'disabled' : ''}>Add service cable</button>` : ''}
            </div>`;
        }
        if (boot.connections_url && pair()?.rows.E && pair().rows.S && pair().number > Math.min(...state.pairs.map(item => item.number))) {
            $('row-tools').innerHTML += `<button type="button" class="btn btn-sm btn-danger" data-delete-pole="${pair().rows.E.id}" ${busy ? 'disabled' : ''}>Delete extra pole ${esc(pair().rows.E.data.waypoint_reference)}</button>`;
        }
        const sheet=paperRows(state.pairs, sourceId, sourcePage, paperCell, pairIndex);
        $('values').innerHTML=sheet.html;
        const sourceName=state.header.fields.find(field=>field.path==='source_pdf_id')?.options?.[sourceId] || 'Survey PDF';
        $('sheet-page').textContent=`${sourceName} | PDF page ${sourcePage} | ${sheet.rows.length} saved S/E rows. Rows follow the paper form order.`;
        $('empty').hidden=sheet.rows.length>0;
        $('empty').textContent='No S/E rows for this transformer have been entered on the displayed PDF page.';
        $('sheet-references').innerHTML=`<details><summary>Source references for the displayed rows</summary>${sheet.rows.map(({row,pair})=>`<div class="paper-source-reference"><strong>Pair ${pair.number} ${row.designation}</strong>${row.fields.filter(field=>['source_pdf_id','source_page','source_row','gpx_source_id'].includes(field.path)).map(field=>`<span><small>${esc(field.label)}</small>${paperCell(field)}</span>`).join('')}</div>`).join('')}</details>`;
        const registryFields = state.header.fields.filter(field => field.group === 'Reference verification');
        if(registryFields.length) $('sheet-references').innerHTML += `<section><h3>Transformer reference verification</h3><div class="entry-fields">${registryFields.map(field => `<div><small>${esc(field.label)}</small>${paperCell(field)}</div>`).join('')}</div></section>`;
        $('sheet-references').insertAdjacentHTML('beforeend', renderCables());
        for(const designation of ['S','E']) {
            const row = pair()?.rows[designation];
            $(designation.toLowerCase()+'-page').textContent = row ? `PDF page ${row.data.source_page || 'not recorded'}` : 'Row not entered';
        }
        const current = rowFields(pair());
        $('pair-progress').textContent = current.length ? `${current.filter(field=>checked.has(field.key)).length} / ${current.length} checked` : '';
        root.querySelectorAll('input[name="revision"]').forEach(input=>input.value=state.revision);
        if (state.transformer_approvals) {
            const approvals = state.transformer_approvals;
            const selected = approvals.items[state.transformer_id];
            root.querySelectorAll('[data-transformer-approval-count]').forEach(label=>label.textContent=`${approvals.approved} of ${approvals.total} transformers approved`);
            root.querySelectorAll('[data-transformer-approval-status]').forEach(label=>label.textContent=selected?.approved ? 'Approved' : 'Pending approval');
            root.querySelectorAll('[data-transformer-approval-label]').forEach(label=>label.textContent=approvals.items[label.dataset.transformerApprovalLabel]?.approved ? 'Approved' : 'Pending approval');
            root.querySelectorAll('[data-transformer-approval-button]').forEach(button=>button.disabled=busy || !selected || selected.approved || Boolean(state.issues?.length));
            root.querySelectorAll('[data-approved-transformer-generation]').forEach(section=>section.hidden=!selected?.approved || !selected.revision_id);
        }
        const issues = $('data-issues');
        if(issues){issues.hidden=!state.issues?.length;issues.innerHTML=(state.issues || []).length ? '<strong>Values needing correction</strong><ul>'+state.issues.map(issue=>`<li>${esc(issue.message)}</li>`).join('')+'</ul>' : '';}
    }
    async function mark(fields, value, hide = false) {
        if(busy || !boot.can_correct || !fields.length)return;
        busy = true; $('errors').hidden = true; render();
        try {
            state = {...state, ...await api(boot.check_url,'POST',{revision:state.revision,fields:fields.map(({key,hash})=>({key,hash})),checked:value})};
            $('message').textContent = 'Verification checks saved.';
            if(hide || (fields.some(field=>field.key.startsWith('header.')) && state.header.fields.every(field=>state.checked.includes(field.key)))) $('header').open = false;
        } catch(error) {errorBox($('errors'),error);} finally {busy=false;render();}
    }
    function showPage(row) {
        if(!row || !row.data.source_page)return;
        const url = boot.source_urls[row.data.source_pdf_id];
        if(!url)return;
        root.dispatchEvent(new window.CustomEvent('verification:pdf-page',{detail:{url,page:row.data.source_page}}));
    }
    function inputFor(field) {
        const value = field.type === 'survey-date' ? displayDate(field.value) : field.value ?? '';
        const parts = field.path.split('.'), name = parts.shift()+parts.map(part=>`[${part}]`).join('');
        const attributes = `name="${esc(name)}" data-edit-path="${esc(field.path)}" aria-label="${esc(field.label)}"`;
        if(field.type==='capacity' || field.type==='height') {
            const options=field.type==='height' ? ['31','36'] : ['5','10','15','25','37.5','50','63','75','100','125','160','200','250','315','400','500','630','750','800','1000','1250','1500','1600','2000','2500','3150','5000','6300','10000','12500','16000','20000','25000'];
            const text=String(value ?? ''), standard=options.find(option=>Number(option)===Number(text));
            return `<input type="search" data-measurement-search placeholder="Search options" aria-label="Search ${esc(field.label)}"><select ${attributes} data-measurement-type="${field.type}" required><option value="">Choose ${field.type==='height' ? 'height (ft)' : 'capacity (kVA)'}</option>${options.map(option=>`<option value="${option}" ${option===standard ? 'selected' : ''}>${option} ${field.type==='height' ? 'ft' : 'kVA'}</option>`).join('')}<option value="__custom__" ${text && !standard ? 'selected' : ''}>Other / Custom Value</option></select><input type="number" min="0.001" max="${field.type==='height' ? 10000 : 1000000}" step="any" data-measurement-custom value="${text && !standard ? esc(text) : ''}" placeholder="Enter ${field.type==='height' ? 'height in ft' : 'capacity in kVA'}" aria-label="Custom ${esc(field.label)}" ${text && !standard ? 'required' : 'hidden'}>`;
        }
        if(field.type==='select') {
            const options = {...field.options};
            if(value!=='' && !Object.hasOwn(options,value))options[value]=String(value);
            return `<select ${attributes}><option value="">Not entered</option>${Object.entries(options).map(([key,label])=>`<option value="${esc(key)}" ${String(key)===String(value) ? 'selected' : ''}>${esc(label)}</option>`).join('')}</select>`;
        }
        if (field.type === 'textarea') return `<textarea ${attributes} maxlength="4000" rows="3">${esc(value)}</textarea>`;
        if(field.type==='boolean')return `<input ${attributes} type="checkbox" ${value ? 'checked' : ''}>`;
        const limits = field.type==='number' ? `min="${field.path==='capacity_kva' ? '.001' : 0}" max="${field.path==='pole_height' ? 200 : 1000000}" step="${field.path.startsWith('consumers.') || field.path==='source_page' ? 1 : 'any'}"` : 'maxlength="500"';
        return `<input ${attributes} type="${field.type==='number' ? 'number' : field.type==='date' ? 'date' : 'text'}" value="${esc(value)}" ${limits} ${field.type==='survey-date' ? 'inputmode="numeric" maxlength="6" pattern="[0-9]{6}" placeholder="131222"' : ''}>`;
    }
    function pvFields(records) {
        return records.map((pv,index)=>`<div class="verification-pv-editor"><h3>PV record ${index+1}</h3>${[['reference','Consumer reference'],['service_load_kw','Service load (kW)'],['installed_capacity_kw','Solar capacity (kW)'],['meter_number','Meter Number'],['remarks','Remarks']].map(([key,label])=>`<label>${label}${inputFor({path:`pv_details.${index}.${key}`,label,value:pv[key],type:key.endsWith('_kw') ? 'number' : 'text'})}</label>`).join('')}<button type="button" class="btn btn-sm btn-light" data-remove-pv="${index}">Remove PV record</button></div>`).join('');
    }
    function editCable(row, field) {
        if (!boot.connections_url || !boot.can_correct || busy) return;
        const [, id, key] = field.path.split('.');
        const {points, consumers, conductors} = state.connection_options;
        const choices = values => Object.fromEntries(values.map(value => [value, value]));
        const options = {
            category: consumers,
            phase: choices(['R','Y','B','RY','RB','YB','RYB']),
            conductor_code: choices(conductors),
            composite_identifier: Object.fromEntries(points
                .filter(point => String(point.source_file_id) === String(row.data.gpx_source_id)
                    && String(point.name) !== String(row.data.waypoint_reference))
                .map(point => [point.id, `${point.name} (${point.latitude}, ${point.longitude})`]))
        };
        const fields = row.fields.filter(item => item.path.startsWith(`service_cables.${id}.`));
        const meter = fields.find(item => item.path.endsWith('.composite_identifier'));
        if (!meter?.editable) return;
        const inputs = fields.filter(item => item.editable && !item.path.endsWith('.phase_exception_reason')).map(item => {
            const name = item.path.split('.').pop();
            const waypoint = name === 'composite_identifier';
            const path = waypoint ? 'meter_waypoint_id' : name;
            const value = waypoint ? meter.meter_waypoint_id : item.value;
            const label = item.label.replace(/^Meter \S+ /, '');
            let type = 'text';
            if (options[name]) type = 'select';
            if (['consumer_number', 'source_page', 'measured_length_m'].includes(name)) type = 'number';
            if (['remarks', 'length_evidence'].includes(name)) type = 'textarea';
            return `<label>${esc(label)}${inputFor({path, value, label, type, options:options[name]})}</label>`;
        });
        editing = {cableId: id};
        $('editor-title').textContent = 'Edit service cable ' + meter.value + ' - E pole ' + row.data.waypoint_reference;
        $('correction-reason').value = '';
        $('editor-errors').hidden = true;
        $('editor-fields').innerHTML = inputs.join('') + `
            <label><input type="checkbox" data-edit-path="phase_exception" ${meter.phase_exception ? 'checked' : ''}> Allow three-phase consumer on one or two phases (equal load allocation)</label>
            <label>Supply exception reason<textarea maxlength="4000" data-edit-path="phase_exception_reason">${esc(meter.phase_exception_reason)}</textarea></label>
            <label style="grid-column:1/-1">Route points in order (latitude, longitude, optional waypoint per line)
                <textarea rows="5" data-edit-path="route_points">${esc(routeText(meter.route_points))}</textarea>
            </label>`;
        const control = path => $('editor-fields').querySelector(`[data-edit-path="${path}"]`);
        for (const path of ['meter_waypoint_id','category','consumer_number','phase','source_page']) {
            if (control(path)) control(path).required = true;
        }
        if (control('consumer_number')) control('consumer_number').min = '1';
        if (control('source_page')) control('source_page').min = '1';
        const exception = control('phase_exception');
        const reason = control('phase_exception_reason');
        const updateException = () => {
            reason.closest('label').hidden = !exception.checked;
            reason.required = exception.checked;
        };
        exception.addEventListener('change', updateException);
        updateException();
        $('editor').showModal();
        control(key === 'composite_identifier' ? 'meter_waypoint_id' : key)?.focus();
    }
    function edit(row = null, focusPath = null) {
        if(!boot.can_correct || busy)return;
        editing = row ? {row,fields:row.fields.filter(field=>field.group!=='PV' && field.group!=='Service cables'),pv:structuredClone(row.data.pv_details || [])} : {fields:state.header.fields};
        $('editor-title').textContent = row ? `Correct pair ${state.pairs.find(pair=>Object.values(pair.rows).some(saved=>saved.id===row.id))?.number} ${row.designation}` : 'Correct transformer header';
        $('correction-reason').value='';$('editor-errors').hidden=true;
        let group = '';
        $('editor-fields').innerHTML = editing.fields.filter(field=>field.editable).map(field=>{
            const heading = group!==field.group ? `<h3 class="verification-editor-group">${esc(field.group)}</h3>` : '';group=field.group;
            return heading+`<label>${esc(field.label)}${inputFor(field)}</label>`;
        }).join('')+(row ? `<div id="verification-pv-fields" style="display:contents">${pvFields(editing.pv)}</div><button type="button" class="btn btn-light" id="verification-add-pv">Add PV record</button><p class="entry-phase-help" data-consumer-lock-note hidden></p>` : '');
        updateCorrectionPhases();
        $('editor-fields').querySelectorAll('[data-measurement-type]').forEach(select=>{
            const custom=select.closest('label').querySelector('[data-measurement-custom]');
            const sync=()=>{custom.hidden=select.value!=='__custom__';custom.required=select.value==='__custom__';if(select.value!=='__custom__')custom.value='';};
            select.addEventListener('change',sync);sync();
        });
        const editorFields=$('editor-fields');
        if(!editorFields.dataset.searchBound)editorFields.addEventListener('input',event=>{
            const search=event.target.closest('[data-measurement-search]');if(!search)return;
            const select=search.parentElement.querySelector('select[data-measurement-type]');if(!select)return;
            for(const option of select.options)option.hidden=!!search.value && !option.selected && !option.text.toLowerCase().includes(search.value.toLowerCase());
        });
        editorFields.dataset.searchBound='true';
        $('editor').showModal();
        const input = [...$('editor-fields').querySelectorAll('[data-edit-path]')].find(input => input.dataset.editPath === focusPath);
        if (input) {
            input.closest('label')?.classList.add('verification-edit-target');
            input.focus();
            input.scrollIntoView?.({block:'center'});
        }
    }
    function setPath(object,path,value) {
        const keys=path.split('.');let target=object;
        for(let i=0;i<keys.length-1;i++)target=target[keys[i]] ??= /^\d+$/.test(keys[i+1]) ? [] : {};
        target[keys.at(-1)]=value;
    }
    function readInputs(target, scope=$('editor-fields')) {
        scope.querySelectorAll('[data-edit-path]').forEach(input=>{
            const custom=input.dataset.measurementType && input.value==='__custom__' ? input.closest('label').querySelector('[data-measurement-custom]') : null;
            let value=custom ? (custom.value==='' ? null : Number(custom.value)) : input.type==='checkbox' ? input.checked : input.type==='number' || input.dataset.measurementType ? (input.value==='' || input.value==='__custom__' ? null : Number(input.value)) : (input.value || null);
            if(input.dataset.editPath==='row_date')value=isoDate(input.value,state.entry_settings.two_digit_year_start) || null;
            setPath(target,input.dataset.editPath,value);
        });
        return target;
    }
    const savedRows = () => state.pairs.flatMap(pair => Object.values(pair.rows).map(row => row.data));
    function updateCorrectionPhases() {
        if (!editing?.row) {
            $('edit-form').querySelectorAll('[data-phase-consistency-summary]').forEach(note=>note.remove());
            return;
        }
        const body = readInputs(structuredClone(editing.row.data));
        updatePhaseFields($('edit-form'),body,savedRows(),state.header?.title || boot.transformer_code || '(unrecorded)',!busy);
    }
    $('edit-form').addEventListener('input',updateCorrectionPhases);
    $('edit-form').addEventListener('change',updateCorrectionPhases);
    $('edit-form').addEventListener('submit',async event=>{
        event.preventDefault();if(busy || !editing)return;
        $('editor-errors').hidden=true;
        if(!$('edit-form').checkValidity()){$('edit-form').reportValidity();return;}
        const initial = editing.row ? structuredClone(editing.row.data) : {};
        if (!editing.row && !editing.cableId) initial.header = {};
        if(editing.row)initial.pv_details=[];
        const body=readInputs(initial);
        if(editing.row) {
            const errors=phaseEntryState(body,savedRows(),state.header?.title || '(unrecorded)').errors;
            if(Object.keys(errors).length){updateCorrectionPhases();errorBox($('editor-errors'),{message:'Correction not saved. Resolve the highlighted survey fields.',errors});return;}
        }
        body.revision=state.revision;body.correction_reason=$('correction-reason').value;
        if(editing.row){body.inheritance={};body.manually_verified=false;body.pole_height_unit='ft';body.save_uuid=crypto.randomUUID();delete body.composite_identifier;}
        busy=true;$('save-correction').disabled=true;$('cancel-correction').disabled=true;
        try {
            if (editing.cableId) {
                body.route_points = parseServiceCableRoute(body.route_points);
                if (!body.phase_exception) body.phase_exception_reason = null;
                state = await api(boot.connections_url, 'POST', {
                    ...body, action: 'edit_cable', cable_id: editing.cableId
                });
                checked = new Set(state.checked);
                $('editor').close();
                editing = null;
                $('message').textContent = 'Service cable corrected. Check the updated values again.';
                return;
            }
            await api(editing.row ? boot.row_url+editing.row.id : boot.header_url,'PUT',body);
            state=await api(boot.state_url);checked=new Set(state.checked);
            $('editor').close();editing=null;$('message').textContent='Correction saved. Check the updated values again.';
            if(!body.client_uuid)$('header').open=true;
            render();
        } catch(error) {errorBox($('editor-errors'),error);} finally {busy=false;$('save-correction').disabled=false;$('cancel-correction').disabled=false;render();}
    });
    $('workspace').addEventListener('change',event=>{
        if (event.target.matches('[data-cable-view], [data-cable-pole]')) {
            if (event.target.matches('[data-cable-view]')) cableView = event.target.value;
            else cablePairIndex = Number(event.target.value);
            event.target.closest('.cable-review').outerHTML = renderCables();
            return;
        }
        const key=event.target.dataset.reviewKey;
        if(key){const field=allFields().find(field=>field.key===key);if(field)mark([field],event.target.checked);}
    });
    $('workspace').addEventListener('click',event=>{
        const add = event.target.closest('[data-add-connection]');
        if (add && boot.connections_url && !busy) {
            addConnection(pair(), add.dataset.addConnection);
            return;
        }
        const editMeter = event.target.closest('[data-edit-meter]');
        if (editMeter) {
            const path = 'service_cables.' + editMeter.dataset.editMeter + '.composite_identifier';
            const row = state.pairs.map(pair => pair.rows.E).find(end => end?.fields.some(field => field.path === path));
            if (row) editCable(row, row.fields.find(field => field.path === path));
            return;
        }
        const connection = event.target.closest('[data-delete-pole], [data-move-meter], [data-delete-meter]');
        if (connection && boot.connections_url && !busy) {
            const {deletePole, sourceEnd, moveMeter, deleteMeter, meterLabel} = connection.dataset;
            const source = state.pairs.find(item => item.rows.E?.id === Number(deletePole || sourceEnd));
            if (source) correctConnection(source, moveMeter || deleteMeter, meterLabel, Boolean(deleteMeter));
            return;
        }
        const selected=event.target.closest('[data-select-pair]');
        if(selected && !busy){pairIndex=Number(selected.dataset.selectPair);cablePairIndex=null;render();return;}
        const correction = event.target.closest('[data-correct-key]');
        if (correction) {
            const key = correction.dataset.correctKey;
            const field = allFields().find(field => field.key === key);
            if (field?.editable) {
                const row = state.pairs.flatMap(pair => Object.values(pair.rows)).find(row => row.fields.some(field => field.key === key));
                if (field.group === 'Service cables') editCable(row, field);
                else edit(row || null, field.path);
            }
            return;
        }
        const markButton=event.target.closest('[data-check-row]'), editButton=event.target.closest('[data-edit-row]'), pageButton=event.target.closest('[data-review-page]');
        if(markButton)mark(pair().rows[markButton.dataset.checkRow].fields,true);
        if(editButton)edit(pair().rows[editButton.dataset.editRow]);
        if(pageButton)showPage(pair().rows[pageButton.dataset.reviewPage]);
        if(event.target.closest('#verification-add-pv')){
            const current=readInputs({});editing.pv=current.pv_details || [];editing.pv.push({reference:'',service_load_kw:null,installed_capacity_kw:null,meter_number:'',remarks:''});
            $('pv-fields').innerHTML=pvFields(editing.pv);
        }
        const remove=event.target.closest('[data-remove-pv]');
        if(remove){const current=readInputs({});editing.pv=current.pv_details || [];editing.pv.splice(Number(remove.dataset.removePv),1);$('pv-fields').innerHTML=pvFields(editing.pv);}
    });
    function changePair(index){
        if(busy)return;
        pairIndex=index;
        cablePairIndex=null;
        const row=pair()?.rows.S || pair()?.rows.E;
        if(row){sourceId=row.data.source_pdf_id;sourcePage=row.data.source_page;}
        render();showPage(row);
    }
    root.addEventListener('verification:pdf-current',event=>{
        const id=Object.keys(boot.source_urls).find(id=>boot.source_urls[id]===event.detail?.url);
        if(id && (String(sourceId)!==String(id) || Number(sourcePage)!==Number(event.detail.page))){sourceId=id;sourcePage=event.detail.page;render();}
    });
    $('previous').addEventListener('click',()=>changePair(Math.max(0,pairIndex-1)));
    $('next').addEventListener('click',()=>changePair(Math.min(state.pairs.length-1,pairIndex+1)));
    $('pair').addEventListener('change',event=>changePair(Number(event.target.value)));
    $('next-unchecked').addEventListener('click',()=>{
        for(let offset=1;offset<=state.pairs.length;offset++){const index=(pairIndex+offset)%state.pairs.length;if(!complete(rowFields(state.pairs[index]))){changePair(index);break;}}
    });
    $('check-header').addEventListener('click',()=>mark(state.header.fields,true,true));
    $('hide-header').addEventListener('click',()=>$('header').open=false);
    $('edit-header').addEventListener('click',()=>edit());
    $('cancel-correction').addEventListener('click',()=>$('editor').close());
    $('editor').addEventListener('cancel',event=>{if(busy)event.preventDefault();});
    $('table').addEventListener('click',()=>{const legacy=root.getElementById('verification-legacy-data');if(legacy){legacy.hidden=!legacy.hidden;$('table').textContent=legacy.hidden ? 'Show full saved table' : 'Hide full saved table';}});
    $('refresh').addEventListener('click',async()=>{
        if(busy)return;busy=true;
        try {state=await api(boot.state_url);$('errors').hidden=true;$('message').textContent='Saved values and checks refreshed.';} catch(error){errorBox($('errors'),error);} finally {busy=false;render();}
    });
    $('cables')?.addEventListener('click', () => {
        cableView = 'pole';
        $('cable-list').outerHTML = renderCables();
        $('cable-list').focus({preventScroll: true});
        $('cable-list').scrollIntoView({block: 'start'});
    });
    render();
    if(complete(state.header.fields))$('header').open=false;
    const legacy=root.getElementById('verification-legacy-data');if(legacy)legacy.hidden=true;
    root.querySelectorAll('.entry-review-issues').forEach(element=>element.hidden=true);
    $('workspace').hidden=false;
}

if(typeof window!=='undefined' && window.mdbVerificationBoot)initializeVerification(window.mdbVerificationBoot);
