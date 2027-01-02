<?php

use App\Models\Mdb\Revision;
use App\Models\Mdb\SurveyBatch;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Mdb\ExportService;
use App\Services\Mdb\SnapshotService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    exit;
}

require __DIR__.'/vendor/autoload.php';
(require __DIR__.'/bootstrap/app.php')->make(Kernel::class)->bootstrap();

$snapshots = app(SnapshotService::class);
$revisions = [61 => 244, 69 => 272, 79 => 165, 80 => 288, 82 => 164, 83 => 289,
    93 => 273, 94 => 275, 99 => 280, 139 => 179, 140 => 161, 147 => 203,
    173 => 213, 210 => 254, 216 => 285, 218 => 224, 227 => 215, 229 => 291, 236 => 283];
$cablesOnly = ($argv[1] ?? '') === '--cables';
if ($cablesOnly) {
    $revisions = array_intersect_key($revisions, [79 => true, 82 => true]);
    array_splice($argv, 1, 1);
    $argc--;
} else {
    unset($revisions[79], $revisions[82]);
}
$apply = isset($argv[1]) && preg_match('/^--restore=([1-9][0-9]*)$/D', $argv[1], $matches);
if ($argc > 1 && (! $apply || $argc !== 2)) {
    exit("Usage: php check-january-approvals.php [--cables] [--restore=ADMIN_USER_ID]\n");
}
$actor = $apply ? User::findOrFail($matches[1]) : null;
if ($actor && ! $actor->can('mdb-workflow.configure')) {
    exit("Engineering administrator permission required.\n");
}
echo $apply ? "RESTORE January 1 approvals\n" : "PREVIEW ONLY - no batch updates\n";

// Show paths only. Keep customer and survey values out of terminal output.
function changedFields(array $before, array $after, string $prefix, array &$fields): void
{
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
        if (count($fields) >= 8) return;
        $path = $prefix.'.'.$key;
        if (! array_key_exists($key, $before) || ! array_key_exists($key, $after)) {
            $fields[] = $path;
        } elseif (is_array($before[$key]) && is_array($after[$key])) {
            changedFields($before[$key], $after[$key], $path, $fields);
        } elseif ($before[$key] !== $after[$key]) {
            $fields[] = $path;
        }
    }
}

function checkApproval(SurveyBatch $batch, int $expected, SnapshotService $snapshots, ?User $actor): string
{
    $id = $batch->id;
    $decision = $batch->decisions()->latest('id')->first();
    if ($decision?->decision !== 'approve' || (int) $decision->revision_id !== $expected) {
        return 'SKIP missing or superseded decision';
    }
    $revision = Revision::where('batch_id', $id)->findOrFail($expected);
    $saved = $revision->snapshot;
    if (! hash_equals($revision->sha256, $snapshots->hash($saved))) return 'SKIP saved checksum mismatch';
    $live = $snapshots->approvalView($batch, $saved, null);
    $live['batch']['revision'] = $revision->number;
    if (! hash_equals($revision->sha256, $snapshots->hash($live))) {
        $paths = [];
        changedFields($saved, $live, 'survey', $paths);
        return 'SKIP changed fields: '.implode(', ', $paths);
    }
    if ($batch->survey_status === 'approved' && (int) $batch->approved_revision_id === $expected) {
        return 'Already restored';
    }
    if (! $batch->staged_workflow || $batch->survey_status !== 'returned' || $batch->status !== 'draft'
        || $batch->approved_revision_id !== null || $batch->survey_verifier_id !== null
        || $batch->revision !== $revision->number + 1
        || ! in_array($batch->getRawOriginal('updated_at'), ['2027-01-01 21:40:30', '2027-01-01 21:40:31'], true)
        || ! str_starts_with((string) $batch->survey_remarks, 'Approval was invalidated because')
        || $batch->revisions()->where('number', '>', $revision->number)->exists()) {
        return 'SKIP outside original reset or edited later';
    }
    $counts = $decision->validation;
    $total = count($saved['transformers']);
    if (! $total || (int) ($counts['approved_transformers'] ?? 0) !== $total
        || (int) ($counts['total_transformers'] ?? 0) !== $total) return 'SKIP incomplete approval';
    $audit = AuditLog::where('auditable_type', SurveyBatch::class)->where('auditable_id', $id)
        ->where('action', 'mdb.survey_approve')->where('user_id', $decision->decided_by)
        ->where('created_at', '<', '2027-01-01 21:40:30')->latest('id')->first();
    $prior = $audit?->new_values;
    if ((int) ($prior['approved_revision_id'] ?? 0) !== $expected
        || (int) ($prior['revision'] ?? 0) !== $revision->number
        || ($prior['survey_status'] ?? null) !== 'approved'
        || (int) ($prior['survey_verifier_id'] ?? 0) !== (int) $decision->decided_by) {
        return 'SKIP approval audit differs';
    }
    // Use the verifier's original decision time (application timezone) in the UTC workflow field.
    $before = $batch->getAttributes();
    $batch->forceFill(['survey_status' => 'approved', 'status' => 'approved',
        'revision' => $revision->number, 'approved_revision_id' => $expected,
        'survey_verifier_id' => $decision->decided_by,
        'survey_verified_at' => $decision->created_at->copy()->utc()->format('Y-m-d H:i:s'),
        'survey_remarks' => $decision->comments]);
    $exports = app(ExportService::class);
    $exports->assertApprovedSnapshot($batch);
    foreach ($batch->transformerApprovals()->pluck('transformer_id') as $transformerId) {
        $exports->assertApprovedSnapshot($batch, (int) $transformerId);
    }
    if (! $actor) return "READY revision=$expected transformers=$total";
    // Preserve immutable decisions and superseded outputs. Only relink the existing approval.
    $changes = $batch->getDirty();
    $batch->saveOrFail();
    $log = app(AuditService::class)->record($actor, 'mdb.survey_approval_restored', $batch,
        array_intersect_key($before, $changes), $changes, 'Restored original approval after engineering configuration reset on 2027-01-01.');
    if (! $log) throw new RuntimeException('Could not record recovery audit.');
    return "RESTORED revision=$expected transformers=$total";
}

if (! method_exists($snapshots, 'approvalView')) {
    exit("Deploy the updated engineering export code before running this check.\n");
}
if ($apply && ! AuditLog::where('action', 'mdb.configuration_draft_saved')->where('auditable_id', 1)
    ->where('user_id', 1)->where('created_at', '2027-01-01 21:40:31')->exists()) {
    exit("January 1 configuration event missing. Recovery stopped.\n");
}

$processed = 0;
foreach ($revisions as $id => $expected) {
    try {
        $result = DB::transaction(function () use ($id, $expected, $snapshots, $actor) {
            $batch = SurveyBatch::whereKey($id)->lockForUpdate()->firstOrFail();
            return checkApproval($batch, $expected, $snapshots, $actor);
        });
        if (str_starts_with($result, $apply ? 'RESTORED' : 'READY')) $processed++;
        echo "Batch $id  $result\n";
    } catch (Illuminate\Validation\ValidationException $error) {
        echo "Batch $id  SKIP ".implode(' ', array_column($error->errors(), 0)).PHP_EOL;
    } catch (Throwable $error) {
        echo "Batch $id  SKIP ".get_class($error).' at '.basename($error->getFile()).':'.$error->getLine().PHP_EOL;
    }
}
echo ($apply ? 'Restored' : 'Ready').": $processed of ".count($revisions)." selected batches\n";
