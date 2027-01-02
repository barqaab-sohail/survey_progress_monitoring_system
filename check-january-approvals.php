<?php

use App\Models\Mdb\Revision;
use App\Models\Mdb\SurveyBatch;
use App\Services\Mdb\EngineeringConfiguration;
use App\Services\Mdb\SnapshotService;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli') {
    exit;
}

require __DIR__.'/vendor/autoload.php';
(require __DIR__.'/bootstrap/app.php')->make(Kernel::class)->bootstrap();

$snapshots = app(SnapshotService::class);
$revisions = [61 => 244, 69 => 272, 79 => 165, 80 => 288, 82 => 164, 83 => 289,
    93 => 273, 94 => 275, 99 => 280, 139 => 179, 140 => 161, 147 => 203,
    173 => 213, 210 => 254, 216 => 285, 218 => 224, 227 => 215, 229 => 291, 236 => 283];
foreach ($revisions as $id => $expected) {
    echo "Batch $id  ";
    try {
        $batch = SurveyBatch::findOrFail($id);
        $decision = $batch->decisions()->orderByDesc('id')->first();
        if ($decision?->decision !== 'approve' || (int) $decision->revision_id !== $expected) {
            echo "Expected production approval unavailable or superseded".PHP_EOL;
            continue;
        }
        $revision = Revision::where('batch_id', $id)->findOrFail($decision->revision_id);
        $saved = $revision->snapshot;
        $integrity = hash_equals($revision->sha256, $snapshots->hash($saved));
        $current = $snapshots->snapshot($batch, false);
        $config = $current['configuration'] ?? [];
        $current['configuration'] = $saved['configuration'] ?? null;
        $current['template'] = $saved['template'] ?? null;
        $current['batch']['revision'] = $revision->number;
        $current = app(EngineeringConfiguration::class)->apply($current);
        $current = json_decode(json_encode($current, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $changes = [];
        foreach (array_unique(array_merge(array_keys($saved), array_keys($current))) as $key) {
            if ($snapshots->hash([$saved[$key] ?? null]) !== $snapshots->hash([$current[$key] ?? null])) {
                $changes[] = $key;
            }
        }
        printf("status=%s verifier=%d revision_id=%d config=%s->%s approved_by=%s checksum=%s differences=%s\n",
            $batch->survey_status, $decision->decided_by, $revision->id,
            $saved['configuration']['revision'] ?? '-', $config['revision'] ?? '-',
            $config['approved_by'] ?? 'none', $integrity ? 'OK' : 'MISMATCH',
            implode(',', $changes) ?: 'none');
    } catch (Throwable $error) {
        echo "Check failed: ".get_class($error).PHP_EOL;
    }
}
