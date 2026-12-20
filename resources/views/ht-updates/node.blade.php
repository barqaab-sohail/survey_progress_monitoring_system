<fieldset data-ht-node class="ht-node">
<legend data-ht-node-label>{{ $nodeLabel ?? 'Intermediate HT pole' }}</legend>
<div class="ht-node-primary">
<label>Waypoint name<input name="nodes[{{ $i }}][waypoint]" value="{{ $node['waypoint'] ?? '' }}" maxlength="100" placeholder="Enter the survey waypoint name"></label>
@foreach(['latitude', 'longitude'] as $axis)<input type="hidden" name="nodes[{{ $i }}][{{ $axis }}]" value="{{ $node[$axis] ?? '' }}">@endforeach
<p data-ht-coordinate-status aria-live="polite">{{ isset($node['latitude'], $node['longitude']) ? 'Coordinates on file' : 'Coordinates will match from the survey sources.' }}</p>
</div>
<details class="ht-pole-details" @if(!($endpoint ?? false)) open @endif><summary>Optional pole and HT conductor details</summary><div class="ht-fields">
<label>Pole height (ft)<input type="number" step="any" min="0" max="1000" name="nodes[{{ $i }}][pole_height]" value="{{ $node['pole_height'] ?? '' }}"></label>
<label>Pole type<input name="nodes[{{ $i }}][pole_type]" value="{{ $node['pole_type'] ?? '' }}" maxlength="100"></label>
@foreach(['r','y','b'] as $phase)<label>HT phase {{ strtoupper($phase) }} conductor<select name="nodes[{{ $i }}][conductor_{{ $phase }}]"><option value="">Unknown / absent</option>@foreach(App\Services\Mdb\ApprovedWarehouse::selectableConductors() as $conductor)<option value="{{ $conductor }}" @selected(App\Services\Mdb\ApprovedWarehouse::selectableCode($node['conductor_'.$phase] ?? null) === $conductor)>{{ $conductor }}</option>@endforeach</select></label>@endforeach
</div></details>
<button type="button" data-ht-remove class="btn btn-light ht-remove" @if($endpoint ?? false) hidden @endif>Remove intermediate pole</button>
</fieldset>
