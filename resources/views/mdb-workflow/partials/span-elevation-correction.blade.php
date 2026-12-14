@if($selectedTransformer)
@php($registeredStart = app(\App\Services\Mdb\StartingPoleCoordinates::class)->registered($selectedTransformer->toArray()))
@if($registeredStart)
<section class="card" id="starting-elevation"><h2>Starting pole elevation</h2>
    <p>Registered transformer {{ $selectedTransformer->code }}: latitude {{ $registeredStart['latitude'] }}, longitude {{ $registeredStart['longitude'] }}; elevation <strong>{{ $registeredStart['elevation'] !== null ? $registeredStart['elevation'].' m' : 'not recorded' }}</strong>.</p>
    <p>When the KMZ starting elevation is missing or an unverified zero, the first-span model uses the first E GPX elevation at both ends as an assumed level span. The original KMZ value and both locations remain preserved. A documented starting elevation correction takes priority; a verified zero is not replaced. Later spans keep their own GPX elevations.</p>
    @can('mdb-workflow.verify')
    <details><summary>Record an approved starting elevation correction</summary>
        <form method="POST" action="{{ route('mdb-workflow.transformers.starting-elevation', [$batch, $selectedTransformer]) }}">@csrf
            <input type="hidden" name="revision" value="{{ $batch->revision }}">
            <div class="mdb-fields">
                <label>Verified elevation (m)<input name="elevation" type="number" min="-500" max="9000" step="any" value="{{ $registeredStart['elevation'] }}"><small>Leave blank only to approve it as unknown. Latitude and longitude stay unchanged.</small></label>
                <label>Evidence<input name="evidence" required minlength="3" maxlength="4000"></label>
                <label class="mdb-span-all">Reason<textarea name="reason" required minlength="5" maxlength="4000" rows="2"></textarea></label>
            </div><button class="btn btn-primary">Record correction and invalidate previous approval</button>
        </form>
    </details>
    @endcan
</section>
@endif
@endif
