@extends('layouts.app')
@section('title', 'HT Network Update - 11 kV feeder')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/ht-updates.css').'?v='.filemtime(public_path('css/ht-updates.css')) }}">
@endpush
@section('content')
<div class="ht-update">
<div class="page-head"><div><h1>HT Network Update - 11 kV feeder</h1><p>Select a feeder with an available imported KMZ to load its existing HT connections.</p></div><a class="btn btn-light" href="{{ route('ht-updates.index') }}">HT updates</a></div>
@if($errors->any())<div class="alert alert-danger"><strong>Correct the HT update:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if($selectionMessage)
    <div class="alert alert-warning" role="status">
        {{ $selectionMessage }}
        @if($selected && auth()->user()->can('viewAny', \App\Models\TransformerKmzImport::class))
            <a href="{{ \App\Filament\Resources\TransformerKmzImports\TransformerKmzImportResource::getUrl('index', panel: 'admin') }}">Open Transformer KMZ Imports</a>
        @endif
    </div>
@endif
@if($feeders->isEmpty() && !$selectionMessage)
    <section class="card">
        <p>No feeders with an available imported KMZ were found for your account.</p>
        @can('viewAny', \App\Models\TransformerKmzImport::class)
            <a href="{{ \App\Filament\Resources\TransformerKmzImports\TransformerKmzImportResource::getUrl('index', panel: 'admin') }}">Open Transformer KMZ Imports</a>
        @endcan
    </section>
@elseif($feeders->isNotEmpty() && !$update)
    <form method="GET" action="{{ route('ht-updates.create') }}" class="card ht-feeder-picker">
        <label>HT feeder (required)
            <select name="feeder_id" required>
                <option value="">Choose feeder</option>
                @foreach($feeders as $feeder)
                    <option value="{{ $feeder->id }}" @selected($selected?->id === $feeder->id)>{{ $feeder->feeder_code }} - {{ $feeder->feeder_name }}</option>
                @endforeach
            </select>
        </label>
        <button class="btn btn-light">Load HT feeder connections</button>
    </form>
@endif
@if($selected && count($network['features']))
@php($p = $update?->payload ?? [])
<form method="POST" enctype="multipart/form-data" action="{{ $update ? route('ht-updates.update', $update) : route('ht-updates.store') }}" id="ht-update-form" data-gpx-preview="{{ route('ht-updates.gpx-preview', $update ? [$update] : []) }}" data-add-pole="{{ request()->boolean('add_pole') && !$errors->any() ? '1' : '0' }}">
@csrf @if($update) @method('PUT') @endif
<input type="hidden" name="client_uuid" value="{{ old('client_uuid', $update?->client_uuid ?? (string) Illuminate\Support\Str::uuid()) }}">
<input type="hidden" name="base_revision" value="{{ old('base_revision', $update?->revision ?? 0) }}">
<input type="hidden" name="feeder_id" value="{{ $selected->id }}">
<input type="hidden" name="baseline_sha256" value="{{ $network['baseline_sha256'] }}">
<input type="hidden" name="route_row" id="ht-route-row" value="{{ (int) old('route_row', request('route_row', 0)) }}">
<section class="card">
    <h2>1. Survey PDF and GPX</h2>
    <div class="ht-fields">
        @foreach(['survey_pdf' => ['Survey PDF', 'pdf'], 'gps_gpx' => ['Survey GPX', 'gpx']] as $field => [$label, $kind])
            @php($source = $p['source_files'][$kind] ?? null)
            <div>
                <label>{{ $label }}<input type="file" name="{{ $field }}" accept=".{{ $kind }}" id="ht-{{ $kind }}-source" @if($source) data-attached @endif></label>
                @if($kind === 'pdf')
                    <a id="ht-open-pdf" class="btn btn-sm btn-light" target="_blank" rel="noopener" @if($source) href="{{ route('ht-updates.source', [$update, 'pdf']) }}" @else hidden @endif>Open survey PDF</a>
                @elseif($source)
                    <a href="{{ route('ht-updates.source', [$update, 'gpx']) }}">{{ $source['name'] }}</a>
                @endif
            </div>
        @endforeach
        @if($batches->isNotEmpty())
            <label>LT survey batch (optional)
                <select name="survey_batch_id">
                    <option value="">Choose a batch</option>
                    @foreach($batches as $batch)
                        <option value="{{ $batch->id }}" @selected((int) old('survey_batch_id', $p['survey_batch_id'] ?? request('batch_id')) === $batch->id)>Batch #{{ $batch->id }} · {{ $batch->survey_date->format('d M Y') }}</option>
                    @endforeach
                </select>
            </label>
        @endif
    </div>
</section>
<section class="card"><h2>HT feeder: {{ $selected->feeder_code }} - {{ $selected->feeder_name }}</h2>
<fieldset class="ht-kind-options"><legend>2. What do you want to add?</legend>
@foreach(['missing_transformer'=>['Transformer only — no new poles', 'Place a transformer on the existing HT network. No new poles or HT spans will be added to the KMZ.'], 'ht_extension'=>['New poles, then transformer', 'Extend from an existing HT connection, add poles in route order, and place the transformer at the end.']] as $key=>$option)
<label class="ht-kind-card"><input type="radio" name="kind" value="{{ $key }}" @checked(old('kind', $p['kind'] ?? 'missing_transformer') === $key) required><span><strong>{{ $option[0] }}</strong><small>{{ $option[1] }}</small></span></label>
@endforeach
</fieldset>
<div class="ht-fields">
<label>Responsible survey team (required)<select name="survey_team_id" required><option value="">Choose team</option>@foreach($teams->where('project_id', $selected->project_id) as $team)<option value="{{ $team->id }}" @selected((string) old('survey_team_id', $update?->survey_team_id ?? ($teams->where('project_id', $selected->project_id)->count() === 1 ? $teams->where('project_id', $selected->project_id)->first()->id : null)) === (string) $team->id)>{{ $team->name }}</option>@endforeach</select></label>
<label>HT transformer code (required)<input name="transformer_code" value="{{ old('transformer_code', $p['transformer_code'] ?? '') }}" maxlength="100" required @readonly($update)></label>
<label>Connect to existing approved HT feature (required)<select name="upstream_feature_id" id="ht-upstream" required><option value="">Choose upstream HT connection</option>@foreach($network['features'] as $feature)<option value="{{ $feature['id'] }}" data-waypoint="{{ $feature['waypoint'] ?? '' }}" @selected(old('upstream_feature_id', $p['upstream_feature_id'] ?? '') === $feature['id'])>{{ $feature['label'] }} [{{ $feature['id'] }}]</option>@endforeach</select></label>
</div></section>
<section class="card"><h2>3. Connection, poles and transformer</h2>
<p id="ht-route-help">Enter the existing connection first, then save each new pole in survey order. Select the transformer row when you reach the final waypoint.</p>
<p id="ht-route-summary" class="ht-route-summary" role="status" aria-live="polite"></p>
<div class="actions">
    <button type="button" id="ht-use-gpx" class="btn btn-light" hidden>Match waypoints from GPX</button>
</div>
<p id="ht-gpx-status" role="status" aria-live="polite" hidden></p>
<nav id="ht-route-points" class="actions ht-route-points" aria-label="HT route points" hidden></nav>
<div id="ht-nodes">@foreach(old('nodes', $p['nodes'] ?? [['waypoint'=>''], ['waypoint'=>'']]) as $node)
@include('ht-updates.node', ['node'=>$node, 'i'=>$loop->index, 'endpoint'=>$loop->first || $loop->last, 'nodeLabel'=>$loop->first ? 'Existing HT connection' : ($loop->last ? 'HT transformer' : 'Intermediate HT pole '.$loop->index)])
@endforeach</div>
<div class="actions">
    <button type="submit" name="entry_action" value="next" id="ht-save-next" class="btn btn-primary">Save &amp; Add Next</button>
    <button type="submit" name="entry_action" value="draft" class="btn btn-light">Save Draft</button>
    <button type="button" id="ht-add-node" class="btn btn-light" hidden>Add Pole</button>
</div></section>
<section class="card"><details><summary>Optional HT transformer details and evidence</summary>
<div class="ht-fields ht-optional-fields">
<label>Capacity (kVA)<select name="capacity_kva"><option value="">Unknown - field verification required</option>@foreach(App\Services\Mdb\ApprovedWarehouse::capacities() as $capacity)<option value="{{ $capacity }}" @selected((string) old('capacity_kva', $p['capacity_kva'] ?? '') === (string) $capacity)>{{ $capacity }} KVA</option>@endforeach</select></label>
@foreach(['make'=>'Make','location'=>'Location description','observed_on'=>'Observation date'] as $key=>$label)<label>{{ $label }}<input name="{{ $key }}" type="{{ $key === 'observed_on' ? 'date' : 'text' }}" value="{{ old($key, $p[$key] ?? '') }}"></label>@endforeach
<label>Mounting<select name="mounting"><option value="">Unknown</option>@foreach(['S.Pole','D.Pole','Pad'] as $mounting)<option @selected(old('mounting', $p['mounting'] ?? '') === $mounting)>{{ $mounting }}</option>@endforeach</select></label>
<label>Transformer phases<select name="phase"><option value="">Unknown</option>@foreach(['R','Y','B','R-Y','Y-B','R-B','R-Y-B'] as $phase)<option @selected(old('phase', $p['phase'] ?? '') === $phase)>{{ $phase }}</option>@endforeach</select></label>
<label class="ht-wide">Remarks<textarea name="remarks" maxlength="4000">{{ old('remarks', $p['remarks'] ?? '') }}</textarea></label>
<label class="ht-wide">HT photographs (JPEG/PNG, up to 1 MB each; three total)<input type="file" name="photos[]" accept="image/jpeg,image/png" multiple></label>
</div>
@if($update)<p>{{ count($p['photos'] ?? []) }} existing photographs will be retained.</p>@endif
</details></section><section class="card"><h2>4. Submit for verification</h2><p>GPX and KMZ matches supply coordinates. The reviewer resolves any remaining points before approval.</p><button type="submit" name="entry_action" value="submit" class="btn btn-primary">Submit HT Network Update for verification</button></section>
</form>
<template id="ht-node-template">@include('ht-updates.node', ['node'=>[], 'i'=>'__INDEX__'])</template>
<script src="{{ asset('js/ht-update-form.js').'?v='.filemtime(public_path('js/ht-update-form.js')) }}" defer></script>
@endif
</div>
@endsection
