import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {conductorAvailability, phaseConsistencyIssues, phaseEntryState, updatePhaseFields} from '../../public/js/survey-phase-consistency.js';
import {initializeVerification} from '../../public/js/mdb-verification.js';

const start = {pair_number:1, designation:'S', waypoint_reference:'020', conductors:{R:'',Y:'A',B:'W',N:'A'}};
const end = {pair_number:1, designation:'E', waypoint_reference:'021', conductors:{R:'A'}, consumer_phases:{rs:{R:2,Y:1,B:0}}};

test('source S, not E or another pair, controls phase-wise customer consistency',()=>{
    const rows=[structuredClone(start),structuredClone(end),{pair_number:2,designation:'S',conductors:{R:'A'}}];
    const original=structuredClone(rows), issues=phaseConsistencyIssues(rows,'T-11230617182');
    assert.equal(issues.length,1);
    assert.match(issues[0].message,/T-11230617182, pair 1 E 021.*RS R-phase customer count 2/);
    assert.deepEqual(rows,original);
    assert.ok(phaseEntryState(end,[start],'T-test').errors['consumer_phases.rs.R']);
});

test('incomplete drafts and zero counts remain valid; removing an existing conductor is blocked',()=>{
    assert.equal(conductorAvailability(null),null);
    for(const value of ['', '__none__', '-', 'x'])assert.equal(conductorAvailability(value),false);
    const unknown={...start,conductors:{R:null}};
    assert.equal(phaseConsistencyIssues([unknown,end]).length,0);
    assert.equal(phaseConsistencyIssues([end]).length,0);
    assert.deepEqual(phaseEntryState({...end,consumer_phases:{rs:{R:0,Y:null,B:null}}},[start]).errors,{});
    const previous={...start,conductors:{R:'A'}};
    assert.ok(phaseEntryState(unknown,[previous,end]).errors['conductors.R']);
    assert.ok(phaseEntryState(start,[previous,end]).errors['conductors.R']);
});

test('available fields enable; unavailable existing values remain visible and clear only by explicit action',async()=>{
    const {JSDOM}=await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const dom=new JSDOM(`<form><label>R<input name="consumer_phases[rs][R]" value="2"></label><label>Y<input name="consumer_phases[rs][Y]" value="1"></label><label>B<input name="consumer_phases[rs][B]"></label></form>`);
    const form=dom.window.document.querySelector('form'), input=phase=>form.elements.namedItem(`consumer_phases[rs][${phase}]`);
    let inputEvents=0; form.addEventListener('input',()=>inputEvents++);
    updatePhaseFields(form,end,[start],'T-test');
    assert.equal(input('R').value,'2');assert.equal(input('R').readOnly,true);assert.equal(input('Y').readOnly,false);assert.equal(input('B').disabled,false);
    assert.match(form.querySelector('[role=alert]').textContent,/R-phase customer count 2/);
    assert.match(input('R').parentElement.textContent,/missing R conductor/);
    updatePhaseFields(form,end,[{...start,conductors:{R:'A',Y:'A',B:'__none__',N:'A'}}],'T-test');
    assert.equal(input('R').readOnly,false);assert.equal(input('B').disabled,true);assert.equal(input('R').value,'2');
    updatePhaseFields(form,end,[start],'T-test');
    input('R').parentElement.querySelector('button').click();
    assert.equal(input('R').value,'');assert.equal(inputEvents,1);assert.equal(end.consumer_phases.rs.R,2);
    dom.window.close();
});

test('PDF consumer controls lock on S and on E without the paired S neutral', async () => {
    const {JSDOM}=await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const dom = new JSDOM(`<form><p data-consumer-lock-note></p><input name="consumers[rl]" value="0"><input name="consumer_phases[rs][Y]"><input data-pv-key="reference"><button data-pv-add type="button">Add PV</button><button data-pv-remove type="button">Remove PV</button><input name="intersection" type="checkbox"></form>`);
    const form = dom.window.document.querySelector('form');
    const total = form.elements.namedItem('consumers[rl]');
    const phase = form.elements.namedItem('consumer_phases[rs][Y]');
    const consumerControls = [total, phase, ...form.querySelectorAll('[data-pv-key], [data-pv-add], [data-pv-remove]')];
    const consumers = {consumers: {rl: 0}, pv_details: [{reference: 'PV-1'}]};
    const savedStart = {...start, ...consumers};
    assert.deepEqual(updatePhaseFields(form, savedStart, [savedStart]).errors, {});
    assert.equal(total.value, '0');
    assert.equal(total.readOnly, true);
    assert.equal(phase.readOnly, true);
    assert.ok(consumerControls.every(control => control.disabled));
    assert.equal(form.elements.namedItem('intersection').disabled, false);
    assert.ok(phaseEntryState({...savedStart, consumers: {rl: 1}}, [savedStart]).errors['consumers.rl']);

    const draftEnd = {...end, ...consumers, consumer_phases: {}, conductors: {N: 'A'}};
    const noNeutral = {...start, conductors: {...start.conductors, N: '__none__'}};
    const locked = updatePhaseFields(form, draftEnd, [noNeutral]);
    assert.ok(locked.errors['consumers.rl']);
    assert.ok(locked.errors.pv_details);
    assert.match(form.querySelector('[data-consumer-lock-note]').textContent, /neutral conductor/);
    assert.equal(total.readOnly, true);
    assert.deepEqual(updatePhaseFields(form, draftEnd, [start]).errors, {});
    assert.equal(total.readOnly, false);
    assert.equal(phase.readOnly, false);
    assert.ok(consumerControls.every(control => !control.disabled));
    dom.window.close();
});

test('PDF spans allow independent phase counts', async () => {
    const {JSDOM}=await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const dom = new JSDOM(`<form>${['R','Y','B'].map(phase => `<select name="conductors[${phase}]"><option value="">Choose</option><option value="__none__">None</option><option value="A">A</option></select>`).join('')}</form>`);
    const form = dom.window.document.querySelector('form');
    const field = phase => form.elements.namedItem(`conductors[${phase}]`);
    for (const phase of ['R','Y']) field(phase).value = 'A';
    const next = {...start, pair_number: 2, conductors: {R: 'A', Y: 'A', B: null, N: 'A'}};
    updatePhaseFields(form, next, [start]);
    assert.equal(field('B').options[2].disabled, false);
    field('B').value = 'A';
    const three = {...next, conductors: {...next.conductors, B: 'A'}};
    assert.deepEqual(phaseEntryState(three, [start]).errors, {});
    const one = {...start, conductors: {...start.conductors, Y: '__none__'}};
    assert.deepEqual(phaseEntryState(one, [three, start]).errors, {});
    dom.window.close();
});

test('verification correction displays phase values and blocks invalid saves before sending a request',async()=>{
    const {JSDOM}=await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const html=await fs.readFile('tmp/mdb-entry-qa/verifier-workspace.html','utf8');
    const dom=new JSDOM(html,{url:'http://localhost/mdb-workflow/1/review',runScripts:'outside-only'});
    const document=dom.window.document;
    dom.window.eval([...document.scripts].find(script=>script.textContent.includes('window.mdbVerificationBoot')).textContent);
    const boot=dom.window.mdbVerificationBoot, pair=boot.pairs[0];
    pair.rows.S.data.conductors.R=''; pair.rows.S.data.conductors.Y='ANT'; pair.rows.S.data.conductors.N='ANT';
    pair.rows.E.data.consumer_phases={rs:{R:2,Y:null,B:null}};
    for (const phase of ['R','Y','B']) {
        const path = `consumer_phases.rs.${phase}`, value = phase === 'R' ? 2 : null;
        const field = pair.rows.E.fields.find(field => field.path === path);
        if (field) field.value = value;
        else pair.rows.E.fields.push({key:`row.${pair.rows.E.id}.${path}`,path,label:`RS ${phase} phase customers`,value,type:'number',editable:true,group:'Consumers',hash:'a'.repeat(64)});
    }
    dom.window.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
    dom.window.HTMLDialogElement.prototype.close=function(){this.open=false;};
    Object.assign(globalThis,{window:dom.window,document});
    const oldFetch=globalThis.fetch;let requests=0;globalThis.fetch=async()=>{requests++;throw new Error('Unexpected request');};
    try {
        initializeVerification(boot);
        document.querySelector('[data-edit-row="E"]').click();
        const input=document.querySelector('[data-edit-path="consumer_phases.rs.R"]');
        assert.equal(input.value,'2');assert.equal(input.readOnly,true);
        assert.match(input.parentElement.textContent,/R-phase customer count 2/);
        document.getElementById('verification-correction-reason').value='Checked PDF source';
        document.getElementById('verification-edit-form').dispatchEvent(new dom.window.Event('submit',{bubbles:true,cancelable:true}));
        await new Promise(resolve=>setImmediate(resolve));
        assert.equal(requests,0);assert.equal(input.value,'2');
        assert.match(document.getElementById('verification-editor-errors').textContent,/R-phase customer count 2/);
    } finally {globalThis.fetch=oldFetch;delete globalThis.window;delete globalThis.document;dom.window.close();}
});
