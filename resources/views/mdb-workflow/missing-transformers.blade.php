@extends('layouts.app')
@section('title', 'Missing transformer register')
@section('content')
<div class="mdb-workflow missing-register">
    <div class="page-head">
        <div><h1>Missing transformer register</h1><p>Transformer survey references recorded during PDF data entry for later completion.</p></div>
        <div class="actions">
            <a class="btn btn-primary" href="{{ route('mdb-workflow.missing-transformers.export', $filters) }}">Export to Excel</a>
            <a class="btn btn-light" href="{{ route('mdb-workflow.index') }}">All batches</a>
        </div>
    </div>
    <form method="GET" class="card missing-register-filters">
        <div class="mdb-fields missing-filter-fields">
            <label>Status<select name="status">@foreach(['pending' => 'Pending', 'completed' => 'Completed', 'all' => 'All'] as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach</select></label>
            <label>Recorded user
                <select name="recorded_user">
                    <option value="">All recorded users</option>
                    @foreach($recordedUsers as $name)
                        <option value="{{ $name }}" @selected(($filters['recorded_user'] ?? null) === $name)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Feeder
                <select name="feeder_id">
                    <option value="">All feeders</option>
                    @foreach($feeders as $feeder)
                        <option value="{{ $feeder->id }}" @selected((int) ($filters['feeder_id'] ?? 0) === $feeder->id)>{{ $feeder->feeder_code }} | {{ $feeder->feeder_name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Batch
                <select name="batch_id">
                    <option value="">All batches</option>
                    @foreach($batches as $batch)
                        <option value="{{ $batch->id }}" @selected((int) ($filters['batch_id'] ?? 0) === $batch->id)>Batch #{{ $batch->id }}</option>
                    @endforeach
                </select>
            </label>
            <label>Search<input type="search" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="255" placeholder="Feeder, transformer, file or operator"></label>
            <div class="missing-filter-actions"><button type="submit" class="btn btn-primary">Apply filters</button><a class="btn btn-light" href="{{ route('mdb-workflow.missing-transformers.index') }}">Reset</a></div>
        </div>
    </form>
    <section class="card missing-register-results" aria-labelledby="missing-results-heading">
    <div class="missing-results-heading"><h2 id="missing-results-heading">{{ $status === 'all' ? 'All reports' : ucfirst($status).' reports' }}</h2><span>{{ number_format($records->total()) }} {{ $records->total() === 1 ? 'record' : 'records' }}</span></div>
    <div class="table-wrap"><table class="table missing-register-table"><caption class="missing-sr-only">Missing transformers and their completion history</caption><colgroup><col class="missing-col-feeder"><col class="missing-col-transformer"><col class="missing-col-file"><col class="missing-col-file"><col class="missing-col-recorder"><col class="missing-col-followup"></colgroup><thead><tr><th scope="col">Feeder code</th><th scope="col">Transformer code</th><th scope="col">PDF file name</th><th scope="col">GPX file name</th><th scope="col">Recorded by / date</th><th scope="col">Status / follow-up</th></tr></thead><tbody>
    @forelse($records as $record)
        <tr>
            <td data-label="Feeder code"><span class="missing-feeder-code">{{ $record->feeder_code }}</span></td>
            <td data-label="Transformer code"><strong class="missing-transformer-code">{{ $record->transformer_code }}</strong><a class="missing-batch-link" href="{{ route('mdb-workflow.show', $record->batch_id) }}#missing-transformers">Open batch #{{ $record->batch_id }} &rarr;</a></td>
            <td data-label="PDF file name"><span class="missing-file-name">{{ $record->pdf_name }}</span></td><td data-label="GPX file name"><span class="missing-file-name">{{ $record->gpx_name }}</span></td>
            <td data-label="Recorded by / date"><strong class="missing-recorder">{{ $record->recorder_name }}</strong><time class="missing-recorded-time" datetime="{{ $record->created_at->toIso8601String() }}">{{ $record->created_at->timezone('Asia/Karachi')->format('d M Y H:i') }}</time></td>
            <td data-label="Status / follow-up" class="missing-followup"><span class="missing-status missing-status-{{ $record->status }}">{{ ucfirst($record->status) }}</span>@if($record->notes)<div class="missing-report-notes"><small>Operator notes</small><p>{{ $record->notes }}</p></div>@endif
            @if($record->status === 'completed')
                <div class="missing-completion-history"><strong>Completion details</strong><p>{{ $record->completion_notes }}</p><small>{{ $record->completer_name }} · {{ $record->completed_at->timezone('Asia/Karachi')->format('d M Y H:i') }}</small></div>
            @elseif(auth()->user()->hasRole('super_admin'))
                <form class="missing-completion-form" method="POST" action="{{ route('mdb-workflow.missing-transformers.complete', [$record->batch_id, $record]) }}">@csrf @method('PUT')
                    <label for="completion-notes-{{ $record->id }}">Completion details <span aria-hidden="true">*</span></label>
                    <textarea id="completion-notes-{{ $record->id }}" name="completion_notes" required minlength="5" maxlength="4000" rows="3" aria-describedby="completion-help-{{ $record->id }}" placeholder="Enter where the transformer data was completed, e.g. batch number or updated record.">{{ old('completion_record_id') == $record->id ? old('completion_notes') : '' }}</textarea>
                    <input type="hidden" name="completion_record_id" value="{{ $record->id }}">
                    <small id="completion-help-{{ $record->id }}">Complete the survey entry before closing this report.</small>
                    <div class="missing-completion-actions"><button class="btn btn-success">Mark completed</button></div>
                </form>
            @endif</td>
        </tr>
    @empty<tr><td colspan="6" class="missing-empty"><strong>No reports found</strong><p>No missing transformer reports match these filters.</p><a href="{{ route('mdb-workflow.missing-transformers.index', ['status' => 'all']) }}">View all reports</a></td></tr>@endforelse
    </tbody></table></div></section>
    {{ $records->links() }}
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/mdb-workflow.css') }}"><link rel="stylesheet" href="{{ asset('css/mdb-missing-transformers.css').'?v='.filemtime(public_path('css/mdb-missing-transformers.css')) }}">@endpush
