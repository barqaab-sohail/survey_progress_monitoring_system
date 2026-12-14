<?php
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Use an isolated SQLite :memory: connection.');
}
$source = 'C:/Users/sohai/Downloads/synergee_t-1040620014_batch-94_r368.json';
$beforeHash = hash_file('sha256', $source);
$transfer = app(App\Services\Mdb\SynergeeTransfer::class);
$original = $transfer->read(file_get_contents($source));
$compact = $original;
unset($compact['sha256']);
$compact['version'] = 2;
$compact['snapshot'] = app(App\Services\Mdb\TransformerSnapshotScope::class)->select($original['snapshot'], $original['scope']['transformer_id']);
$precision = ini_get('serialize_precision');
ini_set('serialize_precision', '100');
try {
    $compact['snapshot_sha256'] = app(App\Services\Mdb\SnapshotService::class)->hash($compact['snapshot']);
    $compact['sha256'] = app(App\Services\Mdb\SnapshotService::class)->hash($compact);
} finally {
    ini_set('serialize_precision', $precision);
}
$json = json_encode($compact, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
$read = $transfer->read($json);
$oldReport = $transfer->inspect($original);
$newReport = $transfer->inspect($read);
$equal = $oldReport['payload'] !== null && $newReport['payload'] !== null && $oldReport['payload']['tables'] === $newReport['payload']['tables'];
if (! $equal) throw new RuntimeException('Scoped package changed the mapped MDB tables or has validation errors.');
file_put_contents(__DIR__.'/synergee_t-1040620014_batch-94_r368_compact.json', $json);
$summary = ['original_bytes' => filesize($source), 'compact_bytes' => strlen($json),
    'size_reduction_percent' => round((1 - strlen($json) / filesize($source)) * 100, 2),
    'original_transformers' => count($original['snapshot']['transformers']), 'compact_transformers' => count($compact['snapshot']['transformers']),
    'original_waypoints' => count($original['snapshot']['waypoints']), 'compact_waypoints' => count($compact['snapshot']['waypoints']),
    'selected_transformer' => $compact['scope']['transformer_codes'], 'mdb_tables_identical' => $equal,
    'original_file_unchanged' => $beforeHash === hash_file('sha256', $source), 'embedded_template_bytes_base64' => strlen($compact['template_base64']),
    'source_revision_sha256_preserved' => $original['source']['revision_sha256'] === $compact['source']['revision_sha256']];
file_put_contents(__DIR__.'/comparison.json', json_encode($summary, JSON_PRETTY_PRINT));
echo json_encode($summary, JSON_PRETTY_PRINT).PHP_EOL;
