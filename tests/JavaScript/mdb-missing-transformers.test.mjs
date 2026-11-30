import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import {JSDOM} from '../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js';

test('missing transformer report retains failed entries, uses active PDF, and saves without disturbing survey input', async () => {
    const dom = new JSDOM(`<input id="survey-row" value="Unsaved survey data">
        <select id="entry-pdf-source"><option value="2">Second PDF · ready</option></select>
        <details id="missing-transformers"><summary>Missing transformer</summary>
        <form id="missing-transformer-form" action="/report"><input name="client_uuid" value="original-uuid">
        <input name="transformer_code" value="00001"><input name="pdf_name" value="first.pdf">
        <input name="gpx_name" value="points.gpx"><textarea name="notes">Page 7</textarea><button type="submit">Save</button></form></details>
        <datalist id="missing-transformer-pdfs"><option data-source-id="2" value="second.pdf"></option></datalist>
        <p id="missing-transformer-message"></p>`, {url: 'http://localhost', runScripts: 'outside-only'});
    const {window} = dom;
    const document = window.document;
    const form = document.getElementById('missing-transformer-form');
    let fail = true;
    let sent;
    window.fetch = async (url, options) => {
        sent = Object.fromEntries(options.body);
        return {ok: !fail, json: async () => fail ? {errors: {transformer_code: ['Check transformer code.']}}
            : {message: 'Saved for follow-up.', record: {recorder_name: 'Operator'}}};
    };
    window.eval(await fs.readFile('public/js/mdb-missing-transformers.js', 'utf8'));
    const details = document.getElementById('missing-transformers');
    details.open = true;
    details.dispatchEvent(new window.Event('toggle'));
    assert.equal(form.elements.pdf_name.value, 'second.pdf');
    const submit = async () => {
        form.dispatchEvent(new window.Event('submit', {cancelable: true}));
        await new Promise(resolve => setImmediate(resolve));
    };
    await submit();
    assert.equal(form.elements.transformer_code.value, '00001');
    assert.equal(form.elements.client_uuid.value, 'original-uuid');
    assert.match(document.getElementById('missing-transformer-message').textContent, /Check transformer code/);
    assert.equal(form.querySelector('button').disabled, false);
    fail = false;
    await submit();
    assert.equal(sent.client_uuid, 'original-uuid');
    assert.equal(sent.pdf_name, 'second.pdf');
    assert.equal(form.elements.transformer_code.value, '');
    assert.notEqual(form.elements.client_uuid.value, 'original-uuid');
    assert.equal(document.getElementById('survey-row').value, 'Unsaved survey data');
    assert.match(document.getElementById('missing-transformer-message').textContent, /Operator/);
    details.open = false;
    document.dispatchEvent(new window.CustomEvent('mdb:report-missing-transformer', {detail: {code: 'T-10534333333'}}));
    assert.equal(details.open, true);
    assert.equal(form.elements.transformer_code.value, 'T-10534333333');
    assert.equal(document.activeElement, form.elements.transformer_code);
    await new Promise(resolve => setTimeout(resolve, 10));
    dom.window.close();
});
