@extends('layouts.app')
@section('title', 'GPX Length Calculator & KMZ Export')
@push('styles')<link rel="stylesheet" href="{{ asset('css/gpx-calculator.css').'?v='.filemtime(public_path('css/gpx-calculator.css')) }}">@endpush
@section('content')
<div class="page-head"><div><h1>GPX Length Calculator &amp; KMZ Export</h1><p>Measure surveyed routes and confirmed support spans, with optional elevation and sag.</p></div></div>
<section class="card gpx-panel" aria-labelledby="approved-transformers">
    <h2 id="approved-transformers">Approved transformers</h2>
    @if($verifiedFeeders->isEmpty() && !$searching)
        <p class="muted">No approved transformers are available for your feeders.</p>
    @else
        <p>Choose a feeder to list its approved transformers, or enter all or part of a transformer code to search across feeders.</p>
        <form method="GET" action="{{ route('gpx-calculator.index') }}" class="gpx-fields gpx-verified-filters">
            <label>Feeder
                <select name="verified_feeder_id" id="verified-feeder">
                    <option value="">All feeders</option>
                    @foreach($verifiedFeeders as $feeder)
                        <option value="{{ $feeder->id }}" @selected((int) $verifiedFeederId === $feeder->id)>{{ $feeder->feeder_code }} {{ $feeder->feeder_name }} &middot; {{ $feeder->project->code }}</option>
                    @endforeach
                </select>
            </label>
            <label>Transformer code
                <input type="search" name="code" value="{{ $verifiedCode }}" maxlength="100" spellcheck="false">
            </label>
            <div class="actions">
                <button class="btn btn-primary" type="submit">Find transformers</button>
                @if($searching)<a class="btn btn-light" href="{{ route('gpx-calculator.index') }}">Clear filters</a>@endif
            </div>
        </form>
        @if($verifiedTransformers->isNotEmpty())
            <form method="POST" action="{{ route('gpx-calculator.verified') }}" class="gpx-fields gpx-verified-results">
                @csrf
                <label>Approved transformer
                    <select name="transformer_id" required>
                        <option value="">Select transformer</option>
                        @foreach($verifiedTransformers as $transformer)
                            <option value="{{ $transformer['id'] }}" @selected((int) old('transformer_id', $verifiedTransformers->count() === 1 ? $transformer['id'] : null) === $transformer['id'])>
                                {{ $transformer['code'] }}@if($transformer['capacity'] !== null) ({{ $transformer['capacity'] }} kVA)@endif
                                &middot; {{ $transformer['feeder'] }} &middot; {{ $transformer['project'] }} &middot; Batch #{{ $transformer['batch_id'] }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <div class="actions">
                    <button class="btn btn-primary" type="submit" name="action" value="export">Export KMZ</button>
                    <button class="btn btn-light" type="submit" name="action" value="calculate">Calculate length</button>
                </div>
            </form>
        @elseif($searching)
            <p class="muted" role="status">No approved transformers match your search.</p>
        @endif
    @endif
</section>
<form class="card gpx-panel" method="POST" action="{{ route('gpx-calculator.store') }}" enctype="multipart/form-data">
    @csrf
    <h2>Upload a GPX file</h2>
    <div class="gpx-fields">
    <label>GPX file (up to 10 MB)<input type="file" name="gpx" accept=".gpx,application/gpx+xml,application/xml,text/xml" required></label>
    <label>Survey JSON (optional, up to 30 MB)<input type="file" name="survey_json" accept=".json,application/json"></label>
    <label class="gpx-field-wide">Transformer code (required if JSON contains multiple transformers)<input name="transformer_code" value="{{ old('transformer_code') }}" maxlength="100"></label>
    </div>
    <p class="muted">With survey JSON, S/E pairs define the spans and branches. Only the selected transformer's GPX waypoints are included. Disconnected or identical S/E entries must be corrected in data entry before importing. Confirm the imported connections before KMZ export.</p>
    <p class="muted">Routes and track segments retain their order and boundaries. Standalone waypoints need explicit span sequences. Elevation and sag are both off for every new upload.</p>
    @include('gpx-calculator.association')
    <button class="btn btn-primary" type="submit">Upload and inspect points</button>
</form>
<section class="card gpx-panel"><h2>Saved calculations</h2>
    <div class="table-wrap"><table class="table"><thead><tr><th>File</th><th>Project / feeder</th><th>Included spans</th><th>Final length</th><th>Updated</th></tr></thead><tbody>
    @forelse($calculations as $record)
        <tr><td><a href="{{ route('gpx-calculator.show', $record) }}">{{ $record->file_name }}</a></td><td>{{ $record->project?->code ?? 'Unlinked' }} / {{ $record->feeder?->feeder_code ?? '—' }}</td><td>{{ $record->result['valid_spans'] }} / {{ $record->result['span_count'] }}</td><td>{{ $record->result['final_m'] === null ? 'Needs review' : number_format($record->result['final_m'], 3).' m' }}</td><td>{{ $record->updated_at->timezone(config('app.timezone'))->format('d M Y H:i') }}</td></tr>
    @empty<tr><td colspan="5">Upload a GPX to start a calculation.</td></tr>@endforelse
    </tbody></table></div>{{ $calculations->links() }}
</section>
@endsection
@push('scripts')<script src="{{ asset('js/gpx-calculator.js').'?v='.filemtime(public_path('js/gpx-calculator.js')) }}" defer></script>@endpush
