<?php

use App\Services\Mdb\SynergeeTransfer;
use Illuminate\Contracts\Console\Kernel;

// Run against SQLite :memory: with APP_CONFIG_CACHE/APP_ROUTES_CACHE pointing to unused files.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Use an isolated SQLite in-memory connection for this check.');
}
$path = $argv[1];
$before = hash_file('sha256', $path);
$transfer = app(SynergeeTransfer::class);
$package = $transfer->read(file_get_contents($path));
$result = $transfer->inspect($package);
$reviews = app(App\Services\Mdb\SpanElevationReview::class)->transformer($package['snapshot']['transformers'][0], $package['snapshot']['waypoints']);
$elevation = array_values(array_filter($result['issues'], fn ($issue) => $issue['code'] === 'span_elevation_conflict'));
echo json_encode(['file' => basename($path), 'sha256' => $before, 'unchanged' => $before === hash_file('sha256', $path),
    'payload_blocked' => $result['payload'] === null, 'first_span_review' => $reviews[0] ?? null, 'elevation_issues' => $elevation], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
if (! $elevation || $result['payload'] !== null) {
    exit(1);
}
