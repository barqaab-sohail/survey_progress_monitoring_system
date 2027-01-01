@extends('layouts.app')
@section('title', 'Transformer Balance')
@section('content')
@php
    $columns = [
        'kmz' => 'Latest KMZ', 'ht' => 'Verified HT additions', 'total' => 'Total', 'entered' => 'With data', 'completed' => 'Entry completed',
        'entry_pending' => 'Entry pending', 'verification_pending' => 'Verification pending',
        'verified' => 'Verified', 'balance' => 'Balance',
    ];
@endphp
<div class="mdb-workflow mdb-entry-summary">
    <div class="page-head">
        <div>
            <h1>Transformer Balance</h1>
            <p>Each feeder includes transformers in its latest completed KMZ import plus verified HT additions. Entry pending includes missing and incomplete entries; verification pending includes completed entries awaiting approval.</p>
        </div>
    </div>
    <section class="card">
        <form method="GET" class="mdb-fields mdb-summary-filters">
            <label>Feeder
                <select name="feeder_id">
                    <option value="">All feeders</option>
                    @foreach($feeders as $feeder)
                        <option value="{{ $feeder->id }}" @selected($selected === $feeder->id)>{{ $feeder->feeder_code }} | {{ $feeder->feeder_name }} ({{ $feeder->project->code }})</option>
                    @endforeach
                </select>
            </label>
            <button class="btn btn-primary">Apply filter</button>
            <a class="btn" href="{{ route('mdb-workflow.transformer-balance.export', $selected ? ['feeder_id' => $selected] : []) }}">Export to Excel</a>
        </form>
    </section>
    <section class="card mdb-summary-table">
        <h2>Feeder breakdown</h2>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Feeder</th>
                        @foreach($columns as $label)
                            <th scope="col">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            <th scope="row">
                                {{ $row['feeder']->feeder_code }} {{ $row['feeder']->feeder_name }} ({{ $row['feeder']->project->code }})
                            </th>
                            @foreach($columns as $key => $label)
                                <td>{{ number_format($row[$key]) }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="10">No feeders with a completed KMZ import or verified HT update.</td></tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Total</th>
                        @foreach($columns as $key => $label)
                            <td>{{ number_format($totals[$key]) }}</td>
                        @endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>
    <section class="card">
        <h2>Transformer details by feeder</h2>
        <p>Batch numbers refer to the associated data-entry batch. A dash means no batch is available.</p>
        @forelse($rows as $row)
            <h3>{{ $row['feeder']->feeder_code }} | {{ $row['feeder']->feeder_name }} ({{ $row['feeder']->project->code }})</h3>
            @if(!$row['total'])
                <p>No transformers in the current baseline.</p>
            @endif
                @foreach(['pending' => 'Data entry pending', 'review' => 'Verification pending', 'verifiedTransformers' => 'Verified transformers'] as $key => $heading)
                    <h4>{{ $heading }} ({{ count($row[$key]) }})</h4>
                    @if(count($row[$key]))
                        <div class="table-wrap">
                            <table class="table">
                                <thead><tr><th>Transformer code</th><th>Batch no.</th><th>Source code / reference</th><th>Pole number</th><th>GPS waypoint</th><th>Capacity (kVA)</th><th>Coordinates</th></tr></thead>
                                <tbody>
                                    @foreach($row[$key] as $transformer)
                                        <tr>
                                            <td>{{ $transformer->transformer_code ?: '—' }}</td>
                                            <td>{{ $transformer->balance_batch_id ?? '—' }}</td>
                                            <td>{{ collect([$transformer->source_transformer_code, $transformer->temporary_reference])->filter()->unique()->join(' / ') ?: '—' }}</td>
                                            <td>{{ $transformer->pole_number ?: '—' }}</td>
                                            <td>{{ $transformer->gps_waypoint_number ?: '—' }}</td>
                                            <td>{{ $transformer->capacity_kva ?? '—' }}</td>
                                            <td>{{ $transformer->latitude !== null && $transformer->longitude !== null ? $transformer->latitude.', '.$transformer->longitude : '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p>None.</p>
                    @endif
                @endforeach
        @empty
            <p>No feeders to display.</p>
        @endforelse
    </section>
</div>
@endsection
