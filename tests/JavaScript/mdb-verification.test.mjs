import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {initializeVerification} from '../../public/js/mdb-verification.js';

test('transformer approval progress updates after a correction without changing another transformer', async () => {
    const {JSDOM} = await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const html = await fs.readFile('tmp/mdb-entry-qa/verifier-workspace.html', 'utf8');
    const dom = new JSDOM(html, {url: 'http://localhost/mdb-workflow/1/review', runScripts: 'outside-only'});
    const d = dom.window.document;
    dom.window.eval([...d.scripts].find(script => script.textContent.includes('window.mdbVerificationBoot')).textContent);
    const boot = dom.window.mdbVerificationBoot;
    const id = boot.transformer_id;
    const other = Number(id) + 1;
    boot.issues = [];
    boot.transformer_approvals = {approved: 1, total: 2, items: {[id]: {approved: true, revision_id: 100}, [other]: {approved: false}}};
    d.body.insertAdjacentHTML('beforeend', `<p data-transformer-approval-count></p><strong data-transformer-approval-status></strong><button data-transformer-approval-button></button><small data-transformer-approval-label="${id}"></small><small data-transformer-approval-label="${other}"></small><section data-approved-transformer-generation></section>`);
    Object.assign(globalThis, {window: dom.window, document: d});
    let server = structuredClone(boot);
    globalThis.fetch = async () => ({ok: true, json: async () => structuredClone(server)});
    initializeVerification(boot);
    assert.equal(d.querySelector('[data-transformer-approval-count]').textContent, '1 of 2 transformers approved');
    assert.equal(d.querySelector('[data-transformer-approval-button]').disabled, true);
    assert.equal(d.querySelector('[data-approved-transformer-generation]').hidden, false);
    server.transformer_approvals.approved = 0;
    server.transformer_approvals.items[id].approved = false;
    d.getElementById('verification-refresh').click();
    for (let i = 0; i < 10; i++) await new Promise(resolve => setImmediate(resolve));
    assert.equal(d.querySelector('[data-transformer-approval-count]').textContent, '0 of 2 transformers approved');
    assert.equal(d.querySelector('[data-transformer-approval-status]').textContent, 'Pending approval');
    assert.equal(d.querySelector('[data-transformer-approval-button]').disabled, false);
    assert.equal(d.querySelector('[data-approved-transformer-generation]').hidden, true);
    assert.equal(d.querySelector(`[data-transformer-approval-label="${other}"]`).textContent, 'Pending approval');
    dom.window.close(); delete globalThis.window; delete globalThis.document;
});

test('cables remain visible across PDF pages and filter by their own PDF and page', async () => {
    const {JSDOM} = await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const html = await fs.readFile('tmp/mdb-entry-qa/operator-review.html', 'utf8');
    const dom = new JSDOM(html, {url: 'http://localhost/mdb-workflow/1/review', runScripts: 'outside-only'});
    const d = dom.window.document;
    dom.window.eval([...d.scripts].find(script => script.textContent.includes('window.mdbVerificationBoot')).textContent);
    const boot = dom.window.mdbVerificationBoot;
    boot.source_urls = {10: 'first.pdf', 11: 'second.pdf'};
    d.getElementById('verification-table').insertAdjacentHTML('afterend', '<button type="button" id="verification-cables">Show service cables</button>');
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    const pole = boot.pairs[0].rows.E;
    pole.data.source_pdf_id = 10;
    pole.data.source_page = 1;
    for (const [id, pdf, page] of [[1,10,1], [2,10,2], [3,10,3], [4,11,2]]) {
        for (const [name, value] of Object.entries({source_pdf_id:pdf, source_page:page, composite_identifier:'WP'+id})) {
            const path = 'service_cables.'+id+'.'+name;
            pole.fields.push({path, label:name, value, key:path, group:'Service cables', editable:false});
        }
    }
    Object.assign(globalThis, {window: dom.window, document: d});
    initializeVerification(boot);
    const turn = (page, url = 'first.pdf') => d.dispatchEvent(new dom.window.CustomEvent('verification:pdf-current', {detail:{page,url}}));
    const rows = () => [...d.querySelectorAll('.cable-table tbody tr')].map(row => row.cells[0].querySelector('.paper-value').textContent);
    const setView = value => {
        const select = d.querySelector('[data-cable-view]');
        select.value = value;
        select.dispatchEvent(new dom.window.Event('change', {bubbles:true}));
    };
    turn(2);
    assert.equal(rows().length, 4);
    turn(3);
    assert.equal(rows().length, 4);
    setView('page');
    assert.deepEqual(rows(), ['WP3']);
    turn(2);
    assert.deepEqual(rows(), ['WP2']);
    turn(2, 'second.pdf');
    assert.deepEqual(rows(), ['WP4']);
    turn(4);
    assert.match(d.querySelector('.cable-review').textContent, /No cables recorded/);
    d.getElementById('verification-cables').click();
    assert.equal(d.activeElement.id, 'verification-cable-list');
    assert.equal(rows().length, 4);
    pole.fields = pole.fields.filter(field => field.group !== 'Service cables');
    turn(5);
    assert.match(d.querySelector('.cable-review').textContent, /No service cable entries/);
    boot.can_view_service_cables = false;
    turn(6);
    assert.match(d.querySelector('.cable-review').textContent, /does not have access/);
    dom.window.close();
});

test('entry operator can check a draft and the save-review form remains visible', async () => {
    const {JSDOM} = await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const html = await fs.readFile('tmp/mdb-entry-qa/operator-review.html', 'utf8');
    const dom = new JSDOM(html, {url: 'http://localhost/mdb-workflow/1/review', runScripts: 'outside-only'});
    const d = dom.window.document;
    dom.window.eval([...d.scripts].find(script => script.textContent.includes('window.mdbVerificationBoot')).textContent);
    const boot = dom.window.mdbVerificationBoot;
    boot.pairs[0].rows.E.fields.push({path:'service_cables.1.composite_identifier',label:'Meter waypoint',value:'02081026026',
        key:'row.meter.composite_identifier',hash:'meter-check',group:'Service cables',editable:false});
    for (const [id, phase] of [[1, 'R'], [2, 'Y']]) {
        boot.pairs[0].rows.E.fields.push({path:`service_cables.${id}.phase`, label:`Meter ${id} Recorded phase`,
            value:phase, key:`row.meter.${id}.phase`, hash:'meter-check', group:'Service cables', editable:false});
    }
    assert.equal(boot.can_correct, true);
    assert.match(boot.header_url, /\/entry-headers\//);
    assert.match(boot.row_url, /\/transformers\/\d+\/rows\/$/);
    Object.assign(globalThis, {window: dom.window, document: d});
    let posted;
    globalThis.fetch = async (url, options) => {
        posted = JSON.parse(options.body);
        return {ok: true, json: async () => ({revision: boot.revision, checked: posted.fields.map(field => field.key)})};
    };
    initializeVerification(boot);
    assert.match(d.getElementById('verification-sheet-references').textContent,/02081026026/);
    const cables = d.querySelectorAll('.cable-table tbody tr');
    assert.equal(cables.length, 2);
    assert.equal(cables[0].querySelectorAll('[data-review-key]').length, 2);
    assert.equal(cables[1].querySelector('[data-review-key]').dataset.reviewKey, 'row.meter.2.phase');
    const confirmation = d.getElementById('operator-review-confirmation');
    assert.ok(confirmation.querySelector('[name="confirmed"]'));
    assert.equal(confirmation.closest('[hidden]'), null);
    assert.equal(d.getElementById('verification-legacy-data').hidden, true);
    const check = d.querySelector('[data-review-key]');
    assert.equal(check.disabled, false);
    check.checked = true;
    check.dispatchEvent(new dom.window.Event('change', {bubbles: true}));
    for (let i = 0; i < 5; i++) await new Promise(resolve => setImmediate(resolve));
    assert.equal(posted.checked, true);
    assert.equal(d.querySelector('[data-review-key]').checked, true);
    assert.equal(d.getElementById('verification-edit-header').disabled, false);
    dom.window.close(); delete globalThis.window; delete globalThis.document;
});

test('verifier checks values, collapses the checked header, opens row PDF pages and corrects saved data',async()=>{
    const {JSDOM}=await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const html=await fs.readFile('tmp/mdb-entry-qa/verifier-workspace.html','utf8');
    const dom=new JSDOM(html,{url:'http://localhost/mdb-workflow/1/review',runScripts:'outside-only'});
    const d=dom.window.document, $=name=>d.getElementById('verification-'+name);
    dom.window.eval([...d.scripts].find(script=>script.textContent.includes('window.mdbVerificationBoot')).textContent);
    const boot=dom.window.mdbVerificationBoot;
    assert.equal(boot.can_correct,true);
    dom.window.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
    dom.window.HTMLDialogElement.prototype.close=function(){this.open=false;};
    Object.assign(globalThis,{window:dom.window,document:d});
    boot.pairs[0].rows.S.data.pv_details=[{reference:'',service_load_kw:2.25,installed_capacity_kw:3.5,meter_number:'001-AB/09',remarks:'Meter only'}];
    let server=structuredClone(boot), lastCorrection, rejectCorrection=false, checkedPosts=0;
    const settle=async()=>{for(let i=0;i<15;i++)await new Promise(resolve=>setImmediate(resolve));};
    globalThis.fetch=async(url,options)=>{
        if(options.method==='POST'){
            checkedPosts++;const body=JSON.parse(options.body);
            for(const field of body.fields){server.checked=server.checked.filter(key=>key!==field.key);if(body.checked)server.checked.push(field.key);}
        }
        if(options.method==='PUT'){
            lastCorrection=JSON.parse(options.body);
            if(rejectCorrection)return {ok:false,json:async()=>({message:'Correction rejected',errors:{pole_height:['Enter a valid height.']}})};
            server.revision++;
            const row=server.pairs[0].rows.S;
            row.data.pole_height=lastCorrection.pole_height;
            row.fields.find(field=>field.path==='pole_height').value=lastCorrection.pole_height;
            row.fields.forEach(field=>field.hash='changed-height-hash');
            server.checked=server.checked.filter(key=>!key.startsWith('row.'+row.id+'.'));
        }
        return {ok:true,json:async()=>options.method==='POST' ? {revision:server.revision,checked:[...server.checked]} : structuredClone(server)};
    };
    initializeVerification(boot);
    assert.equal($('workspace').hidden,false);assert.equal(d.getElementById('verification-legacy-data').hidden,true);
    assert.equal(d.querySelector('[data-review-layout]').dataset.reviewLayout,'paper');
    assert.equal(d.querySelectorAll('[data-review-layout-button]').length,0);
    assert.equal($('values').querySelectorAll('tr[data-sheet-row]').length,2);
    assert.deepEqual([...$('values').querySelectorAll('tr')].map(row=>row.dataset.designation),['S','E']);
    const renderedKeys=[...$('workspace').querySelectorAll('[data-review-key]')].map(input=>input.dataset.reviewKey);
    assert.equal(renderedKeys.length,boot.total);
    assert.equal(new Set(renderedKeys).size,boot.total);
    assert.equal($('values').querySelector('[data-paper-column="row_date"] .paper-digits').textContent,'081026');
    d.dispatchEvent(new dom.window.CustomEvent('verification:pdf-current',{detail:{url:boot.source_urls[boot.pairs[0].rows.S.data.source_pdf_id],page:2}}));
    assert.equal($('values').querySelectorAll('tr').length,0);
    assert.equal($('empty').hidden,false);
    d.dispatchEvent(new dom.window.CustomEvent('verification:pdf-current',{detail:{url:boot.source_urls[boot.pairs[0].rows.S.data.source_pdf_id],page:1}}));
    assert.equal($('values').querySelectorAll('tr').length,2);
    $('header-values').querySelector('[data-correct-key="header.capacity_kva"]').click();
    assert.equal($('editor').open,true);
    assert.equal(d.activeElement.dataset.editPath,'capacity_kva');
    assert.equal(checkedPosts,0);
    $('cancel-correction').click();
    assert.match(d.querySelector('.paper-values').textContent,/Pole/);assert.match($('row-tools').textContent,/Edit S pole/);
    const first=$('header-values').querySelector('input');first.checked=true;first.dispatchEvent(new dom.window.Event('change',{bubbles:true}));await settle();
    assert.equal(checkedPosts,1);assert.match($('progress').textContent,/1 \//);
    $('check-header').click();await settle();assert.equal($('header').open,false);
    assert.equal($('header-values').querySelectorAll('input:checked').length,server.header.fields.length);
    let pageEvent;d.addEventListener('verification:pdf-page',event=>pageEvent=event.detail);
    $('row-tools').querySelector('[data-review-page="E"]').click();
    assert.equal(pageEvent.page,server.pairs[0].rows.E.data.source_page);
    $('row-tools').querySelector('[data-check-row="S"]').click();await settle();
    assert.ok(server.checked.some(key=>key.startsWith('row.'+server.pairs[0].rows.S.id+'.')));
    $('values').querySelector(`[data-correct-key="row.${server.pairs[0].rows.S.id}.pole_height"]`).click();assert.equal($('editor').open,true);
    assert.equal(d.activeElement.dataset.editPath,'pole_height');
    assert.equal($('editor-fields').querySelectorAll('.verification-edit-target').length,1);
    const height = $('editor-fields').querySelector('[data-edit-path="pole_height"]');
    height.value = '__custom__';
    height.dispatchEvent(new dom.window.Event('change', {bubbles:true}));
    const customHeight = height.closest('label').querySelector('[data-measurement-custom]');
    customHeight.value = '37';
    $('correction-reason').value='Correct height from PDF';
    rejectCorrection=true;
    $('edit-form').dispatchEvent(new dom.window.Event('submit',{bubbles:true,cancelable:true}));await settle();
    assert.equal($('editor').open,true);assert.match($('editor-errors').textContent,/valid height/);
    assert.equal(customHeight.value,'37');
    rejectCorrection=false;
    $('edit-form').dispatchEvent(new dom.window.Event('submit',{bubbles:true,cancelable:true}));await settle();
    assert.equal($('editor').open,false);assert.equal(lastCorrection.pole_height,37);
    assert.equal(lastCorrection.correction_reason,'Correct height from PDF');
    assert.equal(lastCorrection.pv_details[0].meter_number,'001-AB/09');
    assert.deepEqual(lastCorrection.inheritance,{});assert.equal(lastCorrection.composite_identifier,undefined);
    assert.equal(lastCorrection.conductors.Y,'__none__');
    assert.ok(!server.checked.some(key=>key.startsWith('row.'+server.pairs[0].rows.S.id+'.')));
    assert.match($('message').textContent,/Check the updated values again/);
    assert.equal(d.querySelector('input[name="revision"]').value,String(server.revision));
    // Reloading the panel uses saved per-verifier checks, rather than checking every value again.
    initializeVerification({...server,...{can_correct:false,state_url:boot.state_url,source_urls:boot.source_urls}});
    assert.equal($('header').open,false);
    assert.ok([...$('header-values').querySelectorAll('input')].every(input=>input.disabled));
    assert.equal($('header-values').querySelectorAll('[data-correct-key]').length,0);
    dom.window.close();delete globalThis.window;delete globalThis.document;
});

test('verifier can choose an empty E pole for a cable and only the upstream pole for deletion', async () => {
    const {JSDOM} = await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const html = await fs.readFile('tmp/mdb-entry-qa/verifier-workspace.html', 'utf8');
    const dom = new JSDOM(html, {url:'http://localhost/review', runScripts:'outside-only'});
    const d = dom.window.document;
    dom.window.eval([...d.scripts].find(script => script.textContent.includes('window.mdbVerificationBoot')).textContent);
    const boot = dom.window.mdbVerificationBoot;
    const template = await fs.readFile('resources/views/mdb-workflow/partials/review-workspace.blade.php', 'utf8');
    if (!d.querySelector('#verification-connection')) {
        d.body.insertAdjacentHTML('beforeend', template.match(/<dialog id="verification-connection"[\s\S]*?<\/dialog>/)[0]);
    }
    const dialog = d.querySelector('#verification-connection');
    dialog.showModal = () => dialog.open = true;
    dialog.close = () => dialog.open = false;
    boot.connections_url = '/connections';
    boot.pairs = [boot.pairs[0], structuredClone(boot.pairs[0])];
    const [first, extra] = boot.pairs;
    extra.number = 2;
    extra.rows.S.id = 200;
    extra.rows.E.id = 201;
    extra.rows.S.data = structuredClone(first.rows.E.data);
    extra.rows.E.data.waypoint_reference = '013';
    extra.rows.E.fields.push({path:'service_cables.44.composite_identifier', label:'Meter waypoint', value:'08141126014',
        key:'row.meter.44', hash:'meter', group:'Service cables', editable:true});
    Object.assign(globalThis, {window:dom.window,document:d});
    let posted;
    globalThis.fetch = async (url, options) => {
        assert.equal(url, '/connections');
        posted = JSON.parse(options.body);
        if (posted.action === 'delete_cable') {
            extra.rows.E.fields = extra.rows.E.fields.filter(field => field.key !== 'row.meter.44');
            return {ok:true,json:async () => ({...boot, revision:boot.revision+1})};
        }
        return {ok:true,json:async () => ({...boot, pairs:[first], revision:boot.revision+1})};
    };
    initializeVerification(boot);
    assert.equal(d.querySelector('[data-delete-pole]'), null);
    const move = d.querySelector('.cable-table tbody tr td:first-child [data-move-meter]');
    const remove = d.querySelector('[data-delete-meter="44"]');
    assert.equal(remove.textContent, 'Delete cable 014');
    remove.click();
    assert.match(dialog.textContent, /08141126014/);
    assert.equal(d.querySelector('#verification-connection-target').disabled, true);
    d.querySelector('#verification-connection-cancel').click();
    assert.equal(posted, undefined);
    assert.equal(move.textContent, 'Move cable 014');
    move.click();
    assert.match(dialog.textContent, /08141126014/);
    assert.equal(d.querySelector('#verification-connection-target').options[1].value, String(first.rows.E.id));
    assert.equal(d.querySelector('#verification-connection-target').disabled, false);
    d.querySelector('#verification-connection-cancel').click();
    remove.click();
    d.querySelector('#verification-connection-reason').value = 'Meter entered twice';
    d.querySelector('#verification-connection-save').click();
    await new Promise(resolve => setTimeout(resolve, 0));
    assert.equal(posted.action, 'delete_cable');
    assert.equal(posted.cable_id, '44');
    assert.equal(d.querySelector('[data-delete-meter="44"]'), null);
    d.querySelector('[data-delete-pole]').click();
    d.querySelector('#verification-connection-target').value = String(first.rows.E.id);
    d.querySelector('#verification-connection-reason').value = 'PDF shows one pole';
    d.querySelector('#verification-connection-save').click();
    await new Promise(resolve => setTimeout(resolve, 0));
    assert.equal(posted.action, 'delete');
    assert.equal(posted.source_id, 201);
    assert.equal(posted.target_id, first.rows.E.id);
    assert.equal(dialog.open, false);
    assert.equal(d.querySelector('[data-delete-pole]'), null);
});

test('pending verifier records a pole and its first cable from the selected pair', async () => {
    const {JSDOM} = await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const html = await fs.readFile('tmp/mdb-entry-qa/verifier-workspace.html', 'utf8');
    const dom = new JSDOM(html, {url:'http://localhost/review', runScripts:'outside-only'});
    const d = dom.window.document;
    dom.window.eval([...d.scripts].find(script => script.textContent.includes('window.mdbVerificationBoot')).textContent);
    const boot = dom.window.mdbVerificationBoot;
    const template = await fs.readFile('resources/views/mdb-workflow/partials/review-workspace.blade.php', 'utf8');
    if (!d.querySelector('#verification-addition')) {
        d.body.insertAdjacentHTML('beforeend', template.match(/<dialog id="verification-addition"[\s\S]*?<\/dialog>/)[0]);
    }
    const dialog = d.querySelector('#verification-addition');
    dialog.showModal = () => dialog.open = true;
    dialog.close = () => dialog.open = false;
    boot.connections_url = '/connections';
    boot.can_view_service_cables = true;
    boot.pairs = [boot.pairs[0]];
    const first = boot.pairs[0];
    const end = first.rows.E;
    boot.connection_options = {consumers:{rs:'Residential'},conductors:['ANT'],pdf_rows:[],
        points:['012','014'].map((name,index)=>({id:50+index,name,source_file_id:end.data.gpx_source_id,latitude:30,longitude:71}))};
    Object.assign(globalThis, {window:dom.window,document:d});
    let posted;
    globalThis.fetch = async (url, options) => {
        posted = JSON.parse(options.body);
        const second = structuredClone(first);
        second.number = 2;
        second.rows.E.id = 321;
        if (posted.action === 'add_cable') {
            second.rows.E.fields.push({path:'service_cables.44.composite_identifier', label:'Meter waypoint', value:'08141126014',
                key:'meter.44.waypoint', meter_waypoint_id:51, group:'Service cables', editable:true,
                route_points:[{latitude:30, longitude:71, waypoint:'Pole'}, {latitude:30.002, longitude:71.002}]},
                {path:'service_cables.44.meter_number', label:'Meter number', value:'M-001',
                    key:'meter.44.number', group:'Service cables', editable:true},
                {path:'service_cables.44.phase', label:'Recorded phase', value:'R',
                key:'meter.44.phase', group:'Service cables', editable:true});
        }
        second.rows.E.data.waypoint_reference = '012';
        return {ok:true,json:async () => ({...boot, pairs:[first,second], revision:posted.revision+1})};
    };
    initializeVerification(boot);
    const form = d.querySelector('#verification-addition-form');
    const control = name => form.elements.namedItem(name);
    const submit = async () => {
        d.querySelector('#verification-addition-reason').value = 'Missing PDF record';
        form.dispatchEvent(new dom.window.Event('submit', {cancelable:true}));
        await new Promise(resolve => setTimeout(resolve, 0));
    };
    d.querySelector('[data-add-connection="add_pole"]').click();
    assert.equal(dialog.open,true);
    control('pole_waypoint_id').value = '50';
    await submit();
    assert.equal(posted.entry_row_id,end.id);
    assert.equal(posted.action,'add_pole');
    assert.equal(posted.pole_waypoint_id,'50');
    assert.ok(Object.hasOwn(posted.conductors,'N'));
    assert.equal(dialog.open,false);
    d.querySelector('[data-add-connection="add_cable"]').click();
    assert.match(dialog.textContent,/012/);
    control('meter_waypoint_id').value = '51';
    control('phase').value = 'R';
    control('category').value = 'rs';
    await submit();
    assert.equal(posted.action,'add_cable');
    assert.equal(posted.entry_row_id,321);
    assert.equal(posted.meter_waypoint_id,'51');
    assert.equal(posted.consumer_number,'1');
    assert.equal(posted.phase,'R');
    assert.equal(dialog.open,false);

    const editor = d.querySelector('#verification-editor');
    editor.showModal = () => editor.open = true;
    editor.close = () => editor.open = false;

    const edit = d.querySelector('[data-edit-meter="44"]');
    assert.equal(edit.textContent, 'Edit cable 014');
    edit.click();
    assert.equal(editor.querySelector('[data-edit-path="meter_number"]').value, 'M-001');
    editor.querySelector('[data-edit-path="meter_number"]').value = 'M-002';
    assert.equal(editor.open,true);
    editor.querySelector('[data-edit-path="phase"]').value = 'B';
    d.querySelector('#verification-correction-reason').value = 'Meter phase checked against PDF';
    d.querySelector('#verification-edit-form').dispatchEvent(new dom.window.Event('submit', {cancelable:true}));
    await new Promise(resolve => setTimeout(resolve, 0));
    assert.equal(posted.action,'edit_cable');
    assert.equal(posted.cable_id,'44');
    assert.equal(posted.phase,'B');
    assert.equal(posted.meter_number, 'M-002');
    assert.deepEqual(posted.route_points, [{latitude:30, longitude:71, waypoint:'Pole'}, {latitude:30.002, longitude:71.002}]);
    assert.equal(posted.meter_waypoint_id, '51');
    assert.equal(editor.open,false);
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
});
