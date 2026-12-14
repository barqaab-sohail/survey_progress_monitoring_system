<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Use isolated SQLite :memory: for this source inspection.');
}
$file = 'C:/Users/sohai/Downloads/synergee_t-1040620014_batch-94_r368.json';
$hash = hash_file('sha256', $file);
$service = app(App\Services\Mdb\SynergeeTransfer::class);
$package = $service->read(file_get_contents($file));
$result = $service->inspect($package);
$transformer = collect($package['snapshot']['transformers'])->firstWhere('id', $package['scope']['transformer_id']);
$reviews = app(App\Services\Mdb\SpanElevationReview::class)->transformer($transformer, $package['snapshot']['waypoints']);
$extracted = json_decode(ltrim(file_get_contents(__DIR__.'/generated.json'), "\xEF\xBB\xBF"), true, 512, JSON_THROW_ON_ERROR);
$actual = collect($extracted['tables'])->firstWhere('name', 'InstSection')['rows'];
$expected = array_column($result['payload']['tables']['InstSection'] ?? [], null, 'SectionId');
$differences = [];
foreach ($actual as $section) {
    $target = $expected[$section['SectionId']] ?? null;
    if (! $target || abs($section['SectionLength_MUL'] - $target['SectionLength_MUL']) > 0.000001) {
        $differences[] = ['section_id' => $section['SectionId'], 'actual_length_m' => $section['SectionLength_MUL'], 'expected_length_m' => $target['SectionLength_MUL'] ?? null];
    }
}
$report = ['source_sha256' => $hash, 'source_unchanged' => $hash === hash_file('sha256', $file),
    'selected_transformer' => $transformer['code'], 'issues' => $result['issues'], 'warnings' => $result['warnings'],
    'payload_prepared' => $result['payload'] !== null, 'span_reviews' => $reviews,
    'expected_section_count' => count($expected), 'actual_section_count' => count($actual),
    'length_differences' => $differences, 'provenance' => $result['payload']['provenance'] ?? [],
    'export_revision' => $result['payload']['settings']['export_revision'] ?? null];
file_put_contents(__DIR__.'/source-validation.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode(['payload_prepared' => $report['payload_prepared'], 'issue_count' => count($report['issues']),
    'section_lengths_differ' => count($differences), 'span_count' => count($reviews), 'source_unchanged' => $report['source_unchanged']]).PHP_EOL;
