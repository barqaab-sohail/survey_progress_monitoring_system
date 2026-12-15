<?php

namespace App\Services\Mdb;

use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\Revision;
use Illuminate\Support\Facades\DB;

/** An approval covers one transformer's saved observations and referenced PDF/GPX data. */
class TransformerApproval
{
    public function __construct(private SnapshotService $snapshots, private TransformerSnapshotScope $scope) {}

    private function fingerprint(array $snapshot, int $transformerId): string
    {
        $selected = $this->scope->select($snapshot, $transformerId);

        // Batch revisions advance as other transformers are approved. Engineering
        // configuration has its own batch approval and must not alter PDF checks.
        return $this->snapshots->hash(array_intersect_key($selected, array_flip(['transformers', 'sources', 'waypoints'])));
    }

    public function state(SurveyBatch $batch, ?array $snapshot = null): array
    {
        $transformers = $batch->transformers()->orderBy('id')->get(['id', 'code']);
        $records = DB::table('mdb_workflow_transformer_approvals as approvals')
            ->leftJoin('users', 'users.id', '=', 'approvals.approved_by')->where('approvals.batch_id', $batch->id)
            ->select('approvals.*', 'users.name as verifier_name')->get()->keyBy('transformer_id');
        if ($batch->survey_status === 'awaiting_verification' && $records->isNotEmpty()) {
            $snapshot ??= $this->snapshots->snapshot($batch, false);
        }
        $items = [];
        foreach ($transformers as $transformer) {
            $record = $records[$transformer->id] ?? null;
            // Preserve approvals of batches completed before individual approval existed.
            $approved = $batch->survey_status === 'approved' || ($batch->survey_status === 'awaiting_verification' && $record
                && hash_equals($record->content_sha256, $this->fingerprint($snapshot, $transformer->id)));
            $items[$transformer->id] = ['id' => $transformer->id, 'code' => $transformer->code, 'approved' => (bool) $approved,
                'revision_id' => $approved ? ($record->revision_id ?? $batch->approved_revision_id) : null,
                'verifier_name' => $approved ? ($record->verifier_name ?? null) : null,
                'approved_at' => $approved ? ($record->approved_at ?? $batch->survey_verified_at) : null];
        }
        $approvedCount = count(array_filter($items, fn ($item) => $item['approved']));

        return ['items' => $items, 'approved' => $approvedCount, 'total' => count($items),
            'complete' => count($items) > 0 && $approvedCount === count($items),
            'next_id' => collect($items)->first(fn ($item) => ! $item['approved'])['id'] ?? null];
    }

    public function record(SurveyBatch $batch, int $transformerId, int $actorId, ?string $comments): array
    {
        $snapshot = $this->snapshots->snapshot($batch, false);
        DB::table('mdb_workflow_transformer_approvals')->updateOrInsert(
            ['batch_id' => $batch->id, 'transformer_id' => $transformerId],
            ['approved_by' => $actorId, 'content_sha256' => $this->fingerprint($snapshot, $transformerId),
                'comments' => $comments, 'approved_at' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);

        return $this->state($batch, $snapshot);
    }

    public function clear(SurveyBatch $batch): void
    {
        DB::table('mdb_workflow_transformer_approvals')->where('batch_id', $batch->id)->delete();
        $batch->exports()->whereNull('superseded_at')->update(['superseded_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    public function bindRevision(SurveyBatch $batch, int $transformerId, Revision $revision): void
    {
        DB::table('mdb_workflow_transformer_approvals')->where('batch_id', $batch->id)->where('transformer_id', $transformerId)
            ->update(['revision_id' => $revision->id]);
        $batch->exports()->where('transformer_id', $transformerId)->where('revision_id', '!=', $revision->id)->whereNull('superseded_at')
            ->update(['superseded_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    public function revision(SurveyBatch $batch, int $transformerId): ?Revision
    {
        $item = $this->state($batch)['items'][$transformerId] ?? null;

        return ($item['approved'] ?? false) && $item['revision_id'] ? Revision::find($item['revision_id']) : null;
    }

    public function hasReadyTransformer(SurveyBatch $batch): bool
    {
        return collect($this->state($batch)['items'])->contains(fn ($item) => $item['approved'] && $item['revision_id']);
    }

    public function revoke(SurveyBatch $batch, int $transformerId): void
    {
        DB::table('mdb_workflow_transformer_approvals')->where('batch_id', $batch->id)->where('transformer_id', $transformerId)->delete();
        $batch->exports()->where('transformer_id', $transformerId)->whereNull('superseded_at')
            ->update(['superseded_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    public function pruneInvalid(SurveyBatch $batch): void
    {
        if ($batch->survey_status !== 'awaiting_verification') return;
        $ids = $batch->transformerApprovals()->pluck('transformer_id');
        if ($ids->isEmpty()) return;
        $state = $this->state($batch);
        foreach ($ids as $id) {
            if (! ($state['items'][$id]['approved'] ?? false)) $this->revoke($batch, (int) $id);
        }
    }
}
