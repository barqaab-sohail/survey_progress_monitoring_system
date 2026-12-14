@can('mdb-workflow.export')
@if($batch->approved_revision_id && $batch->approvedRevision)
@php
    $transferTransformers = $batch->approvedRevision->snapshot['transformers'] ?? [];
    $transferScope = old('transformer_id', count($transferTransformers) === 1 ? $transferTransformers[0]['id'] : ($active?->id ?? null));
@endphp
<section class="card"><h3>Generate SynerGEE MDB on Windows</h3>
    <p>Export this verified revision with its engineering settings, coordinates, original survey observations and clean MDB template. On your local Windows application, open <strong>JSON to SynerGEE</strong> and upload this file.</p>
    <form method="POST" action="{{ route('mdb-workflow.synergee-json.download-post', $batch) }}">@csrf
        <input type="hidden" name="revision_sha256" value="{{ $batch->approvedRevision->sha256 }}">
        <label>Export scope<select name="transformer_id"><option value="">Whole feeder (requires an approved consolidated mapping)</option>
        @foreach($transferTransformers as $t)<option value="{{ $t['id'] }}" @selected((string) $transferScope === (string) $t['id'])>{{ $t['code'] }}</option>@endforeach
        </select></label>
        @include('mdb-workflow.partials.survey-node-mode', ['surveyScope' => filled($transferScope) ? (int) $transferScope : null, 'surveyDefaultMode' => \App\Services\Mdb\SurveyNodeMode::POLES])
        <p class="mdb-note">Selecting a transformer downloads only its survey records and required waypoints. Whole feeder includes the complete verified batch. The clean MDB template stays included for offline conversion.</p>
        <button class="btn btn-primary" type="submit">Download SynerGEE JSON</button> <button class="btn btn-light" type="submit" formaction="{{ route('mdb-workflow.synergee-json.save-drive', $batch) }}">Save JSON to Google Drive</button>
    </form>
    <p>The local generator reports missing engineering inputs before creating the MDB. The data-entry JSON is a separate format.</p>
</section>
@endif
@endcan
