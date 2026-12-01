@extends('layouts.app')
@section('title', 'Operator daily progress')
@section('content')
<div class="operator-progress">
    <div class="page-head"><div><span class="op-eyebrow">DATA ENTRY PERFORMANCE</span><h1>Operator daily progress</h1><p>@if($overall)Overall &middot; @endif{{ $from->format('d M Y') }}@if(!$from->isSameDay($to)) &ndash; {{ $to->format('d M Y') }}@endif <span class="op-timezone">Pakistan time</span></p></div><a class="btn btn-light" href="{{ request()->fullUrl() }}">Refresh progress</a></div>
    <form class="card op-filters" method="GET" action="{{ route('mdb-workflow.operator-progress') }}">
        @if($overall)<input type="hidden" name="period" value="overall">@endif
        <div class="op-filter-fields">
            <label>From date<input type="date" name="date_from" value="{{ $from->toDateString() }}" required @disabled($overall)></label>
            <label>To date<input type="date" name="date_to" value="{{ $to->toDateString() }}" required @disabled($overall)></label>
            @if($management)<label>Data entry operator<select name="operator_id"><option value="">All operators</option>@foreach($operators as $operator)<option value="{{ $operator->id }}" @selected($selected === (int)$operator->id)>{{ $operator->name }}</option>@endforeach</select></label>@endif
            <button class="btn btn-primary">View progress</button>
        </div>
        <nav class="op-date-shortcuts" aria-label="Quick date filters">
            @foreach(['Today'=>[$today,$today],'Yesterday'=>[$today->subDay(),$today->subDay()],'Last 7 days'=>[$today->subDays(6),$today],'Two weeks'=>[$today->subDays(13),$today],'Three weeks'=>[$today->subDays(20),$today]] as $label=>$range)
            <a @class(['op-date-chip','is-active'=>!$overall && $from->isSameDay($range[0]) && $to->isSameDay($range[1])]) href="{{ route('mdb-workflow.operator-progress', ['date_from'=>$range[0]->toDateString(),'date_to'=>$range[1]->toDateString(),'operator_id'=>$selected]) }}">{{ $label }}</a>
            @endforeach
            <a @class(['op-date-chip','is-active'=>$overall]) href="{{ route('mdb-workflow.operator-progress', ['period'=>'overall','operator_id'=>$selected]) }}">Overall</a>
        </nav>
        @if($overall)<p class="op-period-help">Overall includes all recorded transformer completions through today. Choose another period above to set custom dates.</p>@endif
    </form>
    <div class="op-totals">
        <article class="card op-total op-total-primary"><span>Transformers completed</span><strong>{{ number_format($totals['completed']) }}</strong><small>First entry completion confirmed</small></article>
        <article class="card op-total"><span>Operators with completions</span><strong>{{ $totals['with_completions'] }} <small>/ {{ $totals['operators'] }}</small></strong><small>Data entry operators in this report</small></article>
    </div>
    <div class="op-section-heading"><div><h2>{{ $management ? 'Operator work summary' : 'Your work summary' }}</h2><p>Completion counts are separate from verification approval.</p></div><span>{{ $people->count() }} {{ $people->count() === 1 ? 'operator' : 'operators' }}</span></div>
    <div class="op-people">
    @forelse($people as $person)
        <article class="card op-person">
            <header class="op-person-heading"><div class="op-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($person['operator']->name,0,1)) }}</div><div class="op-person-name"><h3>{{ $person['operator']->name }}</h3><p>@if($person['last_completed_at'])Last completion {{ $person['last_completed_at']->timezone('Asia/Karachi')->format('d M, h:i A') }}@else No transformers completed in this period @endif</p></div></header>
            <div class="op-person-metrics"><div class="op-completed"><strong>{{ $person['completed'] }}</strong><span>Transformers completed</span></div></div>
            @if($person['completed'])
            <details class="op-detail"><summary>Daily breakdown <span aria-hidden="true">+</span></summary><div class="op-daily-list">
                @foreach($person['days'] as $day)<div class="op-daily-row"><strong>{{ \Carbon\CarbonImmutable::parse($day['date'])->format('D, d M') }}</strong><span class="op-daily-completed">{{ $day['completed'] }} completed</span></div>@endforeach
            </div></details>
            @endif
            @if($person['completed_items'])
            <details class="op-detail"><summary>Completed transformers <span aria-hidden="true">+</span></summary><ul class="op-completed-list">
                @foreach($person['completed_items'] as $item)<li><div><strong>{{ $item['transformer']?->code ?? 'Transformer #'.$item['transformer_id'] }}</strong><small>{{ \Carbon\CarbonImmutable::parse($item['date'])->format('d M Y') }}@if($item['transformer']) &middot; Feeder {{ $item['transformer']->batch?->feeder?->feeder_code }}@endif</small></div>@if($item['transformer'] && $management && !auth()->user()->isManagementViewer())<a href="{{ route('mdb-workflow.review', ['batch'=>$item['transformer']->batch_id,'transformer_id'=>$item['transformer_id']]) }}">View batch &rarr;</a>@endif</li>@endforeach
            </ul></details>
            @endif
        </article>
    @empty<div class="card op-empty"><h3>No operators to show</h3><p>No data-entry operators were found.</p></div>@endforelse
    </div>
    <details class="card op-report-help"><summary>How this progress is counted</summary><p>A transformer is completed when its entry is first confirmed using Submit Transformer / Review &amp; save. It is credited to the data entry operator who confirmed it, on that date. Repeated confirmations do not add another completion. Verification approval is a separate step.</p><p>Dates use Pakistan time. This report uses retained completion history; completions without a recorded event cannot be reconstructed.</p></details>
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/mdb-operator-progress.css').'?v='.filemtime(public_path('css/mdb-operator-progress.css')) }}">@endpush
