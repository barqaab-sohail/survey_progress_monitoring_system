<details class="card" id="missing-transformers">
    <summary><strong>Transformer not found? Record for later completion</strong> ({{ $batch->missingTransformers()->where('status', 'pending')->count() }} pending)</summary>
    <p class="mdb-note">Use this when transformer survey data exists in the PDF but the transformer cannot be found for entry. Your name and the recording time are saved automatically.</p>
    @if($canUpload && ($batch->staged_workflow || in_array($batch->status, ['draft', 'returned'], true)))
    <form id="missing-transformer-form" method="POST" action="{{ route('mdb-workflow.missing-transformers.store', $batch) }}">
        @csrf
        <input type="hidden" name="client_uuid" value="{{ \Illuminate\Support\Str::uuid() }}">
        <div class="entry-fields">
            <label>Feeder code<input value="{{ $batch->feeder?->feeder_code }}" readonly aria-readonly="true"></label>
            <label>Transformer code<input name="transformer_code" required maxlength="100" placeholder="Code as written in the PDF"></label>
            <label>PDF file name<input name="pdf_name" required maxlength="255" list="missing-transformer-pdfs" value="{{ $batch->sources->where('kind', 'pdf')->first()?->original_name }}"></label>
            <label>GPX file name<input name="gpx_name" required maxlength="255" list="missing-transformer-gpx" value="{{ $batch->sources->where('kind', 'gpx')->count() === 1 ? $batch->sources->where('kind', 'gpx')->first()?->original_name : '' }}"></label>
            <label>Notes / PDF page (optional)<textarea name="notes" maxlength="4000" rows="2"></textarea></label>
        </div>
        <datalist id="missing-transformer-pdfs">@foreach($batch->sources->where('kind', 'pdf') as $source)<option data-source-id="{{ $source->id }}" value="{{ $source->original_name }}">@endforeach</datalist>
        <datalist id="missing-transformer-gpx">@foreach($batch->sources->where('kind', 'gpx') as $source)<option value="{{ $source->original_name }}">@endforeach</datalist>
        <button type="submit" class="btn btn-primary">Save missing transformer</button>
        <p id="missing-transformer-message" role="status" aria-live="polite"></p>
    </form>
    @endif
    <p><a class="btn btn-light" data-entry-leave href="{{ route('mdb-workflow.missing-transformers.index') }}">View missing transformer register</a></p>
</details>
@push('scripts')
<script type="module" src="{{ asset('js/mdb-missing-transformers.js').'?v='.filemtime(public_path('js/mdb-missing-transformers.js')) }}"></script>
@endpush
