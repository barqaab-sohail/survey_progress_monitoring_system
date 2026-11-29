<?php

namespace App\Services\Mdb;

use App\Models\Feeder;
use App\Models\Mdb\NetworkTransformer;
use App\Models\User;
use Illuminate\Support\Collection;

class DataEntryProgress
{
    public function feeders(User $user)
    {
        return Feeder::withImportedKmz()->when(
            ! $user->hasAnyRole(['super_admin', 'project_manager', 'management_viewer']),
            fn ($q) => $q->whereIn('id', app(WorkflowAccess::class)->visible($user)->select('feeder_id'))
        );
    }

    public function report(User $user, ?int $feederId = null): array
    {
        $feeders = $this->feeders($user)->when($feederId, fn ($q) => $q->whereKey($feederId))
            ->with(['transformers' => fn ($q) => $q->whereNotNull('kmz_import_id')])->orderBy('feeder_code')->get();
        $entries = NetworkTransformer::whereHas('batch', fn ($q) => $q->whereIn('feeder_id', $feeders->modelKeys()))
            ->whereIn('batch_id', app(WorkflowAccess::class)->visible($user)->select('id'))
            ->with(['batch.entryCorrections' => fn ($q) => $q->where('status', 'open')])
            ->withCount(['entryRows', 'entryRows as unchecked_rows_count' => fn ($q) => $q->where(fn ($q) => $q->where('manually_verified', false)->orWhereNull('manually_verified'))])
            ->get()->groupBy('batch.feeder_id');
        $rows = $feeders->map(function ($feeder) use ($entries) {
            $registry = $feeder->transformers->keyBy('id');
            $codes = [];
            foreach ($registry as $transformer) {
                foreach (array_filter([$transformer->transformer_code, $transformer->source_transformer_code,
                    $transformer->temporary_reference, ...($transformer->code_aliases ?? [])]) as $code) {
                    $codes[TransformerIdentity::key($code)][$transformer->id] = true;
                }
            }
            $states = [];
            foreach ($entries->get($feeder->id, collect()) as $entry) {
                $id = $entry->header['registered_transformer_id'] ?? null;
                if ($id === null) {
                    $matches = array_keys($codes[TransformerIdentity::key($entry->code)] ?? []);
                    $id = count($matches) === 1 ? $matches[0] : null;
                }
                if (! $registry->has($id)) continue;
                $batch = $entry->batch;
                $status = $batch->staged_workflow ? $batch->survey_status : $batch->status;
                $reviewed = ! empty($entry->header['manually_verified']) && $entry->unchecked_rows_count === 0;
                $correction = $batch->entryCorrections->contains(fn ($note) => $note->transformer_id == $entry->id
                    || (! $note->transformer_id && TransformerIdentity::key($note->transformer_reference ?? '') === TransformerIdentity::key($entry->code)));
                $complete = $entry->entry_rows_count > 0 && $status !== 'returned' && ! $correction
                    && ($reviewed || in_array($status, ['submitted', 'awaiting_verification', 'approved'], true));
                // Prefer a current draft/return over an older completed duplicate.
                $states[$id] = isset($states[$id]) ? $states[$id] && $complete : $complete;
            }
            $completed = count(array_filter($states));
            $imported = $registry->count();
            return ['feeder' => $feeder, 'imported' => $imported, 'completed' => $completed,
                'in_progress' => count($states) - $completed, 'not_started' => $imported - count($states),
                'pending' => $imported - $completed, 'percent' => $imported ? round(100 * $completed / $imported, 1) : 0];
        });

        return ['rows' => $rows, 'totals' => $this->totals($rows)];
    }

    private function totals(Collection $rows): array
    {
        $totals = [];
        foreach (['imported', 'completed', 'in_progress', 'not_started', 'pending'] as $key) $totals[$key] = $rows->sum($key);
        $totals['feeders'] = $rows->count();
        $totals['feeders_completed'] = $rows->filter(fn ($row) => $row['imported'] > 0 && $row['pending'] === 0)->count();
        $totals['feeders_pending'] = $rows->where('pending', '>', 0)->count();
        $totals['feeders_empty'] = $rows->where('imported', 0)->count();
        return $totals;
    }
}
