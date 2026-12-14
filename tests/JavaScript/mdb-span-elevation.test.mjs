import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {reviewElevationRoute,entrySpanReview} from '../../public/js/mdb-span-elevation.js';
import {registeredStartingPole,waypointMatches} from '../../public/js/mdb-entry.js';

test('horizontal mode preserves route bends and source elevation notes without blocking',()=>{
    const route=[
        {latitude:34.327792,longitude:73.196024,elevation:20000},
        {latitude:34.327310,longitude:73.195850,elevation:13715.876953},
        {latitude:34.327248,longitude:73.195891,elevation:11765.481445},
    ];
    const original=structuredClone(route),review=reviewElevationRoute(route,{lengthMethod:'horizontal'});
    assert.ok(review.messages.length);assert.equal(review.blocking,false);
    assert.ok(Math.abs(review.calculated_m-(55.93+7.86))<0.02);
    assert.equal(review.calculated_m,review.horizontal_m);
    assert.deepEqual(route,original);
    route[1].elevation=null;
    assert.equal(reviewElevationRoute(route,{lengthMethod:'horizontal'}).calculated_m,review.calculated_m);
    route[1].latitude=NaN;
    assert.equal(reviewElevationRoute(route,{lengthMethod:'horizontal'}).calculated_m,null);
});

test('first span uses a recorded level assumption while preserving frozen KMZ and GPX inputs',()=>{
    const fixture=JSON.parse(fs.readFileSync(new URL('../Fixtures/r754-elevation-conflict.json',import.meta.url)));
    const transformer={...fixture.transformer,rows:fixture.transformer.entry_rows};
    const draft=transformer.rows[1],before=JSON.stringify(transformer);
    const span=entrySpanReview(transformer,fixture.waypoints,draft,draft.id,waypointMatches,registeredStartingPole(transformer));
    assert.deepEqual(span.messages,[]);
    assert.equal(span.calculated_m,span.horizontal_m);
    assert.equal(span.elevation_assumption.original_start_elevation_m,0);
    assert.equal(span.start_elevation_m,span.end_elevation_m);
    assert.ok(span.horizontal_m<6);
    assert.equal(JSON.stringify(transformer),before);
    transformer.header.starting_pole_coordinates.elevation=null;
    const unknown=entrySpanReview(transformer,fixture.waypoints,draft,draft.id,waypointMatches,registeredStartingPole(transformer));
    assert.equal(unknown.calculated_m,unknown.horizontal_m);
    assert.deepEqual(unknown.messages,[]);
    transformer.header.starting_pole_coordinates.elevation=0;
    transformer.header.starting_pole_coordinates.elevation_correction={approved_by:9,approved_at:'2026-12-14'};
    const verified=entrySpanReview(transformer,fixture.waypoints,draft,draft.id,waypointMatches,registeredStartingPole(transformer));
    assert.ok(verified.messages.length);
    assert.equal(verified.elevation_assumption,null);
});

test('route geometry, evidence-backed corrections and valid zero elevations are handled',()=>{
    const a={latitude:34.34734,longitude:73.1928,elevation:0};
    const b={...a,longitude:73.19285,elevation:20000};
    assert.ok(reviewElevationRoute([a,a,b]).messages.length);
    b.correction={elevation:0,reason:'Verified survey'};b.correction_approved_by=9;b.correction_approved_at='2026-12-14';
    assert.deepEqual(reviewElevationRoute([a,b]).messages,[]);
    delete b.correction_approved_by;
    assert.ok(reviewElevationRoute([a,b]).messages.length);
    assert.deepEqual(reviewElevationRoute([a,{...a,longitude:73.193}]).messages,[]);
});

for(const horizontalMode of [false,true])test('entry DOM displays the live and saved length policy '+(horizontalMode ? 'horizontal' : 'elevation'),async()=>{
    const {JSDOM}=await import('../../tmp/mdb-entry-qa/node_modules/jsdom/lib/api.js');
    const {pathToFileURL}=await import('node:url');const path=await import('node:path');
    const html=fs.readFileSync('tmp/mdb-entry-qa/registered-start.html','utf8');
    const dom=new JSDOM(html,{url:'http://localhost/mdb-workflow/1',runScripts:'outside-only'});
    try {
        dom.window.eval([...dom.window.document.scripts].find(s=>s.textContent.includes('window.mdbEntryBoot')).textContent);
        const fixture=JSON.parse(fs.readFileSync(new URL('../Fixtures/r754-elevation-conflict.json',import.meta.url)));
        const boot=dom.window.mdbEntryBoot;
        boot.transformers=[{...fixture.transformer,rows:fixture.transformer.entry_rows}];boot.active_transformer_id=fixture.transformer.id;
        boot.waypoints=fixture.waypoints;boot.span_length_reviews=[{transformer_id:93,section_id:1644,start_reference:'398',end_reference:'001',start_elevation_m:1006.3679,end_elevation_m:1006.3679,horizontal_m:4.76,calculated_m:4.76,messages:[],approved_measurement:false,elevation_assumption:{method:'first_e_level_first_span_v1'}}];
        if(horizontalMode){
            boot.length_method='horizontal';boot.elevation_review_limits={lengthMethod:'horizontal'};
            boot.waypoints[0].elevation=20000;
            Object.assign(boot.span_length_reviews[0],{start_elevation_m:0,end_elevation_m:20000,elevation_assumption:null,length_method:'horizontal',blocking:false,messages:['Recorded elevation 20000 m is outside the survey review range.']});
        }
        const d=dom.window.document;
        const note=d.createElement('div');note.id='entry-span-elevation-warning';d.getElementById('entry-row-form').append(note);
        const panel=d.createElement('div');panel.id='entry-span-lengths';d.getElementById('entry-saved-rows').after(panel);
        dom.window.HTMLCanvasElement.prototype.getContext=()=>({});dom.window.Element.prototype.scrollIntoView=()=>{};
        Object.assign(globalThis,{window:dom.window,document:d,location:dom.window.location,history:dom.window.history,Option:dom.window.Option,localStorage:dom.window.localStorage,ResizeObserver:class{observe(){}}});
        globalThis.fetch=async()=>({ok:true,json:async()=>structuredClone(boot)});
        await import(pathToFileURL(path.resolve('public/js/mdb-entry.js')).href+'?elevation-dom-'+horizontalMode);
        for(let i=0;i<10;i++)await new Promise(resolve=>setImmediate(resolve));
        assert.match(panel.textContent,horizontalMode ? /Source note: elevation excluded/ : /Level-span modelling assumption/);
        assert.match(panel.textContent,/4.76/);
        const edit=d.querySelector('[data-entry-edit="3282"]');assert.ok(edit);edit.click();
        await new Promise(resolve=>setImmediate(resolve));
        assert.equal(note.hidden,false);assert.match(note.textContent,horizontalMode ? /Elevation is excluded from length/ : /level-span modelling assumption/);
        assert.doesNotMatch(note.textContent,/Resolve the source/);
    } finally {dom.window.close();delete globalThis.window;delete globalThis.document;}
});
