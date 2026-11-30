@extends('layouts.app')
@section('title', 'Transformer PV Consumers')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/ht-updates.css').'?v='.filemtime(public_path('css/ht-updates.css')) }}">
@endpush
@section('content')
<div class="ht-update">
    <div class="page-head"><div><h1>Transformer PV consumers</h1><p>View PV consumer details saved during PDF data entry.</p></div></div>
    <section class="card">
        <h2>Select a transformer</h2>
        <p>Only completed surveys submitted for verification or already verified are listed. Surveys returned for correction are excluded.</p>
        <form method="GET" action="{{ route('pv-consumers.index') }}" class="ht-feeder-picker">
            <label for="pv-transformer">Transformer
                <select id="pv-transformer" name="transformer_id" required>
                    <option value="">Choose a transformer</option>
                    @foreach($transformers as $transformer)
                        <option value="{{ $transformer->id }}" data-transformer-code="{{ $transformer->code }}" @selected($selected?->id === $transformer->id)>{{ $transformer->code }} | {{ $transformer->batch->feeder?->feeder_code }} {{ $transformer->batch->feeder?->feeder_name }} | Batch #{{ $transformer->batch_id }} | {{ $transformer->batch->survey_date?->format('d/m/Y') }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="btn btn-primary">View PV consumers</button>
        </form>
        @if($transformers->isEmpty())<p>No completed surveys submitted for verification are available to you.</p>@endif
    </section>
    @if($selected)
        <section class="card">
            <h2>PV consumers — {{ $selected->code }}</h2>
            <p>{{ $selected->batch->feeder?->feeder_code }} | {{ $selected->batch->feeder?->feeder_name }} · Batch #{{ $selected->batch_id }} · {{ $records->count() }} saved PV consumer record(s)</p>
            <p>Submitted records may still be awaiting verification. A dash means the value was not recorded.</p>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>#</th><th>Consumer reference</th><th>Meter number</th><th>Solar capacity (kW)</th><th>Service load (kW)</th><th>Pole waypoint</th><th>PDF page</th><th>PDF row / reference</th><th>Remarks</th></tr></thead>
                <tbody>
                    @forelse($records as $pv)
                        <tr><td>{{ $loop->iteration }}</td><td>{{ ($pv['reference'] ?? '') !== '' ? $pv['reference'] : '—' }}</td><td>{{ ($pv['meter_number'] ?? '') !== '' ? $pv['meter_number'] : '—' }}</td><td>{{ $pv['installed_capacity_kw'] ?? '—' }}</td><td>{{ $pv['service_load_kw'] ?? '—' }}</td><td>{{ $pv['waypoint'] ?? '—' }}</td><td>{{ $pv['source_page'] ?? '—' }}</td><td>{{ $pv['source_row'] ?? '—' }}</td><td>{{ $pv['remarks'] ?? '—' }}</td></tr>
                    @empty
                        <tr><td colspan="9">No individual PV consumer details were recorded for this transformer. A PV count alone does not provide consumer details.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
        </section>
    @endif
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/pv-transformer-picker.js').'?v='.filemtime(public_path('js/pv-transformer-picker.js')) }}" defer></script>
@endpush
