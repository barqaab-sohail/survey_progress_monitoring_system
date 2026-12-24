@extends('layouts.app')
@section('title', 'MDB survey entry')
@section('content')
<div class="mdb-workflow mdb-entry" id="mdb-entry-workspace">
    <div class="page-head"><div><span class="eyebrow">{{ $batch->project?->name }}</span><h1>PDF Data Entry</h1><p>{{ $batch->feeder?->feeder_name }} · Batch #{{ $batch->id }}</p></div><div class="actions">@if(auth()->user()->role?->value === 'super_admin')<a class="btn btn-light" href="#replace-batch-sources" onclick="document.getElementById('replace-batch-sources').open=true">Replace PDF / GPX</a>@endif<a class="btn btn-light" href="{{ route('mdb-workflow.index') }}">All batches</a><a class="btn btn-primary" data-entry-leave href="{{ route('mdb-workflow.review', $batch) }}">Review saved survey</a></div></div>
    @include('mdb-workflow.partials.replace-sources')
    @include('mdb-workflow.partials.missing-transformers')
    <p class="mdb-note">Status: <strong id="entry-batch-status">{{ $batch->workflow_label }}</strong>@if($batch->survey_remarks) &middot; Verification / correction comments: {{ $batch->survey_remarks }}@endif</p>
    @include('mdb-workflow.partials.data-entry-export-button')
    <p class="entry-steps">1. Upload PDF + GPX <span>›</span> 2. Transformer header <span>›</span> 3. S/E rows <span>›</span> 4. Submit Transformer</p>
    <nav id="entry-transformer-tabs" class="entry-transformer-tabs" aria-label="Saved transformers in this batch"></nav>
    <div class="entry-workspace-columns">
    <section class="card entry-document" aria-label="Survey PDF above the entry form">
        <div class="entry-pdf-toolbar">
            <div class="entry-page-controls"><button type="button" class="btn btn-sm btn-light" id="entry-page-previous" aria-label="Previous PDF page">←</button><label>Page <input id="entry-page" type="number" min="1" value="1" aria-label="Current PDF page"></label><span id="entry-page-total">of 0</span><button type="button" class="btn btn-sm btn-light" id="entry-page-next" aria-label="Next PDF page">→</button></div>
            <label class="entry-pdf-file">Survey PDF<select id="entry-pdf-source" aria-label="Survey PDF"></select></label>
            <div class="actions"><button type="button" class="btn btn-sm btn-light" id="entry-zoom-out" aria-label="Zoom out">−</button><button type="button" class="btn btn-sm btn-light" id="entry-zoom-fit">Fit width</button><button type="button" class="btn btn-sm btn-light" id="entry-zoom-in" aria-label="Zoom in">+</button><button type="button" class="btn btn-sm btn-light" id="entry-rotate" aria-label="Rotate PDF clockwise">Rotate ↻</button><a class="btn btn-sm btn-light" id="entry-pdf-open" target="_blank" rel="noopener">Open PDF</a></div>
            <label class="entry-height">Viewing height <input id="entry-viewer-height" type="range" min="180" max="600" step="20" value="240"><output id="entry-height-value">240 px</output></label>
        </div>
        <details class="entry-reading-tools"><summary>PDF reading aids: pin header / phase guides</summary>
            <div class="actions">
                <button type="button" class="btn btn-sm btn-light" id="entry-aid-pin">Select header to pin</button>
                <button type="button" class="btn btn-sm btn-light" id="entry-aid-unpin">Clear header</button>
                <label><input type="checkbox" id="entry-aid-guides"> Column guides</label>
                <label>Guide label <select id="entry-aid-label"><option>RS-R</option><option>RS-Y</option><option>RS-B</option><option>RL</option><option>SC-R</option><option>SC-Y</option><option>SC-B</option><option>LC</option><option>SI</option><option>LI</option><option>PB</option><option>AG</option><option>ST</option><option>PV</option></select></label>
                <button type="button" class="btn btn-sm btn-light" id="entry-aid-add">Place guide</button>
                <button type="button" class="btn btn-sm btn-light" id="entry-aid-clear">Clear guides</button>
                <label><input type="checkbox" id="entry-aid-row"> Follow row</label>
                <label>Straighten <input type="number" id="entry-aid-angle" min="-5" max="5" step="0.1" value="0"> degrees</label>
            </div>
            <small id="entry-aid-status" role="status">Select a header on a page that contains it. It stays visible when you change pages. Align guides with the printed columns before reading counts.</small>
        </details>
        <div id="entry-aid-header" class="entry-aid-header" hidden><small id="entry-aid-header-label"></small><div id="entry-aid-header-window"><canvas id="entry-aid-header-canvas"></canvas></div></div>
        <div id="entry-pdf-scroll" class="entry-pdf-scroll"><div id="entry-pdf-stage" class="entry-pdf-stage"><canvas id="entry-pdf-canvas" aria-label="Current survey PDF page"></canvas><div id="entry-pdf-rows" class="entry-pdf-rows" aria-label="Selectable saved survey rows"></div><svg id="entry-pdf-lines" class="entry-pdf-lines" viewBox="0 0 1 1" preserveAspectRatio="none" aria-label="Entered row red lines"></svg></div><p id="entry-pdf-message" role="status">Choose an uploaded survey PDF.</p></div>
        <div class="entry-document-foot entry-line-toolbar">
            @if($canEdit)<button type="button" class="btn btn-sm btn-light" id="entry-pdf-draw" aria-pressed="false" title="Click a row for a full-width red line, or drag across it">Draw line</button><button type="button" class="btn btn-sm btn-light" id="entry-line-undo" hidden>Undo line</button>@endif
            <small id="entry-line-status" role="status" aria-live="polite"></small>
            <details id="entry-legacy-progress" hidden><summary>Saved row links</summary><div class="entry-progress-controls"><label>PDF row <select id="entry-pdf-row" aria-label="Select saved survey PDF row"></select></label><span id="entry-pdf-progress" role="status"></span><button type="button" class="btn btn-sm btn-light" id="entry-pdf-pending">Go to next pending</button>@if($canEdit)<button type="button" class="btn btn-sm btn-light" id="entry-pdf-mark">Mark Entered</button><button type="button" class="btn btn-sm btn-light" id="entry-pdf-undo">Undo Entered</button>@endif</div></details>
            <span id="entry-page-association">PDF navigation keeps your transformer and entered fields.</span>@if($canEdit)<button type="button" class="btn btn-sm btn-light" id="entry-continue">Continue Current Transformer</button>@endif
        </div>
    </section>
    <div class="entry-form-column">
    <div class="entry-save-bar"><span id="entry-save-status" role="status" aria-live="polite">Saved records loaded.</span><div id="entry-errors" class="entry-error-summary" role="alert" tabindex="-1" hidden></div><button type="button" class="btn btn-sm btn-light" id="entry-refresh">Refresh saved records</button></div>
    <noscript><p class="entry-error-summary">Enable JavaScript to use the PDF viewer and row editor. <a href="{{ route('mdb-workflow.advanced', $batch) }}">Open the existing record editor</a>.</p></noscript>
    <details class="card entry-transformer" id="entry-transformer-panel" open>
        <summary><strong id="entry-transformer-panel-caption">Transformer</strong> <span class="entry-legend-note">Change / header / comments</span></summary>
        @if(auth()->user()->role?->value === 'super_admin')
        <details open><summary>Transformers in this batch (<span id="entry-transformer-count">{{ count($editorData['transformers']) }}</span>)</summary>
            <div id="entry-transformer-list" class="table-wrap"><table class="table"><thead><tr><th>Transformer</th><th>Saved rows</th><th>Action</th></tr></thead><tbody>
            @forelse($editorData['transformers'] as $transformer)
                <tr><td>{{ $transformer['code'] }}</td><td>{{ count($transformer['rows']) }}</td><td><button type="button" class="btn btn-sm btn-danger" data-entry-delete-transformer="{{ $transformer['id'] }}" aria-label="Delete transformer {{ $transformer['code'] }}">Delete</button></td></tr>
            @empty<tr><td colspan="3">No transformers in this batch.</td></tr>@endforelse
            </tbody></table></div>
        </details>
        @endif
        <div class="entry-transformer-bar"><div class="entry-select-filter"><label for="entry-transformer">Active transformer</label><input id="entry-transformer-search" hidden type="search" placeholder="Search transformer code" aria-label="Search transformer codes"><select id="entry-transformer" data-compact-select data-full-label aria-label="Active transformer"></select><small id="entry-transformer-help"></small></div></div>
        @if($canUpload && ($batch->staged_workflow || in_array($batch->status, ['draft', 'returned'], true)))
        <p><button type="button" class="btn btn-primary" id="entry-report-missing-transformer">Record missing transformer</button> <small>Use this if the transformer is shown in the PDF but is missing from the list.</small></p>
        @endif
        @if(app(\App\Services\HtNetworkWorkflow::class)->canCreateWeb(auth()->user()))
        <p><a class="btn btn-light" data-entry-leave href="{{ route('ht-updates.create', ['feeder_id' => $batch->feeder_id, 'batch_id' => $batch->id]) }}">New HT Network Update for this batch</a></p>
        @endif
        <p id="entry-reference-verification" class="mdb-note" role="status" hidden></p>
        <details id="entry-header-panel"><summary>Transformer header <span id="entry-header-caption"></span></summary>
            @if($canEdit)<form id="entry-header-form" autocomplete="off" novalidate><div class="entry-fields">
                @foreach(['substation_name'=>'Substation','feeder_name'=>'Feeder name'] as $key=>$label)<label>{{ $label }}<input name="header[{{ $key }}]" maxlength="500"></label>@endforeach
                <label><span>Transformer code <span class="entry-required" aria-hidden="true">*</span></span><input name="code" maxlength="255" required readonly placeholder="Filled from Active transformer"></label>
                <label><span>Transformer PDF <span class="entry-required" aria-hidden="true">*</span></span><select name="header[pdf_source_id]" id="entry-header-pdf" required></select></label>
                <label><span>Starting PDF page no. <span class="entry-required" aria-hidden="true">*</span></span><input name="header[pdf_start_page]" id="entry-header-pdf-page" type="number" min="1" step="1" required><small>First page of this transformer's data. Verification opens this page automatically.</small></label>
                <label>Feeder code<input name="header[feeder_identifier]" maxlength="500"></label>
                @foreach(['division'=>'Division','subdivision'=>'Subdivision','subdivision_code'=>'Subdivision code'] as $key=>$label)<label>{{ $label }}<input name="header[{{ $key }}]" maxlength="500"></label>@endforeach
                <label><span>Transformer capacity (KVA) <span class="entry-required" aria-hidden="true">*</span></span><input name="capacity_kva" id="entry-capacity" type="number" min="0.001" max="1000000" step="any" inputmode="decimal" placeholder="Enter capacity in KVA" required><small>Enter a positive value. Saved in KVA.</small></label>
                <label>Transformer make<input name="header[make]" maxlength="500"></label>
                <label>Mounting arrangement<select name="header[mounting]"><option value=""></option><option>Single Pole</option><option>Double Pole</option><option>Pad</option></select></label>
                <label><span>Service category <span class="entry-required" aria-hidden="true">*</span></span><select name="header[service_category]" required><option value=""></option><option>General Duty</option><option>Dedicated</option></select></label>
                <label>Survey date<input name="header[survey_date]" type="date"></label>
                @foreach(['inspector'=>'Inspector','location'=>'Location'] as $key=>$label)<label><span>{{ $label }} <span class="entry-required" aria-hidden="true">*</span></span><input name="header[{{ $key }}]" maxlength="500" required></label>@endforeach
                @if($batch->staged_workflow)<label>Client-provided transformer information (optional)<input name="header[client_transformer_information]" maxlength="500"></label>@endif
                <label>Group / team number<input name="header[team_group]" maxlength="40"></label>
                <p class="entry-setting-note" id="entry-transformer-location">The first S/E pair uses the first E row's GPX coordinates and recorded elevation for both points. Later pairs use their own GPX points.</p><input name="header[substation_identifier]" type="hidden">
            </div><div class="mdb-form-actions"><button class="btn btn-primary" type="submit">Save transformer header</button><small>Verification opens the selected PDF at the saved starting page.</small></div></form>
            @else<div id="entry-readonly-header" class="entry-fields"></div>@endif
        </details>
    @include('mdb-workflow.partials.entry-corrections', ['allowReport' => $canUpload && ($batch->staged_workflow || in_array($batch->status, ['draft', 'returned'], true))])
    </details>
    @if($canEdit)<section class="card" id="entry-row-panel">
        <div class="row-card-head"><h2 id="entry-row-title">Enter S/E row</h2><span id="entry-row-page"></span><button type="button" class="btn btn-sm btn-light" id="entry-use-page">Use displayed PDF page</button></div>
        <p id="entry-row-sequence-note" class="entry-phase-error" role="status" hidden></p>
        <p id="entry-project-settings" class="entry-setting-note"></p>
        <button type="button" id="entry-unit-convert" class="btn btn-sm btn-light" hidden>Convert draft to project unit</button>
        <div class="entry-copy-bar"><button type="button" class="btn btn-sm btn-light" id="entry-copy-both">Copy Previous Values</button><button type="button" class="btn btn-sm btn-light" id="entry-copy-conductors">Conductors only</button><button type="button" class="btn btn-sm btn-light" id="entry-copy-equipment">Equipment + height only</button><small>Copies R/Y/B/neutral, type, class and pole/tower height. All stay editable. IDs, GPS, counts, PV and intersection are kept as entered.</small></div>
        <form id="entry-row-form" autocomplete="off" novalidate aria-describedby="entry-tab-help">
        <input type="hidden" name="source_pdf_id"><input type="hidden" name="source_page"><input type="hidden" name="source_row">
        <div class="entry-observation-grid"><fieldset class="entry-compact-fieldset entry-identity-fieldset"><legend>Row identity</legend><div class="entry-fields entry-row-identification">
            <label><span>S/E <span class="entry-required" aria-hidden="true">*</span></span><select name="designation" required><option value="S">S - Start</option><option value="E">E - End</option></select></label>
            <label><span>Group <span class="entry-required" aria-hidden="true">*</span></span><input name="group_number" required inputmode="numeric" maxlength="2" pattern="[0-9]{2}" placeholder="01"></label>
            <label>Date (DDMMYY)<input name="row_date" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" placeholder="131222"></label>
            <label><span>GPS number <span class="entry-required" aria-hidden="true">*</span></span><input name="waypoint_reference" required list="entry-waypoint-options" inputmode="numeric" maxlength="3" pattern="[0-9]{3}" placeholder="001"></label>
        </div></fieldset>
        <div class="entry-electrical-equipment">
        <input type="hidden" id="entry-phase"><small id="entry-phase-note" hidden></small>
        <fieldset class="entry-compact-fieldset"><legend>Conductor Detail</legend>
            <div class="entry-fields entry-electrical-equipment-fields entry-conductor-detail-fields entry-compact-fields">
                @foreach(['R'=>'R','Y'=>'Y','B'=>'B','N'=>'Neutral'] as $key=>$label)<label>{{ $label }}<select id="entry-conductor-{{ $key }}" name="conductors[{{ $key }}]" data-entry-conductor data-compact-select aria-label="{{ $label }} conductor"></select></label>@endforeach
            </div>
        </fieldset>
        <fieldset class="entry-compact-fieldset"><legend>Equipment Detail</legend>
            <div class="entry-fields entry-electrical-equipment-fields entry-equipment-detail-fields entry-compact-fields">
                <label><span>Type <span class="entry-required" aria-hidden="true">*</span></span><select name="equipment_type" required id="entry-equipment" data-compact-select aria-label="Equipment type"></select></label>
                <label><span>Pole class <span class="entry-required" aria-hidden="true">*</span></span><select name="pole_class" required id="entry-pole-class" data-compact-select aria-label="Pole class"></select></label>
            <label class="entry-pole-height-field"><span>Pole height (ft) <span class="entry-required" aria-hidden="true">*</span></span><select name="pole_height_choice" id="entry-height-choice" data-compact-select required aria-label="Pole height in feet"><option value=""></option><option value="31">31 ft</option><option value="36">36 ft</option><option value="__custom__">Other / Custom Value</option></select><input id="entry-height-custom" type="number" min="30" max="10000" step="any" inputmode="decimal" placeholder="Enter height in ft" aria-label="Custom pole height in feet" hidden><input type="hidden" name="pole_height"><input type="hidden" name="pole_height_unit" value="ft"><small id="entry-height-unit-note">Minimum height is 30 ft; maximum is 10,000 ft.</small></label>
            </div>
        </fieldset></div></div>
        <div class="entry-identity-foot"><small id="entry-waypoint-status"></small><small id="entry-group-date-status" class="entry-inheritance"></small><small id="entry-conductor-copy-status" class="entry-inheritance"></small><small id="entry-equipment-copy-status" class="entry-inheritance"></small></div>
        <fieldset class="entry-compact-fieldset entry-count-fieldset"><legend>Consumer counts <span class="entry-legend-note">— blank means not entered; 0 means none</span></legend><p class="entry-phase-help" data-consumer-lock-note aria-live="polite" hidden></p><div class="entry-consumer-scroll" tabindex="0" role="region" aria-label="Consumer count fields"><div class="entry-consumer-fields">
            @foreach(\App\Services\Mdb\EntryLookups::CONSUMERS as $key=>$description)
                @if(in_array($key, \App\Services\Mdb\EntryLookups::SINGLE_PHASE_CONSUMERS, true))
                <div class="entry-consumer-phase-group" role="group" aria-label="{{ strtoupper($key) }} — {{ $description }} phase counts">
                    <strong title="{{ $description }}">{{ strtoupper($key) }}</strong>
                    <div class="entry-consumer-phase-inputs">
                        @foreach(['R','Y','B'] as $phase)<label>{{ $phase }}<input name="consumer_phases[{{ $key }}][{{ $phase }}]" type="number" min="0" max="1000000" step="1" inputmode="numeric" aria-label="{{ strtoupper($key) }} {{ $phase }} phase consumer count" disabled></label>@endforeach
                        <label>Total<input name="consumers[{{ $key }}]" type="number" min="0" max="1000000" step="1" inputmode="numeric" aria-label="{{ strtoupper($key) }} total consumer count" title="Enter a total directly when R, Y and B are blank; otherwise it is calculated." disabled></label>
                    </div>
                    <small data-consumer-legacy="{{ $key }}" hidden>Total only; phases not recorded.</small>
                </div>
                @else
                <label title="{{ $description }}"><strong>{{ strtoupper($key) }}</strong><input name="consumers[{{ $key }}]" type="number" min="0" max="1000000" step="1" aria-label="{{ strtoupper($key) }} — {{ $description }} consumer count" disabled></label>
                @endif
            @endforeach
            <label class="entry-intersection-field" title="Intersection, excluded from consumer total"><strong>Int</strong><input name="intersection" type="checkbox" value="1" aria-label="Intersection (Int)"></label>
        </div></div><div class="entry-count-foot"><span id="entry-consumer-total">Entered consumer total: 0</span><details><summary>Consumer code key</summary><p>@foreach(\App\Services\Mdb\EntryLookups::CONSUMERS as $key=>$description)<span><strong>{{ strtoupper($key) }}</strong>: {{ $description }}@if(!$loop->last) · @endif</span>@endforeach</p>Intersection is excluded from the total. PV counts remain separate in export.</details></div></fieldset>
        <details class="entry-pv"><summary>Optional PV details <span id="entry-pv-count"></span></summary><div id="entry-pv-records"></div><button type="button" class="btn btn-sm btn-light" id="entry-pv-add" data-pv-add disabled>Add PV record</button></details>
        <div id="entry-gpx-ambiguity" class="entry-source-resolution" hidden><label>GPX source / confirm match<select name="gpx_source_id" id="entry-gpx" aria-label="Select GPX source to confirm waypoint match"></select></label><small id="entry-gpx-help">Choose the GPX file containing this surveyed GPS point.</small></div>
        <div id="entry-topology-warning" class="entry-source-resolution" role="status" aria-live="polite" hidden></div>
        <div id="entry-span-elevation-warning" class="entry-source-resolution" role="status" aria-live="polite" hidden></div>
        <details class="entry-row-options"><summary>Row identity / section pairing <span id="entry-pair-caption"></span></summary><div class="entry-fields">
            <label>Complete waypoint<input name="composite_identifier" id="entry-composite" readonly tabindex="-1" placeholder="GGDDMMYYWWW"></label>
            <label><span>Section pair <span class="entry-required" aria-hidden="true">*</span></span><select required name="pair_number" id="entry-pair"></select></label>
        </div><div class="entry-paste-controls"><label>Paste Complete Waypoint<input id="entry-paste-waypoint" inputmode="numeric" maxlength="11" placeholder="01081026001" aria-label="Paste complete waypoint"></label><button type="button" id="entry-paste-apply" class="btn btn-sm btn-light">Apply waypoint</button><small id="entry-paste-rule"></small></div></details>
        <div class="entry-save-actions"><span id="entry-row-save-status" role="status" aria-live="polite"></span><button type="submit" class="btn btn-primary" id="entry-save-next">Save &amp; Add Next</button><button type="button" class="btn btn-light" id="entry-save-draft">Save Draft</button><button type="button" class="btn btn-light" id="entry-row-new">New row / cancel edit</button><small id="entry-tab-help">Tab follows PDF order; calculated phase is skipped. Ctrl+Enter: save &amp; next · Ctrl+S: save draft. Drafts may contain incomplete pairs.</small></div></form>
    </section>@endif
    <section class="card" id="entry-saved"><div class="row-card-head"><h2>Saved rows for active transformer</h2><span id="entry-saved-count"></span></div><div id="entry-saved-rows"></div><div id="entry-span-lengths" hidden></div><div id="entry-legacy-records"></div><a class="btn btn-light" data-entry-leave id="entry-review-link" href="{{ route('mdb-workflow.review', $batch) }}">Review saved survey</a></section>
    @include('mdb-workflow.partials.service-cables')
    @if($batch->staged_workflow && in_array($batch->survey_status, ['entry','returned'], true))
    @can('mdb-workflow.submit')<section class="card"><form id="entry-submit-form" method="POST" action="{{ route('mdb-workflow.survey.decision', $batch) }}">@csrf<input type="hidden" name="revision" value="{{ $batch->revision }}" data-entry-revision><input type="hidden" name="action" value="submit"><button type="button" id="entry-transformer-submit" class="btn btn-primary" @disabled($batch->transformers->isEmpty())>Submit Transformer</button><p class="mdb-note">Check and save the header and all S/E rows first. You can then enter another transformer from the same PDF or finish and submit the survey for verification.</p></form></section>@endcan
    @elseif($batch->staged_workflow)<p class="mdb-note">{{ $batch->workflow_label }}. Entry is locked. Use Review saved survey for workflow decisions or to reopen verified data for correction.</p>@endif
    @if($canEdit && !$batch->staged_workflow)<section class="card"><button type="button" id="entry-transformer-submit" class="btn btn-primary" @disabled($batch->transformers->isEmpty())>Submit Transformer</button><p class="mdb-note">Check and save the header and all S/E rows first.</p></section>@endif
    @if($canEdit)<dialog id="entry-next-transformer" class="entry-next-transformer" aria-labelledby="entry-next-transformer-title" aria-describedby="entry-next-transformer-help"><h2 id="entry-next-transformer-title">Enter another transformer from the same PDF?</h2><p id="entry-next-transformer-help"></p><div class="actions"><button type="button" id="entry-next-transformer-yes" class="btn btn-primary">Yes, enter another transformer</button><button type="button" id="entry-next-transformer-no" class="btn btn-light">No, go to MDB Creation &amp; Validation</button><button type="button" id="entry-next-transformer-cancel" class="btn btn-light">Keep reviewing</button></div></dialog>@endif
    <details class="card entry-source-files"><summary>Upload PDF + GPX / source processing</summary><div id="entry-sources-list"></div>
        @if($canUpload)<form method="POST" action="{{ route('mdb-workflow.sources.store', $batch) }}" enctype="multipart/form-data">@csrf<input type="hidden" name="revision" value="{{ $batch->revision }}" data-entry-revision><div class="entry-fields"><label><span>Add PDF or GPX <span class="entry-required" aria-hidden="true">*</span></span><input name="file" type="file" required accept=".pdf,.gpx"></label></div><div class="mdb-form-actions"><button class="btn btn-light">Upload source</button></div></form>@endif
        <a href="{{ route('mdb-workflow.advanced', $batch) }}#sources">Source versions and Google Drive import</a>
    </details><datalist id="entry-waypoint-options"></datalist>
    <section class="card" id="first-pair-coordinates"><h2>First S/E pair coordinates</h2>
        <p class="mdb-note">For each transformer, the first S point and first E point use the first E point's GPX latitude, longitude and recorded elevation. Save both rows and select the matching GPX for E. No separate coordinate entry is required for the first S point. Every later S/E pair uses its own GPX points.</p>
    </section>
    </div></div>
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/mdb-workflow.css') }}"><link rel="stylesheet" href="{{ asset('css/mdb-entry.css').'?v='.filemtime(public_path('css/mdb-entry.css')) }}">@endpush
@push('scripts')
<script>window.mdbEntryBoot = {{ \Illuminate\Support\Js::from($editorData + ['base_url' => route('mdb-workflow.show', $batch), 'index_url' => route('mdb-workflow.index'), 'settings_url' => route('mdb-workflow.config', $batch->project_id), 'pdfjs_url' => asset('vendor/pdfjs/build/pdf.min.mjs'), 'pdfjs_worker' => asset('vendor/pdfjs/build/pdf.worker.min.mjs'), 'pdfjs_assets' => asset('vendor/pdfjs').'/', 'storage_key' => 'mdb-entry:'.auth()->id().':'.$batch->id, 'can_configure' => auth()->user()->can('mdb-workflow.configure'), 'can_edit' => $canEdit, 'can_delete_transformer' => auth()->user()->role?->value === 'super_admin', 'active_transformer_id' => (int) request('transformer_id')]) }};</script><script src="{{ asset('js/mdb-entry.js').'?v='.filemtime(public_path('js/mdb-entry.js')) }}" type="module"></script>
@endpush
