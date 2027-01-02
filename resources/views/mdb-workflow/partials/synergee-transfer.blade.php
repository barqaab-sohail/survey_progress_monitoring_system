@can('mdb-workflow.export')
@php
    $transferActive = $active ?? $selectedTransformer ?? null;
    $transferRevision = $generationRevision ?? ($batch->staged_workflow && $transferActive ? app(\App\Services\Mdb\TransformerApproval::class)->revision($batch, $transferActive->id) : $batch->approvedRevision);
    $transferTransformers = $transferRevision?->snapshot['transformers'] ?? [];
    $transferScope = $batch->staged_workflow ? ($transferActive?->id ?? null) : old('transformer_id', count($transferTransformers) === 1 ? $transferTransformers[0]['id'] : ($transferActive?->id ?? null));
@endphp
@if($transferRevision)
<section class="card" data-approved-transformer-generation><h3>Generate SynerGEE MDB on Windows</h3>
    <p>Download the verified survey with the current project engineering settings, coordinates, original survey observations and clean MDB template. On your local Windows application, open <strong>JSON to SynerGEE</strong> and upload this file.</p>
    <form method="POST" action="{{ route('mdb-workflow.synergee-json.download-post', $batch) }}">@csrf
        <input type="hidden" name="revision_sha256" value="{{ $transferRevision->sha256 }}">
        @if($batch->staged_workflow)
            <input type="hidden" name="transformer_id" value="{{ $transferScope }}">
            <p>Approved transformer: <strong>{{ $transferActive?->code }}</strong>. Select another transformer tab to generate another approved transformer.</p>
        @else
        <label>Export scope<select name="transformer_id"><option value="">Whole feeder (requires an approved consolidated mapping)</option>
        @foreach($transferTransformers as $t)<option value="{{ $t['id'] }}" @selected((string) $transferScope === (string) $t['id'])>{{ $t['code'] }}</option>@endforeach
        </select></label>
        @endif
        @include('mdb-workflow.partials.survey-node-mode', ['surveyScope' => filled($transferScope) ? (int) $transferScope : null, 'surveyDefaultMode' => \App\Services\Mdb\SurveyNodeMode::POLES])
        <p class="mdb-note">The transformer download includes its approved survey records, required waypoints and clean MDB template for offline conversion.</p>
        <button class="btn btn-primary" type="submit">Download SynerGEE JSON</button> <button class="btn btn-light" type="submit" formaction="{{ route('mdb-workflow.synergee-json.save-drive', $batch) }}">Save JSON to Google Drive</button>
    </form>
    <p>The local generator reports missing engineering inputs before creating the MDB. The data-entry JSON is a separate format.</p>
</section>
@endif
@endcan
