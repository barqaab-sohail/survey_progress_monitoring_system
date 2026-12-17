@extends('layouts.app')
@section('title', 'Feeder Data Entry Summary')
@section('content')
@php
    $columns = [
        'entered' => 'Transformers with data',
        'completed' => 'Entry complete',
        'awaiting_verification' => 'Awaiting verification',
        'approved' => 'Approved',
        'consumers' => 'Total consumers',
        'approved_consumers' => 'Consumers on approved transformers',
    ];
@endphp
<div class="mdb-workflow mdb-entry-summary">
    <div class="page-head">
        <div>
            <h1>Feeder Data Entry Summary</h1>
            <p>{{ $rows->count() }} {{ $rows->count() === 1 ? 'feeder' : 'feeders' }} &middot; {{ now('Asia/Karachi')->format('d M Y, H:i') }} PKT</p>
        </div>
        <div class="actions">
            <button class="btn btn-light" type="button" onclick="window.print()">Print / Save PDF</button>
        </div>
    </div>

    <section class="card no-print">
        <form method="GET" action="{{ route('mdb-workflow.data-entry-summary') }}" class="mdb-fields mdb-summary-filters">
            <label>Feeder
                <select name="feeder_id">
                    <option value="">All feeders with survey batches</option>
                    @foreach($feeders as $feeder)
                        <option value="{{ $feeder->id }}" @selected($selected === $feeder->id)>{{ $feeder->feeder_code }} | {{ $feeder->feeder_name }} ({{ $feeder->project->code }})</option>
                    @endforeach
                </select>
            </label>
            <div class="actions">
                <button class="btn btn-primary" type="submit">Apply filter</button>
                <a class="btn btn-light" href="{{ route('mdb-workflow.data-entry-summary') }}">Reset</a>
            </div>
        </form>
    </section>

    <div class="mdb-metrics">
        @foreach (['entered' => 'Transformers with data', 'completed' => 'Entry complete', 'approved' => 'Approved transformers', 'consumers' => 'Total consumers recorded'] as $key => $label)
            <article class="card mdb-metric">
                <span class="kpi-label">{{ $label }}</span>
                <strong class="kpi-value">{{ number_format($totals[$key]) }}</strong>
            </article>
        @endforeach
    </div>

    <section class="card mdb-summary-table" aria-labelledby="feeder-summary-heading">
        <h2 id="feeder-summary-heading">Feeder breakdown</h2>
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
                                {{ $row['feeder']->feeder_code }} {{ $row['feeder']->feeder_name }}
                                <small>{{ $row['feeder']->project->code }}</small>
                            </th>
                            @foreach($columns as $key => $label)
                                <td>{{ number_format($row[$key]) }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No survey batches are available in this scope.</td></tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Total</th>
                        @foreach($columns as $key => $label)
                            <td><strong>{{ number_format($totals[$key]) }}</strong></td>
                        @endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    <p class="mdb-note">Each transformer counts once per feeder, using its latest survey with saved S/E rows or sections. Entry complete includes checked entries and surveys submitted for verification. Consumer totals use saved survey counts, including drafts. PV observations are tracked separately.</p>
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/mdb-workflow.css').'?v='.filemtime(public_path('css/mdb-workflow.css')) }}">@endpush
