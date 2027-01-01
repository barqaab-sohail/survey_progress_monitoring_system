<?php

namespace App\Services\Mdb;

use App\Models\Feeder;
use App\Models\Mdb\NetworkTransformer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DataEntryProgress
{
    public function __construct(private WorkflowAccess $access, private TransformerApproval $approvals) {}

    public function feeders(User $user)
    {
        return Feeder::withImportedKmz()->when(
            ! $user->hasAnyRole(['super_admin', 'project_manager', 'management_viewer']),
            fn ($q) => $q->whereIn('id', $this->access->visible($user)->select('feeder_id'))
        );
    }

    public function report(User $user, ?int $feederId = null): array
    {
        $feeders = $this->feeders($user)->when($feederId, fn ($q) => $q->whereKey($feederId))
            ->with(['transformers' => fn ($q) => $q->whereNotNull('kmz_import_id')])->orderBy('feeder_code')->get();
        $entries = $this->entries($user, $feeders)->get()->groupBy('batch.feeder_id');
        $rows = $feeders->map(function ($feeder) use ($entries) {
            $registry = $feeder->transformers->keyBy('id');
            $codes = $this->registeredCodes($registry);
            $states = [];
            foreach ($entries->get($feeder->id, collect()) as $entry) {
                $id = $this->registeredId($entry, $codes);
                if (! $registry->has($id)) continue;
                $complete = $entry->entry_rows_count > 0 && $this->completed($entry, $this->status($entry));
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

    public function summaryFeeders(User $user): Builder
    {
        return Feeder::whereIn('id', $this->access->visible($user)->select('feeder_id'))
            ->with('project:id,code')->orderBy('feeder_code')->orderBy('id');
    }

    public function summary(User $user, ?int $feederId = null): array
    {
        $feeders = $this->summaryFeeders($user)->when($feederId, fn ($q) => $q->whereKey($feederId))
            ->with('transformers:id,feeder_id,transformer_code,source_transformer_code,temporary_reference,code_aliases')->get();
        $entries = $this->observedEntries($user, $feeders)
            ->withSum(['consumers as recorded_consumers' => fn ($q) => $q->where('category', '!=', 'pv')], 'count')
            ->get()->groupBy('batch.feeder_id');

        $metrics = ['entered', 'completed', 'approved', 'awaiting_verification', 'consumers', 'approved_consumers'];
        $partialApprovals = [];
        $rows = $feeders->map(function ($feeder) use ($entries, $metrics, &$partialApprovals) {
            $registry = $feeder->transformers->keyBy('id');
            $current = $this->latestEntries($entries->get($feeder->id, collect()), $registry);
            $row = ['feeder' => $feeder] + array_fill_keys($metrics, 0);
            foreach ($current as $entry) {
                $status = $this->status($entry);
                $consumers = (int) $entry->recorded_consumers;
                $row['entered']++;
                $row['consumers'] += $consumers;
                if (! $this->completed($entry, $status)) {
                    continue;
                }

                $row['completed']++;
                if ($this->approved($entry, $status, $partialApprovals)) {
                    $row['approved']++;
                    $row['approved_consumers'] += $consumers;
                } elseif (in_array($status, ['submitted', 'awaiting_verification'], true)) {
                    $row['awaiting_verification']++;
                }
            }

            return $row;
        });

        return [
            'rows' => $rows,
            'totals' => collect($metrics)->mapWithKeys(fn ($metric) => [$metric => $rows->sum($metric)])->all(),
        ];
    }

    private function observedEntries(User $user, Collection $feeders): Builder
    {
        return $this->entries($user, $feeders)
            ->where(fn ($q) => $q->has('entryRows')->orHas('sections'))
            ->with(['batch.approvedRevision:id,batch_id,number', 'approval:id,batch_id,transformer_id,revision_id']);
    }

    private function latestEntries(Collection $entries, Collection $registry): Collection
    {
        $codes = $this->registeredCodes($registry);

        return $entries->sortByDesc(fn ($entry) => [$entry->batch->survey_date->toDateString(), $entry->batch_id, $entry->id])
            ->unique(function ($entry) use ($codes, $registry) {
                $id = $this->registeredId($entry, $codes);

                return $registry->has($id) ? 'registered:'.$id : 'code:'.TransformerIdentity::key($entry->code);
            });
    }

    public function balanceFeeders(): Builder
    {
        return Feeder::with('project:id,code')->where(fn ($q) => $q->withImportedKmz()
            ->orWhereIn('id', \App\Models\HtNetworkUpdate::where('status', 'verified')->select('feeder_id')))
            ->orderBy('feeder_code');
    }

    public function balance(User $user, ?int $feederId): array
    {
        $feeders = $this->balanceFeeders()->when($feederId, fn ($q) => $q->whereKey($feederId))
            ->with(['transformers:id,feeder_id,kmz_import_id,transformer_code,source_transformer_code,temporary_reference,code_aliases,pole_number,gps_waypoint_number,capacity_kva,latitude,longitude',
                'transformerKmzImports' => fn ($q) => $q->where('status', 'completed')->orderByDesc('imported_at')->orderByDesc('id')])->get();
        $ht = \App\Models\HtNetworkUpdate::where('status', 'verified')->whereIn('feeder_id', $feeders->modelKeys())
            ->get(['feeder_id', 'transformer_id'])->groupBy('feeder_id');
        $entries = $this->observedEntries($user, $feeders)->get()->groupBy('batch.feeder_id');
        $emptyEntries = $this->entries($user, $feeders)->doesntHave('entryRows')->doesntHave('sections')
            ->get()->groupBy('batch.feeder_id');
        $partialApprovals = [];
        $rows = $feeders->map(function ($feeder) use ($entries, $emptyEntries, $ht, &$partialApprovals) {
            $registry = $feeder->transformers->keyBy('id');
            $latestImport = $feeder->transformerKmzImports->first();
            $imported = $latestImport ? $registry->where('kmz_import_id', $latestImport->id) : collect();
            $added = $registry->whereNotIn('id', $imported->keys())
                ->whereIn('id', $ht->get($feeder->id, collect())->pluck('transformer_id'));
            $expected = $imported->union($added);
            $codes = $this->registeredCodes($registry);
            $current = $this->latestEntries($entries->get($feeder->id, collect()), $registry)
                ->keyBy(fn ($entry) => $this->registeredId($entry, $codes));
            $empty = $this->latestEntries($emptyEntries->get($feeder->id, collect()), $registry)
                ->keyBy(fn ($entry) => $this->registeredId($entry, $codes));
            $pending = [];
            $review = [];
            $verifiedTransformers = [];
            $entered = 0;
            foreach ($expected as $id => $transformer) {
                $entry = $current->get($id);
                $transformer->setAttribute('balance_batch_id', $entry?->batch_id ?? $empty->get($id)?->batch_id);
                if ($entry) {
                    $entered++;
                }
                if (! $entry || ! $this->completed($entry, $this->status($entry))) {
                    $pending[] = $transformer;
                } elseif (! $this->approved($entry, $this->status($entry), $partialApprovals)) {
                    $review[] = $transformer;
                } else {
                    $verifiedTransformers[] = $transformer;
                }
            }

            return compact('feeder', 'entered', 'pending', 'review', 'verifiedTransformers') + [
                'kmz' => $imported->count(), 'ht' => $added->count(), 'total' => $expected->count(),
                'entry_pending' => count($pending), 'completed' => $expected->count() - count($pending), 'verification_pending' => count($review),
                'verified' => $expected->count() - count($pending) - count($review),
                'balance' => count($pending) + count($review),
            ];
        });

        $metrics = ['kmz', 'ht', 'total', 'entered', 'completed', 'entry_pending', 'verification_pending', 'verified', 'balance'];

        return ['rows' => $rows, 'totals' => collect($metrics)->mapWithKeys(fn ($key) => [$key => $rows->sum($key)])->all()];
    }

    private function entries(User $user, Collection $feeders): Builder
    {
        return NetworkTransformer::whereIn('batch_id', $this->access->visible($user)
            ->whereIn('feeder_id', $feeders->modelKeys())->select('id'))
            ->with(['batch.entryCorrections' => fn ($q) => $q->where('status', 'open')])
            ->withCount([
                'entryRows',
                'entryRows as unchecked_rows_count' => fn ($q) => $q->where(fn ($q) => $q->where('manually_verified', false)
                    ->orWhereNull('manually_verified')),
            ]);
    }

    private function registeredCodes(Collection $registry): array
    {
        $codes = [];
        foreach ($registry as $transformer) {
            foreach (array_filter([$transformer->transformer_code, $transformer->source_transformer_code,
                $transformer->temporary_reference, ...($transformer->code_aliases ?? [])]) as $code) {
                $codes[TransformerIdentity::key($code)][$transformer->id] = true;
            }
        }

        return $codes;
    }

    private function registeredId(NetworkTransformer $entry, array $codes): int|string|null
    {
        if (isset($entry->header['registered_transformer_id'])) {
            return $entry->header['registered_transformer_id'];
        }
        $matches = array_keys($codes[TransformerIdentity::key($entry->code)] ?? []);

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function status(NetworkTransformer $entry): ?string
    {
        return $entry->batch->staged_workflow ? $entry->batch->survey_status : $entry->batch->status;
    }

    private function completed(NetworkTransformer $entry, ?string $status): bool
    {
        $reviewed = ! empty($entry->header['manually_verified']) && $entry->unchecked_rows_count === 0;
        $correction = $entry->batch->entryCorrections->contains(fn ($note) => $note->transformer_id == $entry->id
            || (! $note->transformer_id && TransformerIdentity::key($note->transformer_reference ?? '') === TransformerIdentity::key($entry->code)));

        return $status !== 'returned' && ! $correction
            && ($reviewed || in_array($status, ['submitted', 'awaiting_verification', 'approved'], true));
    }

    private function approved(NetworkTransformer $entry, ?string $status, array &$partialApprovals): bool
    {
        $batch = $entry->batch;
        if ($status === 'approved') {
            return $batch->status === 'approved' && $batch->approvedRevision?->batch_id === $batch->id
                && $batch->approvedRevision->number === $batch->revision;
        }
        if (! $batch->staged_workflow || $status !== 'awaiting_verification'
            || ! $entry->approval?->revision_id || (int) $entry->approval->batch_id !== $batch->id) {
            return false;
        }
        $items = $partialApprovals[$batch->id] ??= $this->approvals->state($batch)['items'];

        return ! empty($items[$entry->id]['revision_id']);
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
