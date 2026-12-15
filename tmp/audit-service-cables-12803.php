<?php
// Read-only audit of the current local survey records. No survey data is changed.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Feeder;
use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\EntryRow;
use App\Models\Mdb\ServiceCable;
use App\Models\Mdb\SourceFile;
use App\Models\Mdb\Waypoint;
use App\Services\Mdb\ServiceCableService;
use App\Services\Mdb\SurveyWaypoint;

$feeder = Feeder::whereIn('feeder_code', ['12803', '012803'])->firstOrFail();
$batches = SurveyBatch::where('feeder_id', $feeder->id)->get()->keyBy('id');
$transformers = NetworkTransformer::whereIn('batch_id', $batches->keys())->get()->keyBy('id');
$rows = EntryRow::whereIn('transformer_id', $transformers->keys())->get()->keyBy('id');
$cables = ServiceCable::whereIn('transformer_id', $transformers->keys())->get();
$points = Waypoint::whereIn('batch_id', $batches->keys())->get()->keyBy('id');
$sources = SourceFile::whereIn('batch_id', $batches->keys())->get()->keyBy('id');
$bySource = [];
foreach ($points as $point) {
    $bySource[$point->batch_id][$point->source_file_id][$point->name][] = $point->attributesToArray();
}
$results = $errors = [];
$service = app(ServiceCableService::class);
$matcher = app(SurveyWaypoint::class);
foreach ($cables as $cable) {
    $transformer = $transformers[$cable->transformer_id];
    $batch = $batches[$transformer->batch_id];
    $row = $rows[$cable->entry_row_id] ?? null;
    $meter = $points[$cable->meter_waypoint_id] ?? null;
    $candidates = $row ? ($bySource[$batch->id][$row->gpx_source_id][$row->waypoint_reference] ?? []) : [];
    $matches = $row ? $matcher->matches($row->surveyData(), $candidates) : [];
    if (count($matches) !== 1 || ! $meter) {
        $errors[] = ['id' => $cable->id, 'transformer' => $transformer->code, 'pole_matches' => count($matches), 'meter_found' => (bool) $meter];
        continue;
    }
    $pole = $matches[0];
    try {
        $length = $service->length($cable->surveyData(), $pole, $meter->attributesToArray());
        $direct = $service->length([], $pole, $meter->attributesToArray());
    } catch (Throwable $error) {
        $errors[] = ['id' => $cable->id, 'transformer' => $transformer->code, 'error' => $error->getMessage()];
        continue;
    }
    $source = $sources[$cable->source_pdf_id] ?? null;
    $results[] = ['cable_id' => $cable->id, 'batch_id' => $batch->id, 'batch_status' => $batch->status,
        'transformer' => $transformer->code, 'transformer_id' => $transformer->id, 'enabled' => $transformer->service_cables_enabled,
        'pole_entry_id' => $row->id, 'pair_number' => $row->pair_number, 'pole_identity' => $row->composite_identifier,
        'pole_waypoint' => $row->waypoint_reference, 'meter_identity' => $cable->composite_identifier,
        'meter_waypoint' => $cable->waypoint_reference, 'category' => $cable->category, 'consumer_number' => $cable->consumer_number,
        'effective_length_m' => round($length, 3), 'direct_distance_m' => round($direct, 3),
        'length_source' => $cable->route_points ? 'recorded_route' : ($cable->measured_length_m !== null ? 'manual_measured' : 'pole_meter_coordinates'),
        'measured_length_m' => $cable->measured_length_m, 'route_length_m' => $cable->route_length_m,
        'pole_latitude' => $pole['latitude'], 'pole_longitude' => $pole['longitude'],
        'meter_latitude' => $meter->latitude, 'meter_longitude' => $meter->longitude,
        'source_pdf' => $source?->original_name, 'source_page' => $cable->source_page,
        'pole_source_page' => $row->source_page, 'pole_source_row' => $row->source_row,
        'gpx_source_id' => $cable->gpx_source_id];
}
usort($results, fn ($a, $b) => $b['effective_length_m'] <=> $a['effective_length_m']);
$counts = [];
foreach ([50, 100, 200, 500, 1000] as $threshold) {
    $flagged = array_filter($results, fn ($r) => $r['effective_length_m'] > $threshold);
    $counts['over_'.$threshold.'_m'] = ['records' => count($flagged), 'enabled_records' => count(array_filter($flagged, fn ($r) => $r['enabled']))];
}
$groups = [];
foreach ($results as $result) {
    if ($result['effective_length_m'] <= 100) continue;
    $key = $result['transformer'].'|'.$result['batch_id'];
    $groups[$key] ??= ['transformer' => $result['transformer'], 'batch_id' => $result['batch_id'], 'batch_status' => $result['batch_status'], 'enabled' => $result['enabled'], 'over_100_m' => 0, 'over_500_m' => 0, 'max_m' => 0];
    $groups[$key]['over_100_m']++;
    $groups[$key]['over_500_m'] += $result['effective_length_m'] > 500 ? 1 : 0;
    $groups[$key]['max_m'] = max($groups[$key]['max_m'], $result['effective_length_m']);
}
$summary = ['feeder' => $feeder->only(['id','feeder_code','feeder_name']), 'batches' => count($batches), 'transformers' => count($transformers),
    'service_cables' => count($cables), 'evaluated' => count($results), 'errors' => count($errors),
    'manual_length_records' => $cables->whereNotNull('measured_length_m')->count(), 'route_records' => $cables->filter(fn ($c) => ! empty($c->route_points))->count(),
    'thresholds' => $counts, 'groups_over_100_m' => array_values($groups)];
$directory = base_path('output/service-cable-audit-12803');
if (! is_dir($directory)) mkdir($directory, 0777, true);
file_put_contents($directory.'/audit.json', json_encode(['summary' => $summary, 'records' => $results, 'errors' => $errors], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
$handle = fopen($directory.'/service-cables.csv', 'w');
if ($results) {
    fputcsv($handle, array_keys($results[0]));
    foreach ($results as $result) fputcsv($handle, array_map(fn ($v) => is_bool($v) ? ($v ? 'yes' : 'no') : $v, $result));
}
fclose($handle);
echo json_encode(['summary' => $summary, 'largest_20' => array_slice($results, 0, 20), 'errors' => array_slice($errors, 0, 5)], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
