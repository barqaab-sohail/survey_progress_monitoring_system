<?php

namespace App\Services\Mdb;

use App\Models\Mdb\EntryRow;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\SurveyBatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PoleCorrection
{
    public function snapshot(NetworkTransformer $network): array
    {
        return [
            'service_cables_enabled' => $network->service_cables_enabled,
            'rows' => $network->entryRows()->get()->map->surveyData()->all(),
            'cables' => $network->serviceCables()->get()->map->surveyData()->all(),
            'sections' => $network->sections()->with('consumers')->get()->toArray(),
        ];
    }

    public function apply(SurveyBatch $batch, NetworkTransformer $network, array $data): void
    {
        $rows = $network->entryRows()->lockForUpdate()->get();
        $ends = $rows->where('designation', 'E');
        $source = $ends->findOrFail($data['source_id']);
        $target = $ends->findOrFail($data['target_id']);
        $starts = $rows->where('designation', 'S')->keyBy('pair_number');
        $start = $starts->get($source->pair_number);
        $supply = $starts->get($target->pair_number);
        $delete = $data['action'] === 'delete';
        $cables = $network->serviceCables()->lockForUpdate()->get();
        $moving = $cables->where('entry_row_id', $source->id)->sortBy('consumer_number');
        if (! $delete) {
            $moving = collect([$moving->findOrFail($data['cable_id'])]);
        }
        $this->requireValid($start && $supply && $source->section_id && $target->section_id
            && $source->section_id !== $target->section_id && $start->section_id === $source->section_id
            && $supply->section_id === $target->section_id, 'Select two complete, distinct S/E pairs.');
        $affected = [$source->pair_number, $target->pair_number];

        if ($delete) {
            $affected = array_merge($affected, $this->contract($network, $starts, $ends, $start, $source, $target));
        }
        if ($moving->isNotEmpty() || ($delete && array_filter($source->consumers ?? []))) {
            $this->requireValid(app(SurveyPhaseConsistency::class)->availability($supply->conductors['N'] ?? null) === true,
                'The destination S row must have a neutral conductor for customers.');
        }
        $this->transfer($source, $target, $cables, $moving, $delete);
        if ($delete) {
            $this->requireValid(! $network->serviceCables()->whereIn('entry_row_id', [$start->id, $source->id])->exists(),
                'A cable is still attached to the pair.');
            DB::table('mdb_workflow_pdf_rows')->whereIn('entry_row_id', [$start->id, $source->id])->update(['entered' => false]);
            $source->delete();
            $start->delete();
        }
        foreach (array_unique($affected) as $number) {
            app(EntryService::class)->synchronizePair($network, $number);
        }
        $updated = $this->snapshot($network);
        $this->requireValid(count($updated['cables']) === $cables->count(), 'A meter connection would be lost.');
        $survey = [
            'id' => $network->id, 'code' => $network->code, 'sections' => $updated['sections'],
            'entry_rows' => $updated['rows'], 'service_cables' => $updated['cables'],
            'service_cables_enabled' => $network->service_cables_enabled,
        ];
        $phases = app(SurveyPhaseConsistency::class);
        $phases->assertValid($phases->transformer($survey));
        app(ServiceCableService::class)->assertValid($survey, $batch->waypoints()->get()->toArray(), $batch->sources()->get()->toArray());
    }

    private function contract(NetworkTransformer $network, Collection $starts, Collection $ends, EntryRow $start, EntryRow $source, EntryRow $target): array
    {
        $affected = [];
        // Contract only a unique incoming edge. The root and all other edges survive.
        $this->requireValid($source->pair_number != $starts->keys()->min()
            && $this->node($start) === $this->node($target)
            && $this->node($source) !== $this->node($target)
            && $ends->filter(fn ($end) => $this->node($end) === $this->node($source))->count() === 1
            && $this->node($source) !== $this->node($starts->sortKeys()->first()),
            'Keep the upstream E pole matching the S point. The first pair and ambiguous connections cannot be removed.');
        $this->requireValid(! $source->section->measured_length_m,
            'Review the measured length of this section before removing it.');
        $this->requireValid($network->sections()->where('original_entry->entry_rows_managed', true)->count() === $ends->count()
            && $network->sections()->count() === $ends->count()
            && $ends->count() === $starts->count() && $ends->pluck('section_id')->unique()->count() === $ends->count(),
            'Resolve incomplete or unmanaged sections before deleting a pole.');
        foreach ($starts as $branch) {
            if ($this->node($branch) !== $this->node($source)) {
                continue;
            }
            $child = $ends->firstWhere('pair_number', $branch->pair_number);
            $this->requireValid($child && $this->node($child) !== $this->node($target),
                'Reconnecting this branch would create a loop.');
            $this->requireValid($branch->section_id && $branch->section_id === $child->section_id && ! $branch->section->measured_length_m,
                'Resolve the measured downstream span before changing its endpoint.');
            $incoming = EntryLookups::phase($starts->get($target->pair_number)->conductors)['phases'];
            $outgoing = EntryLookups::phase($branch->conductors)['phases'];
            $this->requireValid(! array_diff($outgoing, $incoming),
                'The retained pole cannot supply all downstream phases.');
            $branch->update($target->only(['group_number', 'row_date', 'waypoint_reference', 'gpx_source_id',
                'composite_identifier', 'identity_version']) + ['manually_verified' => false, 'inheritance' => []]);
            $affected[] = $branch->pair_number;
        }
        $this->requireValid(! array_filter($source->pv_details ?? []) && ! array_filter($start->pv_details ?? []) && ! $start->pvRecords()->exists() && ! $source->pvRecords()->exists()
            && ! $start->intersection && ! $source->intersection && ! array_filter($start->consumers ?? []),
            'Resolve intersection, PV or S-row consumer records before deleting this pair.');
        return $affected;
    }

    private function transfer(EntryRow $source, EntryRow $target, Collection $cables, Collection $moving, bool $delete): void
    {
        $sourceCounts = $source->consumers ?? [];
        $targetCounts = $target->consumers ?? [];
        $sourceEntry = $source->original_entry ?? [];
        $targetEntry = $target->original_entry ?? [];
        foreach (array_keys(EntryLookups::CONSUMERS) as $category) {
            $group = $moving->where('category', $category);
            $count = $delete ? ($sourceCounts[$category] ?? $group->count()) : $group->count();
            if (! $count) {
                continue;
            }
            $this->requireValid($category !== 'pv', 'PV records require a separate survey correction.');
            $existing = $cables->where('entry_row_id', $target->id)->where('category', $category);
            $base = $targetCounts[$category] ?? $existing->count();
            $this->requireValid($count >= $group->count() && $base >= $existing->count()
                && ($sourceCounts[$category] ?? $count) >= $count,
                'Resolve conflicting pole totals and meter counts before moving customers.');
            $this->requireValid($base + $count <= 1000000, 'The combined consumer count exceeds the limit.');
            if (isset($targetCounts[$category]) || isset($sourceCounts[$category])) {
                $targetCounts[$category] = $base + $count;
            }
            if (isset($sourceCounts[$category])) {
                $sourceCounts[$category] -= $count;
            }
            $from = $sourceEntry['consumer_phases'][$category] ?? [];
            $to = $targetEntry['consumer_phases'][$category] ?? [];
            if (count(array_filter($from, 'is_numeric')) || count(array_filter($to, 'is_numeric'))) {
                $allocation = $delete && (int) array_sum($from) === (int) $count ? $from : $group->countBy('phase')->all();
                $this->requireValid((int) array_sum($allocation) === (int) $count && (int) array_sum($to) === (int) $base
                    && ! array_diff(array_keys($allocation), ['R', 'Y', 'B']),
                    'Resolve incomplete phase allocations before merging customers.');
                foreach ($allocation as $phase => $amount) {
                    if (! $amount) {
                        continue;
                    }
                    $targetEntry['consumer_phases'][$category][$phase] = ($to[$phase] ?? 0) + $amount;
                    if (! $delete && array_sum($from)) {
                        $this->requireValid(($from[$phase] ?? 0) >= $amount, 'Check the recorded customer phases.');
                        $sourceEntry['consumer_phases'][$category][$phase] -= $amount;
                    }
                }
            }
            $slot = max($base, (int) $existing->max('consumer_number'));
            foreach ($group as $cable) {
                $this->requireValid(! $cable->route_points && ! $cable->measured_length_m && ! $cable->route_length_m,
                    'Return this surveyed cable for a new route or measurement before changing its starting pole.');
                $cable->update(['entry_row_id' => $target->id, 'consumer_number' => ++$slot]);
            }
            if (! $delete) {
                $number = 0;
                foreach ($cables->where('entry_row_id', $source->id)->where('category', $category)->sortBy('consumer_number') as $remaining) {
                    $remaining->update(['consumer_number' => ++$number]);
                }
            }
        }
        $target->update(['consumers' => $targetCounts, 'original_entry' => $targetEntry, 'manually_verified' => false]);
        if (! $delete) {
            $source->update(['consumers' => $sourceCounts, 'original_entry' => $sourceEntry, 'manually_verified' => false]);
        }
    }

    private function node(EntryRow $row): string
    {
        $this->requireValid((bool) $row->waypoint_reference || $row->waypoint_reference === '000', 'Incomplete pole identity.');

        return $row->composite_identifier ?: $row->gpx_source_id.':'.$row->waypoint_reference;
    }

    private function requireValid(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['connection' => $message]);
        }
    }
}
