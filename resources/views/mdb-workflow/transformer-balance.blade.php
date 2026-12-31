@extends('layouts.app')
@section('title', 'Transformer Balance')
@section('content')
@php
    $columns = [
        'kmz' => 'KMZ', 'ht' => 'HT additions', 'total' => 'Total', 'entered' => 'With data',
        'entry_pending' => 'Entry pending', 'verification_pending' => 'Verification pending',
        'verified' => 'Verified', 'balance' => 'Balance',
    ];
@endphp
<div class="mdb-workflow mdb-entry-summary">
    <div class="page-head">
        <div>
            <h1>Transformer Balance</h1>
            <p>Each feeder includes KMZ transformers plus verified HT additions. Balance counts transformers still needing data entry or approval.</p>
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
                                @if(!$row['total'])
                                    <small>No transformers</small>
                                @elseif(!$row['balance'])
                                    <small>All verified</small>
                                @else
                                    <details>
                                        <summary>Pending codes</summary>
                                        @if($row['pending'])
                                            <p>Entry pending &mdash; {{ implode(', ', $row['pending']) }}</p>
                                        @endif
                                        @if($row['review'])
                                            <p>Verification pending &mdash; {{ implode(', ', $row['review']) }}</p>
                                        @endif
                                    </details>
                                @endif
                            </th>
                            @foreach($columns as $key => $label)
                                <td>{{ number_format($row[$key]) }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="9">No feeders with a completed KMZ import or verified HT update.</td></tr>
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
</div>
@endsection
