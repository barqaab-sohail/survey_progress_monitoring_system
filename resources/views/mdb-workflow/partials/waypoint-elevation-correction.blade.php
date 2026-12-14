@can('mdb-workflow.verify')
@php($effectiveWaypoint = app(\App\Services\Mdb\SpanElevationReview::class)->effective($waypoint->toArray()))
<details><summary>Correct GPX elevation with evidence</summary>
    <p>Current elevation: {{ $effectiveWaypoint['elevation'] ?? 'not recorded' }} m. Original GPX values remain preserved.</p>
    <form method="POST" action="{{ route('mdb-workflow.waypoints.corrections.store', [$batch, $waypoint]) }}">@csrf
        <input type="hidden" name="revision" value="{{ $batch->revision }}">
        <input type="hidden" name="latitude" value="{{ $effectiveWaypoint['latitude'] }}">
        <input type="hidden" name="longitude" value="{{ $effectiveWaypoint['longitude'] }}">
        <div class="mdb-fields">
            <label>Corrected elevation (m)<input name="elevation" type="number" min="-500" max="9000" step="any" value="{{ $effectiveWaypoint['elevation'] ?? '' }}"><small>Blank means explicitly unknown. Later spans then require an approved measured length.</small></label>
            <label>Evidence<input name="evidence" required minlength="3" maxlength="4000"></label>
            <label class="mdb-span-all">Reason<textarea name="reason" required minlength="5" maxlength="4000" rows="2"></textarea></label>
        </div><button class="btn btn-sm btn-primary">Record approved elevation correction</button>
    </form>
</details>
@endcan
