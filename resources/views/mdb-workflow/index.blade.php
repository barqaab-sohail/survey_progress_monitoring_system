@extends('layouts.app')
@section('title', 'MDB creation and verification')
@section('content')
@if(auth()->user()->hasAnyRole(['super_admin','project_manager']))<p><a class="btn btn-primary" href="{{ route('feeder-kmz.index', ['feeder_id' => request('feeder_id')]) }}">Feeder HT + approved LT</a></p>@endif
<div class="mdb-workflow">
    @if(auth()->user()->hasAnyRole(['super_admin','project_manager','management_viewer','survey_data_entry_operator','survey_data_verifier']))<p><a class="btn btn-light" href="{{ route('mdb-workflow.operator-progress') }}">Operator Daily Progress</a></p>@endif
    <p><a class="btn btn-light" href="{{ route('mdb-workflow.missing-transformers.index') }}">Missing transformer register</a></p>
    <p><a class="btn btn-primary" href="{{ route('mdb-workflow.data-entry-progress') }}">Transformer data entry progress</a></p>
    <nav class="mdb-tabs">
        @foreach(['entry'=>['edit','PDF Data Entry'], 'survey_verification'=>['surveyVerify','Data Verification'], 'mdb_creation'=>['generate','MDB Creation']] as $queue=>$details)
        @can('mdb-workflow.'.$details[0])<a href="{{ route('mdb-workflow.index', ['queue'=>$queue]) }}" @if(request('queue') === $queue) aria-current="page" @endif>{{ $details[1] }} ({{ $stageCounts[$queue] }})</a>@endcan
        @endforeach
    </nav>
    <div class="actions"><a class="btn btn-light" href="{{ route('mdb-workflow.index') }}">All batches / legacy records</a>@can('mdb-workflow.process')<a class="btn btn-light" href="{{ route('mdb-workflow.index', ['queue'=>'processing']) }}">Network processing</a>@endcan @can('mdb-workflow.analyze')<a class="btn btn-light" href="{{ route('mdb-workflow.index', ['queue'=>'mdb_verification']) }}">Final MDB verification</a>@endcan</div>
    <div class="page-head"><div><span class="eyebrow">Survey to engineering model</span><h1>MDB creation and verification</h1><p>Track source surveys, verified transformer networks, MDB outputs and SynerGEE acceptance.</p></div>
        @can('mdb-workflow.upload')<a class="btn btn-primary" href="{{ route('mdb-workflow.create') }}">Create survey batch</a>@endcan
    </div>
    <p class="mdb-note">Draft: {{ $stageCounts['draft'] }} &middot; Pending Verification: {{ $stageCounts['survey_verification'] }} &middot; Returned for Correction: {{ $stageCounts['returned'] }} &middot; Verified: {{ $stageCounts['verified'] }} &middot; MDB Created: {{ $stageCounts['created'] }}. Counts cover batches you can access.</p>
    <div class="mdb-metrics">
        @foreach(['surveyed_transformers'=>['Surveyed transformers','Transformer records'],'sections_entered'=>['Sections entered','Survey sections'],'awaiting_verification'=>['Awaiting verification','Survey batches'],'approved_transformers'=>['Approved transformers','Transformer records'],'export_failures'=>['Export failures','Export jobs'],'mdb_generated'=>['MDB generated','Current readable MDB outputs'],'analysis_accepted'=>['Analysis accepted','Currently accepted MDB outputs']] as $key=>$metric)
        <article class="card mdb-metric"><span class="kpi-label">{{ $metric[0] }}</span><strong class="kpi-value">{{ number_format($metrics[$key] ?? 0) }}</strong><small>{{ $metric[1] }}</small></article>
        @endforeach
        <article class="card mdb-metric"><span class="kpi-label">Validation checks</span><strong class="kpi-value">Per batch</strong><small>Open Review saved survey for current errors</small></article>
    </div>
    <p class="mdb-note">Transformer record counts and export output counts are separate. Open a batch to see validation errors linked to the source PDF page and row.</p>
    <section class="card"><h2>Find survey batches</h2><form method="GET" action="{{ route('mdb-workflow.index') }}" class="mdb-fields mdb-filter-grid">
        <input type="hidden" name="queue" value="{{ request('queue') }}">
        <label>Batch No.<input type="number" name="batch_id" min="1" step="1" value="{{ $filters['batch_id'] ?? '' }}" placeholder="e.g. 133"></label>
        <label>Project<select name="project_id"><option value="">All projects</option>@foreach($projects as $project)<option value="{{ $project->id }}" @selected((string) request('project_id') === (string) $project->id)>{{ $project->code }} | {{ $project->name }}</option>@endforeach</select></label>
        <label>Feeder<select name="feeder_id"><option value="">All feeders</option>@foreach($feeders as $feeder)<option value="{{ $feeder->id }}" @selected((string) request('feeder_id') === (string) $feeder->id)>{{ $feeder->feeder_code }} | {{ $feeder->feeder_name }}</option>@endforeach</select></label>
        <label>Transformer reference<input name="transformer" value="{{ request('transformer') }}" maxlength="100" placeholder="Code or name"></label>
        <label>User<select name="user_id"><option value="">All users</option>@foreach($batchUsers as $batchUser)<option value="{{ $batchUser->id }}" @selected((string) request('user_id') === (string) $batchUser->id)>{{ $batchUser->name }}</option>@endforeach</select></label>
        <label>Survey date from<input name="date_from" type="date" value="{{ request('date_from') }}"></label>
        <label>Survey date to<input name="date_to" type="date" value="{{ request('date_to') }}"></label>
        <label>Workflow status<select name="status"><option value="">All statuses</option>@foreach(['draft'=>'Draft','awaiting_verification'=>'Pending Verification','returned'=>'Returned for Correction','approved'=>'Verified','mdb_created'=>'MDB Created'] as $value=>$label)<option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>@endforeach</select></label>
        <label>PDF corrections<select name="pdf_corrections"><option value="">All batches</option><option value="open" @selected(request('pdf_corrections') === 'open')>Awaiting PDF correction</option><option value="resolved" @selected(request('pdf_corrections') === 'resolved')>Has resolved corrections</option></select></label>
        <div class="actions mdb-filter-actions"><button class="btn btn-primary">Apply filters</button><a class="btn btn-light" href="{{ route('mdb-workflow.index') }}">Reset</a></div>
    </form></section>
    <section class="card table-wrap"><table class="table mdb-batch-table"><thead><tr><th>Survey batch</th><th>Project / feeder</th><th>{{ auth()->user()->hasRole('super_admin') ? 'Assigned users / date' : 'User / date' }}</th><th>Transformer records</th><th>Source files</th><th>Workflow</th><th></th></tr></thead><tbody>
        @forelse($batches as $batch)
        <tr><td><strong>Batch #{{ $batch->id }}</strong><small>Revision {{ $batch->revision }}</small></td><td>{{ $batch->project?->name }}<small>{{ $batch->feeder?->feeder_code }} | {{ $batch->feeder?->feeder_name }}</small><small class="mdb-transformer-reference"><strong>Transformer No.:</strong> {{ $batch->transformers->pluck('code')->filter()->unique()->implode(', ') ?: 'Not entered' }}</small></td><td>@if(auth()->user()->hasRole('super_admin'))
            @if($batch->entryAssignee)<div>Data entry: {{ $batch->entryAssignee->name }}</div>@endif
            @if($batch->verificationAssignee)<div>Verification: {{ $batch->verificationAssignee->name }}</div>@endif
            @if($batch->mdbAssignee)<div>MDB creation: {{ $batch->mdbAssignee->name }}</div>@endif
        @else{{ $batch->entryAssignee?->name ?? $batch->entryOperator?->name ?? $batch->creator?->name ?? 'Unassigned' }}@endif<small>{{ $batch->survey_date?->format('d M Y') }}</small></td><td>{{ $batch->transformers_count ?? $batch->transformers->count() }}</td><td>{{ $batch->sources_count ?? $batch->sources->count() }}</td><td><span class="status mdb-status-{{ $batch->status }}">{{ $batch->workflow_label }}</span>@if($batch->open_pdf_corrections_count)<small class="mdb-open-correction"><a href="{{ route('mdb-workflow.show', $batch) }}#entry-corrections">{{ $batch->open_pdf_corrections_count }} awaiting PDF correction</a></small>@if($note = $batch->entryCorrections->first())<small>{{ $note->transformer_reference }} - {{ $note->reporter_name }}: {{ \Illuminate\Support\Str::limit($note->comment, 100) }}</small>@endif@endif
            @if($canManageReviews && array_key_exists($batch->id, $holders))
                @include('mdb-workflow.partials.review-access', ['holder' => $holders[$batch->id]])
            @elseif($holder = $holders[$batch->id] ?? null)
                <small>{{ $holder['id'] === auth()->id() ? ($holder['pending'] ? 'Reserved for you' : 'Your review') : 'In use by another verifier' }}</small>
            @endif
        </td><td class="mdb-batch-actions"><a class="btn btn-sm btn-light" href="{{ route(request('queue') === 'entry' || (!request('queue') && auth()->user()->can('mdb-workflow.edit')) ? 'mdb-workflow.show' : 'mdb-workflow.review', $batch) }}">Open batch</a>@if(auth()->user()->role?->value === 'super_admin')<form method="POST" action="{{ route('mdb-workflow.destroy', $batch) }}" data-mdb-confirm="Permanently delete PDF data entry Batch #{{ $batch->id }} ({{ $batch->sources->where('kind', 'pdf')->pluck('original_name')->implode(', ') ?: 'no PDF source name' }}) and all records belonging only to this batch? This cannot be undone.">@csrf @method('DELETE')<input type="hidden" name="confirmed" value="1"><button class="btn btn-sm btn-danger">Delete</button></form>@endif</td></tr>
        @empty<tr><td colspan="7" class="empty">No survey batches match these filters.</td></tr>@endforelse
    </tbody></table></section>
    {{ $batches->withQueryString()->onEachSide(1)->links('mdb-workflow.partials.pagination') }}
    @can('mdb-workflow.configure')
    <section class="card"><h2>Project engineering configuration</h2><div class="actions">@foreach($projects as $project)<a class="btn btn-light" href="{{ route('mdb-workflow.config', $project) }}">{{ $project->code }} settings and templates</a>@endforeach</div></section>
    @endcan
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/mdb-workflow.css').'?v='.filemtime(public_path('css/mdb-workflow.css')) }}">@endpush
@push('scripts')<script src="{{ asset('js/mdb-workflow.js') }}" defer></script>@endpush
