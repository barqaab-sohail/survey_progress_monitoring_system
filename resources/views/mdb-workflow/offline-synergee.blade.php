@extends('layouts.app')
@section('title', 'JSON to SynerGEE MDB')
@section('content')
<div class="mdb-workflow">
    <div class="page-head"><div><h1>JSON to SynerGEE MDB</h1><p>Generate a network model from a verified production survey on this Windows computer.</p></div></div>
    <section class="card"><h2>1. Select the production export</h2>
        <p>In production, open the verified survey and choose <strong>Download SynerGEE JSON</strong>. This file includes the frozen coordinates, engineering settings and clean template.</p>
        <form method="POST" action="{{ route('mdb-workflow.offline-synergee.preview') }}" enctype="multipart/form-data">@csrf
            <div class="mdb-fields">
                <label>SynerGEE JSON (up to 30 MB)<input type="file" name="file" accept=".json" required></label>
                <label>Service cable entries in MDB
                    <select name="survey_node_mode">
                        <option value="" @selected(old('survey_node_mode', '') === '')>Use setting from JSON (current behavior)</option>
                        <option value="poles" @selected(old('survey_node_mode', '') === 'poles')>Without service cable entries — consumers at poles</option>
                        <option value="customer_waypoints" @selected(old('survey_node_mode', '') === 'customer_waypoints')>With service cable entries — separate consumer rows</option>
                    </select>
                    <small>Without service cables, all consumer categories and loads stay at their poles. No consumer service cable rows are added to any MDB table. With service cables requires the surveyed customer details used by the existing export.</small>
                </label>
                <label>Original GPX (optional, up to 10 MB)<input type="file" name="gpx" accept=".gpx"><small>Checks it against the frozen source. Embedded verified coordinates are always used.</small></label>
            </div><button class="btn btn-primary">Check survey and engineering inputs</button>
        </form>
    </section>
    @isset($package)
    <section class="card"><h2>2. Review before generation</h2>
        <p><strong>Included data:</strong> {{ count($package['snapshot']['transformers']) }} transformer records and {{ count($package['snapshot']['waypoints']) }} survey waypoints.</p>
        @php($simpleMode = \App\Services\Mdb\GenerationMode::simple($package['snapshot']['configuration'] ?? null))
        <p><strong>MDB service cable entries:</strong> {{ $surveyNodeMode === 'customer_waypoints' ? 'With service cable entries — separate consumer rows' : 'Without service cable entries — consumers at poles' }}</p>
        <p>Survey type saved in JSON: {{ ($package['scope']['survey_node_mode'] ?? null) === 'customer_waypoints' ? 'Type 1 · Pole and customer waypoints' : 'Type 2 · Pole waypoints with customer counts' }}. The conversion choice above applies to this MDB.</p>
        <p><strong>Mode in uploaded JSON: {{ $simpleMode ? 'ON — Simple MDB Generation' : 'OFF — Full engineering validation' }}</strong></p>
        @php($spanLengthMethod = \App\Services\Mdb\SpanLengthMethod::fromConfiguration($package['snapshot']['configuration'] ?? null))
        <p><strong>Pole-span length method:</strong> {{ \App\Services\Mdb\SpanLengthMethod::label($spanLengthMethod) }}. Route coordinates, configured sag allowances and approved measured lengths are retained.@if($spanLengthMethod === 'horizontal') Recorded elevations are preserved as source evidence and excluded from calculated lengths.@endif</p>
        <p>{{ $simpleMode ? 'Missing engineering settings appear as optional review notes. Only the mandatory corrections below block generation.' : 'This file uses full engineering validation. To use Simple mode, enable it in the source project, verify and approve the updated survey, and download a fresh SynerGEE JSON.' }}</p>
        <p><strong>{{ implode(', ', $package['scope']['transformer_codes']) }}</strong> &middot; Batch {{ $package['source']['batch_id'] }} &middot; Revision {{ $package['source']['revision_number'] }}</p>
        <p>Feeder: {{ $package['source']['feeder_code'] ?? '-' }} {{ $package['source']['feeder_name'] ?? '' }} &middot; {{ $package['snapshot']['template']['synergee_version'] }}</p>
        <p>Exported {{ $package['source']['exported_at'] }}. {{ $gpxChecked ? 'The selected GPX matches the frozen source.' : 'Using coordinates and elevations embedded in the verified snapshot.' }}</p>
        <p>Engineering configuration revision in this JSON: <strong>{{ $package['snapshot']['configuration']['revision'] ?? 'Not recorded' }}</strong>. Changes saved in Engineering Configuration apply to a new verified export. After saving changes in the source project, verify and approve the survey again, download a fresh SynerGEE JSON, and upload it here.</p>
        @if(count($issues))
        <div class="alert alert-danger"><h3>Mandatory corrections — resolve in production, then verify and export again</h3><ul>
            @foreach($issues as $issue)<li>{{ $issue['message'] }} @if(isset($issue['transformer_id']))(Transformer #{{ $issue['transformer_id'] }})@endif @if(isset($issue['source_page']))(PDF page {{ $issue['source_page'] }})@endif @if(isset($issue['section_id']))(Section #{{ $issue['section_id'] }})@endif</li>@endforeach
        </ul></div>
        @else
            @php($transformerTypes = collect($payload['tables']['InstPrimaryTransformers'])->keyBy('UniqueDeviceId'))
            <h3>Transformer types in this export</h3>
            <div class="table-wrap"><table class="table"><thead><tr><th>Transformer</th><th>Survey capacity (kVA)</th><th>Equipment type for MDB</th></tr></thead><tbody>
                @foreach($package['snapshot']['transformers'] as $transformer)
                    @if(in_array($transformer['code'], $package['scope']['transformer_codes'], true))
                        @php($equipmentType = trim((string) ($transformerTypes->get($transformer['code'])['TransformerType'] ?? '')))
                        <tr><td>{{ $transformer['code'] }}</td><td>{{ $transformer['capacity_kva'] ?? 'Missing' }}</td><td>{{ $equipmentType !== '' ? $equipmentType : 'Missing from uploaded JSON' }}</td></tr>
                    @endif
                @endforeach
            </tbody></table></div>
            @if($transformerTypes->contains(fn ($row) => trim((string) ($row['TransformerType'] ?? '')) === ''))
                <div class="alert alert-warning">A transformer equipment type is missing from this JSON. Save the capacity-to-type mapping in the source project's Engineering Configuration, verify and approve the survey again, then download and upload a fresh SynerGEE JSON. Uploading the same file again retains its original settings.</div>
            @endif
            @if($modelReadiness)
                <h3>Model completeness: {{ $modelReadiness['complete'] ? 'listed inputs populated' : 'draft — model inputs still missing' }}</h3>
                <div class="table-wrap"><table class="table"><thead><tr><th>Model input</th><th>Populated records</th><th>Missing records</th></tr></thead><tbody>
                @foreach($modelReadiness['checks'] as $check)<tr><td>{{ $check['label'] }}</td><td>{{ $check['complete'] }} / {{ $check['total'] }}</td><td>{{ $check['missing'] }}</td></tr>@endforeach
                </tbody></table></div>
                @php($loadCheck = collect($modelReadiness['checks'])->firstWhere('label', 'Load demand and customer allocation'))
                @if(($loadCheck['missing'] ?? 0) > 0)
                    <div class="alert alert-warning">
                        <p><strong>Load demand is incomplete.</strong> Demand method in this JSON: {{ ($package['snapshot']['configuration']['load_assumptions']['mode'] ?? null) === 'category_rates' ? 'Central category rates' : (($package['snapshot']['configuration']['load_assumptions']['mode'] ?? null) === 'manual' ? 'Verified per-phase demand' : 'Not selected') }}.</p>
                        <p>In the source project's Engineering Configuration, under Load-demand mapping, choose Apply central category rates automatically and confirm the demand-method evidence. In Simple mode, select Confirm and apply Simple mode settings. Then verify and approve the survey again and upload a fresh SynerGEE JSON. Alternatively, supply verified per-phase demand using the manual method.</p>
                        <p>Configured per-category kVA rates are allocated across connected phases. This check requires customer allocation and kVA on each connected phase; kW and kvar remain unset for this method.</p>
                    </div>
                @endif
                <p>{{ $modelReadiness['acceptance'] }} @unless($modelReadiness['complete'])Simple mode can download this draft, but missing inputs must be completed before using it for electrical analysis.@endunless</p>
            @endif
            @if($surveyNodeMode === 'customer_waypoints')
                <p>Customer loads are assigned to their surveyed service connections.</p>
            @else
                <p>Consumer categories are combined into one load record per survey section.</p>
            @endif
            @if(count($payload['pv_records'] ?? []))
                <p><strong>PV review:</strong> Recorded PV requires a generator mapping and base-year phase outputs. PV customer consumption must be supplied separately through the approved load inputs; installed solar capacity is not a consumption estimate.</p>
            @endif
            <ul>@foreach($payload['tables'] as $table=>$rows)<li>{{ $table }}: {{ count($rows) }} records</li>@endforeach</ul>
            <form method="POST" action="{{ route('mdb-workflow.offline-synergee.download') }}">@csrf
                <input type="hidden" name="package" value="{{ $packageJson }}">
                <input type="hidden" name="survey_node_mode" value="{{ $surveyNodeMode }}">
                @if(count($conductorReview))
                    <fieldset class="card">
                        <legend>Review conductor replacements ({{ count($conductorReview) }})</legend>
                        <p>The surveyed pole sections below contain PVC 7/0.052 or PVC 19/0.083. Choose the correct conductor for each section. Previous and next suggestions follow connected pole sections, including across consecutive PVC entries.</p>
                        <p>The starting transformer link follows the first survey section's phase conductors and has no neutral conductor. Consumer service cables keep their configured conductors. Confirmed replacements apply to this MDB; the uploaded JSON and saved survey remain unchanged.</p>
                        <div class="table-wrap"><table class="table"><thead><tr><th>Section / endpoints</th><th>Entered conductor</th><th>Previous conductor</th><th>Next conductor</th><th>Replacement</th></tr></thead><tbody>
                            @foreach($conductorReview as $item)
                                @php($suggested = array_values(array_unique(array_column([...$item['previous'], ...$item['next']], 'code'))))
                                @php($selected = $conductorInputs[$item['key']] ?? (count($suggested) === 1 ? $suggested[0] : ''))
                                <tr>
                                    <td>{{ $item['section_id'] }}<small>{{ $item['from_node'] }} &rarr; {{ $item['to_node'] }}</small></td>
                                    <td>{{ $item['old'] }}<small>Fields: {{ $item['phases'] }}</small></td>
                                    @foreach(['previous', 'next'] as $direction)
                                        <td>@forelse($item[$direction] as $neighbor)<span>{{ $neighbor['code'] }}</span><small>Section {{ $neighbor['section_id'] }}</small>@empty No connected alternative @endforelse</td>
                                    @endforeach
                                    <td><label>Conductor for {{ $item['section_id'] }} ({{ $item['phases'] }})
                                        <select name="conductor_inputs[{{ $item['key'] }}]" required>
                                            <option value="">Choose replacement</option>
                                            @foreach(array_values(array_unique([...$suggested, ...$conductorOptions])) as $code)
                                                <option value="{{ $code }}" @selected($selected === $code)>{{ $code }}{{ in_array($code, $suggested, true) ? ' (connected section)' : '' }}</option>
                                            @endforeach
                                        </select>
                                    </label></td>
                                </tr>
                            @endforeach
                        </tbody></table></div>
                        <label class="mdb-check"><input type="checkbox" name="conductor_confirmed" value="1" required @checked($conductorConfirmed ?? false)>I reviewed and confirm these conductor replacements for the MDB.</label>
                    </fieldset>
                @endif
                @foreach($payload['tables']['InstMeterPoints'] as $meter)
                    @if($meter['Type'] === 'I' && $meter['Enabled'])
                        @php($key = $meter['SectionId'])
                        @php($input = $meterInputs[$key] ?? ['method' => 'calculated'])
                        <fieldset class="card">
                            <legend>Secondary meter {{ $key }}</legend>
                            <label>Source for base and annual meter readings
                                <select name="meter_inputs[{{ $key }}][method]" required>
                                    <option value="">Choose a source</option>
                                    <option value="measured" @selected(($input['method'] ?? '') === 'measured')>Use verified phase readings entered below</option>
                                    <option value="calculated" @selected(($input['method'] ?? '') === 'calculated')>Use the Cholistan calculation (only if approved for this transformer)</option>
                                    <option value="draft" @selected(($input['method'] ?? '') === 'draft')>Draft only — leave secondary readings blank</option>
                                </select>
                            </label>
                            <p>The calculation uses this transformer's year 0 section kVA per phase × 1.44 A/kVA and 80% power factor. Drafts require meter readings before Load Allocation.</p>
                            <details @if(($input['method'] ?? '') === 'measured') open @endif><summary>Enter verified readings</summary>
                                <div class="mdb-fields">
                                @foreach([1 => 'R', 2 => 'Y', 3 => 'B'] as $i => $phase)
                                    <label>{{ $phase }} current (A)<input type="number" min="0" step="any" name="meter_inputs[{{ $key }}][Phase{{ $i }}Value]" value="{{ $input['Phase'.$i.'Value'] ?? '' }}"></label>
                                    <label>{{ $phase }} power factor (%)<input type="number" min="0" max="100" step="any" name="meter_inputs[{{ $key }}][Phase{{ $i }}Value2]" value="{{ $input['Phase'.$i.'Value2'] ?? '' }}"></label>
                                @endforeach
                                </div>
                            </details>
                        </fieldset>
                    @endif
                @endforeach
                @foreach($meterErrors ?? [] as $message)<p class="alert alert-danger">{{ $message }}</p>@endforeach
                <button class="btn btn-primary">Generate and download SynerGEE MDB</button>
            </form>
        @endif
        @if(count($warnings))
            <details><summary>Non-blocking review notes ({{ count($warnings) }}) — these do not prevent MDB generation</summary>
                <ul>@foreach(collect($warnings)->groupBy('message') as $message => $notes)<li>{{ $message }} @if($notes->count() > 1)({{ $notes->count() }} occurrences)@endif</li>@endforeach</ul>
            </details>
        @endif
        <p>All table values, schema and model references are read back before delivery. Open the result in the target SynerGEE installation to check connectivity and load flow. No local survey database import is performed.</p>
    </section>
    @endisset
</div>
@endsection
@push('styles')<link rel="stylesheet" href="{{ asset('css/mdb-workflow.css') }}">@endpush
