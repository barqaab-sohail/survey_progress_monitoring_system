@extends('layouts.app')
@section('title', 'Transformer data entry progress')
@section('content')
<div class="mdb-workflow">
    <div class="page-head"><div><h1>Transformer data entry progress</h1><p>KMZ imported transformers compared with PDF data entry completed and work pending.</p></div><div class="actions"><a class="btn btn-light" href="{{ route('mdb-workflow.data-entry-summary') }}">Feeder Data Entry Summary</a><a class="btn btn-light" href="{{ route('mdb-workflow.index') }}">Survey batches</a></div></div>
    <section class="card"><form method="GET" action="{{ route('mdb-workflow.data-entry-progress') }}" class="mdb-fields"><label>Feeder<select name="feeder_id"><option value="">All accessible imported feeders</option>@foreach($feeders as $feeder)<option value="{{ $feeder->id }}" @selected((string) $selected === (string) $feeder->id)>{{ $feeder->feeder_code }} | {{ $feeder->feeder_name }}</option>@endforeach</select></label><div class="actions"><button class="btn btn-primary">Apply filter</button><a class="btn btn-light" href="{{ route('mdb-workflow.data-entry-progress') }}">Reset</a></div></form></section>
    <div class="mdb-metrics">
        @foreach(['feeders'=>'Imported feeders', 'feeders_completed'=>'Feeders completed', 'feeders_pending'=>'Feeders pending', 'imported'=>'Imported transformers', 'completed'=>'Data entry completed', 'pending'=>'Transformers pending', 'in_progress'=>'In progress / returned', 'not_started'=>'Not started'] as $key=>$label)
        <article class="card mdb-metric"><span class="kpi-label">{{ $label }}</span><strong class="kpi-value">{{ number_format($totals[$key]) }}</strong></article>
        @endforeach
    </div>
    <p class="mdb-note">Completed means the transformer header and all saved entry rows have been checked and saved, or its batch is submitted for verification or approved. Header-only entries, unchecked drafts, returned batches and open PDF corrections remain pending. Pending = in progress + not started. Each imported transformer is counted once within its feeder. Verification and MDB generation are separate stages.</p>
    @unless(auth()->user()->hasAnyRole(['super_admin', 'project_manager', 'management_viewer']))<p class="mdb-note">This report includes feeders and batches you can access. Entries in batches outside your access are not counted as completed.</p>@endunless
    @if($totals['feeders_empty'])<p class="mdb-note">{{ $totals['feeders_empty'] }} imported feeders have no current imported transformer records; they are excluded from completed and pending feeder counts.</p>@endif
    <section class="card table-wrap"><h2>Feeder-wise work summary</h2><table class="table"><thead><tr><th>Feeder</th><th>Imported transformers</th><th>Completed</th><th>In progress / returned</th><th>Not started</th><th>Total pending</th><th>Completion</th><th>Feeder status</th></tr></thead><tbody>
        @forelse($rows as $row)
        <tr><td><strong>{{ $row['feeder']->feeder_code }}</strong><small>{{ $row['feeder']->feeder_name }}</small></td><td>{{ number_format($row['imported']) }}</td><td>{{ number_format($row['completed']) }}</td><td>{{ number_format($row['in_progress']) }}</td><td>{{ number_format($row['not_started']) }}</td><td>{{ number_format($row['pending']) }}</td><td>{{ $row['percent'] }}%</td><td>{{ $row['imported'] === 0 ? 'No transformer records' : ($row['pending'] === 0 ? 'Completed' : 'Pending') }}</td></tr>
        @empty<tr><td colspan="8" class="empty">No completed KMZ imports found for the selected scope.</td></tr>@endforelse
    </tbody><tfoot><tr><th>Total</th>@foreach(['imported','completed','in_progress','not_started','pending'] as $key)<th>{{ number_format($totals[$key]) }}</th>@endforeach<th>{{ $totals['imported'] ? round(100 * $totals['completed'] / $totals['imported'], 1) : 0 }}%</th><th></th></tr></tfoot></table></section>
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/mdb-workflow.css') }}">@endpush
