<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Use isolated SQLite :memory: for this read-only inspection.');
}
$file = 'C:/Users/sohai/Downloads/synergee_t-1190117021_batch-65_r954.json';
$hash = hash_file('sha256', $file);
$service = app(App\Services\Mdb\SynergeeTransfer::class);
$package = $service->read(file_get_contents($file));
$result = $service->inspect($package);
$transformer = collect($package['snapshot']['transformers'])->firstWhere('id', $package['scope']['transformer_id']);
$extracted = json_decode(ltrim(file_get_contents(__DIR__.'/generated.json'), "\xEF\xBB\xBF"), true, 512, JSON_THROW_ON_ERROR);
$actual = array_column(collect($extracted['tables'])->firstWhere('name', 'InstSection')['rows'], null, 'SectionId');
$expected = array_column($result['payload']['tables']['InstSection'] ?? [], null, 'SectionId');
$differences = [];
foreach (array_unique([...array_keys($actual), ...array_keys($expected)]) as $id) {
    if (! isset($actual[$id], $expected[$id]) || abs($actual[$id]['SectionLength_MUL'] - $expected[$id]['SectionLength_MUL']) > 0.000001) {
        $differences[] = ['section_id' => $id, 'actual_m' => $actual[$id]['SectionLength_MUL'] ?? null,
            'expected_m' => $expected[$id]['SectionLength_MUL'] ?? null];
    }
}
$method = App\Services\Mdb\SpanLengthMethod::fromConfiguration($package['snapshot']['configuration']);
$report = ['source_sha256' => $hash, 'source_unchanged' => $hash === hash_file('sha256', $file),
    'selected_transformer' => $transformer['code'], 'scope' => $package['scope'], 'length_method' => $method,
    'issues' => $result['issues'], 'warnings' => $result['warnings'], 'payload_prepared' => $result['payload'] !== null,
    'expected_section_count' => count($expected), 'actual_section_count' => count($actual), 'length_differences' => $differences,
    'provenance' => $result['payload']['provenance'] ?? [], 'export_revision' => $result['payload']['settings']['export_revision'] ?? null,
    'span_reviews' => app(App\Services\Mdb\SpanElevationReview::class)->transformer($transformer, $package['snapshot']['waypoints'], $method)];
file_put_contents(__DIR__.'/source-validation.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode(['length_method' => $method, 'payload_prepared' => $report['payload_prepared'],
    'issues' => count($report['issues']), 'expected_sections' => count($expected), 'length_differences' => count($differences),
    'source_unchanged' => $report['source_unchanged']]).PHP_EOL;
